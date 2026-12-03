package main

import (
	"context"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"

	"easywi/agent/internal/jobs"
)

const (
	diskScanTimeout = 30 * time.Second
	diskStatTimeout = 10 * time.Second
	diskTopTimeout  = 45 * time.Second
)

type diskEntry struct {
	Size int64
	Path string
}

func handleInstanceDiskScan(job jobs.Job) (jobs.Result, func() error) {
	instanceDir, err := resolveInstanceDiskScanDir(job.Payload, "/home")
	if err != nil {
		return failureResult(job.ID, err)
	}

	info, err := os.Lstat(instanceDir)
	if err != nil {
		return failureResult(job.ID, fmt.Errorf("inspect gameserver disk directory: %w", err))
	}
	if !info.IsDir() {
		return failureResult(job.ID, fmt.Errorf("gameserver disk path is not a directory"))
	}
	output, err := runCommandOutputWithTimeout(diskScanTimeout, "du", "-sb", "--", instanceDir)
	if err != nil {
		return failureResult(job.ID, err)
	}

	fields := strings.Fields(output)
	if len(fields) == 0 {
		return failureResult(job.ID, fmt.Errorf("unexpected du output"))
	}
	usedBytes, err := strconv.ParseInt(fields[0], 10, 64)
	if err != nil {
		return failureResult(job.ID, fmt.Errorf("parse du output: %w", err))
	}
	if usedBytes < 0 {
		return failureResult(job.ID, fmt.Errorf("negative disk usage reported by du"))
	}

	result := jobs.Result{
		JobID:  job.ID,
		Status: "success",
		Output: map[string]string{
			"used_bytes": strconv.FormatInt(usedBytes, 10),
			"path":       instanceDir,
		},
	}
	recordInstanceExclusiveDiskUsage(job, instanceDir, info, result.Output)
	result.Completed = time.Now().UTC()
	return result, nil
}

func resolveInstanceDiskScanDir(payload map[string]any, legacyBaseDir string) (string, error) {
	instanceDir, err := resolveInstanceDir(payload)
	if err == nil {
		return instanceDir, nil
	}

	// Provisioning permits existing account directories below /home even after a custom base was set.
	legacyPath := payloadValue(payload, "instance_dir", "install_path", "root_path", "instance_root")
	customerID, customerErr := strconv.ParseUint(payloadValue(payload, "customer_id"), 10, 63)
	instanceID, instanceErr := strconv.ParseUint(payloadValue(payload, "instance_id"), 10, 63)
	if customerErr != nil || customerID == 0 || instanceErr != nil || instanceID == 0 {
		return "", err
	}
	account := buildInstanceUsername(strconv.FormatUint(customerID, 10), strconv.FormatUint(instanceID, 10))
	home, ok := gameserverHome(legacyBaseDir, legacyPath, account)
	if !ok {
		return "", err
	}
	if err := validateGameserverDirectoryPath(home, legacyPath); err != nil {
		return "", err
	}

	return filepath.Clean(legacyPath), nil
}

func handleInstanceDiskTop(job jobs.Job) (jobs.Result, func() error) {
	instanceDir, err := resolveInstanceDir(job.Payload)
	if err != nil {
		return failureResult(job.ID, err)
	}
	limitValue := payloadValue(job.Payload, "limit")
	limit := 10
	if limitValue != "" {
		if parsed, err := strconv.Atoi(limitValue); err == nil && parsed > 0 {
			limit = parsed
		}
	}

	output, err := runCommandOutputWithTimeout(diskTopTimeout, "du", "-ab", "--max-depth=2", instanceDir)
	if err != nil {
		return failureResult(job.ID, err)
	}

	entries := parseDiskEntries(output)
	entries = filterInstanceEntries(entries, instanceDir)
	sort.Slice(entries, func(i, j int) bool {
		return entries[i].Size > entries[j].Size
	})
	if len(entries) > limit {
		entries = entries[:limit]
	}

	var builder strings.Builder
	for _, entry := range entries {
		builder.WriteString(strconv.FormatInt(entry.Size, 10))
		builder.WriteString("|")
		builder.WriteString(entry.Path)
		builder.WriteString("\n")
	}

	return jobs.Result{
		JobID:  job.ID,
		Status: "success",
		Output: map[string]string{
			"entries": builder.String(),
			"path":    instanceDir,
		},
		Completed: time.Now().UTC(),
	}, nil
}

func handleNodeDiskStat(job jobs.Job) (jobs.Result, func() error) {
	baseDir := payloadValue(job.Payload, "base_dir")
	if baseDir == "" {
		baseDir = os.Getenv("EASYWI_INSTANCE_BASE_DIR")
	}
	if baseDir == "" {
		baseDir = "/home"
	}
	if !filepath.IsAbs(baseDir) {
		absoluteBaseDir, err := filepath.Abs(baseDir)
		if err != nil {
			return failureResult(job.ID, fmt.Errorf("resolve base dir: %w", err))
		}
		baseDir = absoluteBaseDir
	}
	cleanBase, err := ensureSafePath(baseDir, baseDir)
	if err != nil {
		return failureResult(job.ID, err)
	}

	output, err := runCommandOutputWithTimeout(diskStatTimeout, "df", "-B1", "--output=avail,pcent", cleanBase)
	if err != nil {
		return failureResult(job.ID, err)
	}
	lines := strings.Split(strings.TrimSpace(output), "\n")
	if len(lines) < 2 {
		return failureResult(job.ID, fmt.Errorf("unexpected df output"))
	}
	fields := strings.Fields(lines[len(lines)-1])
	if len(fields) < 2 {
		return failureResult(job.ID, fmt.Errorf("unexpected df output"))
	}
	freeBytes, err := strconv.ParseInt(fields[0], 10, 64)
	if err != nil {
		return failureResult(job.ID, fmt.Errorf("parse df output: %w", err))
	}
	usedPercentRaw := strings.TrimSpace(strings.TrimSuffix(fields[1], "%"))
	usedPercent, err := strconv.ParseFloat(usedPercentRaw, 64)
	if err != nil {
		return failureResult(job.ID, fmt.Errorf("parse df percent: %w", err))
	}
	freePercent := 100 - usedPercent

	return jobs.Result{
		JobID:  job.ID,
		Status: "success",
		Output: map[string]string{
			"free_bytes":   strconv.FormatInt(freeBytes, 10),
			"free_percent": fmt.Sprintf("%.2f", freePercent),
			"path":         cleanBase,
		},
		Completed: time.Now().UTC(),
	}, nil
}

func resolveInstanceDir(payload map[string]any) (string, error) {
	instanceDir := payloadValue(payload, "instance_dir", "install_path", "root_path", "instance_root")
	if instanceDir == "" {
		instanceDir = buildLegacyInstanceDir(payload)
	}
	if instanceDir == "" {
		return "", fmt.Errorf("instance_dir is required (or provide customer_id + instance_id)")
	}

	baseDir := payloadValue(payload, "base_dir")
	baseDirProvided := baseDir != ""
	if baseDir == "" {
		baseDir = os.Getenv("EASYWI_INSTANCE_BASE_DIR")
		baseDirProvided = baseDir != ""
	}
	if baseDir == "" {
		if volume := filepath.VolumeName(instanceDir); volume != "" {
			baseDir = volume + string(filepath.Separator)
		} else {
			baseDir = "/"
		}
	}
	if baseDirProvided && !filepath.IsAbs(baseDir) {
		absoluteBaseDir, err := filepath.Abs(baseDir)
		if err != nil {
			return "", fmt.Errorf("resolve base dir: %w", err)
		}
		baseDir = absoluteBaseDir
	}

	return ensureSafePath(instanceDir, baseDir)
}

func buildLegacyInstanceDir(payload map[string]any) string {
	customerID := payloadValue(payload, "customer_id")
	instanceID := payloadValue(payload, "instance_id")
	if customerID == "" || instanceID == "" {
		return ""
	}

	sanitized := sanitizeIdentifier(instanceID)
	if len(sanitized) > 8 {
		sanitized = sanitized[:8]
	}
	if sanitized == "" {
		sanitized = "instance"
	}

	baseDir := payloadValue(payload, "base_dir")
	if baseDir == "" {
		baseDir = os.Getenv("EASYWI_INSTANCE_BASE_DIR")
	}
	if baseDir == "" {
		baseDir = "/"
	}

	return filepath.Join(baseDir, fmt.Sprintf("gs%s%s", customerID, sanitized))
}

func ensureSafePath(path, baseDir string) (string, error) {
	cleanPath := filepath.Clean(path)
	cleanBase := filepath.Clean(baseDir)
	if !filepath.IsAbs(cleanPath) {
		return "", fmt.Errorf("path must be absolute")
	}
	if !filepath.IsAbs(cleanBase) {
		return "", fmt.Errorf("base dir must be absolute")
	}
	rel, err := filepath.Rel(cleanBase, cleanPath)
	if err != nil {
		return "", fmt.Errorf("resolve path: %w", err)
	}
	if rel == "." {
		return cleanPath, nil
	}
	if strings.HasPrefix(rel, "..") {
		return "", fmt.Errorf("path escapes base dir")
	}
	return cleanPath, nil
}

func runCommandOutputWithTimeout(timeout time.Duration, name string, args ...string) (string, error) {
	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()

	cmd := exec.CommandContext(ctx, name, args...)
	output, err := StreamCommand(cmd, "", nil)
	if ctx.Err() == context.DeadlineExceeded {
		return output, fmt.Errorf("%s %s timed out", name, strings.Join(args, " "))
	}
	if err != nil {
		return output, fmt.Errorf("%s %s failed: %w (%s)", name, strings.Join(args, " "), err, strings.TrimSpace(output))
	}
	return output, nil
}

func parseDiskEntries(output string) []diskEntry {
	var entries []diskEntry
	for _, line := range strings.Split(strings.TrimSpace(output), "\n") {
		fields := strings.Fields(line)
		if len(fields) < 2 {
			continue
		}
		size, err := strconv.ParseInt(fields[0], 10, 64)
		if err != nil {
			continue
		}
		path := strings.Join(fields[1:], " ")
		entries = append(entries, diskEntry{Size: size, Path: path})
	}
	return entries
}

func filterInstanceEntries(entries []diskEntry, basePath string) []diskEntry {
	filtered := make([]diskEntry, 0, len(entries))
	for _, entry := range entries {
		if entry.Path == basePath {
			continue
		}
		filtered = append(filtered, entry)
	}
	return filtered
}
