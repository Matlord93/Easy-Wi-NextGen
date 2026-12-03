//go:build linux

package main

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"syscall"
	"time"
	"unicode"

	"easywi/agent/internal/jobs"
	"golang.org/x/sys/unix"
)

func handleGameStorageDiagnostics(job jobs.Job, allowedPaths []string) (jobs.Result, func() error) {
	rawPath, _ := job.Payload["path"].(string)
	path, valid := normalizeStorageDiagnosticsPath(rawPath)
	if !valid || !slices.Contains(allowedPaths, path) {
		result, _ := failureResult(job.ID, errors.New("the path is not a configured storage directory on this agent"))
		result.Output["error_code"] = "path_not_configured"
		return result, nil
	}

	virtualization, scope := gameStorageVirtualization()
	result := jobs.Result{
		JobID: job.ID, Status: "success",
		Output: map[string]string{
			"path":    path,
			"kernel":  gameStorageKernelRelease(),
			"reflink": probeNotTested, "atomic_exchange": probeNotTested,
			"depot_cache_supported": strconv.FormatBool(gameDepotCacheSupported()),
			"builder_access":        "unknown",
			"virtualization":        virtualization, "storage_scope": scope,
			"software_raid": "unknown", "hardware_raid": "unknown",
			"backing_devices": "[]", "raid_controllers": "[]",
		},
	}
	inspectGameStoragePath(path, result.Output)
	result.Completed = time.Now().UTC()
	return result, nil
}

func inspectGameStoragePath(path string, output map[string]string) {
	resolved, err := filepath.EvalSymlinks(path)
	if err != nil {
		output["probe_reason"] = "path_unavailable"
		if errors.Is(err, fs.ErrNotExist) {
			output["probe_reason"] = "path_missing"
		}
		return
	}
	if _, ok := normalizeStorageDiagnosticsPath(resolved); !ok {
		output["probe_reason"] = "path_unavailable"
		return
	}
	output["resolved_path"] = resolved

	root, err := os.OpenRoot(resolved)
	if err != nil {
		output["probe_reason"] = "path_unavailable"
		if errors.Is(err, unix.ENOTDIR) {
			output["probe_reason"] = "path_not_directory"
		}
		return
	}
	defer func() { _ = root.Close() }()

	mount, mounted := gameStorageMountForDir(root, resolved)
	if !mounted {
		output["probe_reason"] = "mount_unavailable"
		return
	}
	output["mount_point"], output["filesystem"] = mount.point, mount.filesystem
	output["device_number"] = mount.device
	blockSource := mount.source
	if strings.HasPrefix(mount.device, "0:") && mount.filesystem != "btrfs" {
		blockSource = ""
	}
	source, devices, softwareRAID, controllers := inspectGameStorageBlock(blockSource, mount.device)
	if source != "" {
		output["device_source"] = source
	}
	if mount.filesystem == "btrfs" {
		btrfs := inspectGameStorageBtrfs(root)
		output["btrfs_membership"] = btrfs.Membership
		output["btrfs_devices"], output["btrfs_profiles"] = "[]", "{}"
		if btrfs.Devices != nil {
			populateGameStorageJSON(output, "btrfs_devices", btrfs.Devices)
		}
		if btrfs.Profiles != nil {
			populateGameStorageJSON(output, "btrfs_profiles", btrfs.Profiles)
		}
		if btrfs.Membership != "complete" && softwareRAID != "detected" {
			softwareRAID = "unknown"
		}
		devices, softwareRAID, controllers = appendGameStorageBtrfsBacking(btrfs.DeviceNumbers, devices, softwareRAID, controllers)
	}
	if devices != nil {
		populateGameStorageJSON(output, "backing_devices", devices)
	}
	output["software_raid"] = softwareRAID
	if output["storage_scope"] == "host" && len(controllers) > 0 {
		output["hardware_raid"] = "controller_detected"
		populateGameStorageJSON(output, "raid_controllers", controllers)
	}

	probeRoot, ok := openGameStorageProbeDirectory(path)
	if !ok {
		output["probe_reason"] = "path_traversal_untrusted"
		return
	}
	defer func() { _ = probeRoot.Close() }()
	observed, observedErr := root.Stat(".")
	trusted, trustedErr := probeRoot.Stat(".")
	if observedErr != nil || trustedErr != nil || !os.SameFile(observed, trusted) {
		output["probe_reason"] = "path_traversal_untrusted"
		return
	}
	probe := inspectGameDepotReflink(probeRoot, true)
	output["reflink"], output["atomic_exchange"], output["probe_reason"] = probe.reflink, probe.exchange, probe.reason
	if probe.reason == "ok" {
		output["builder_access"] = gameStorageBuilderAccess(path)
	}
}

// Resolve each component from the already trusted parent and keep the final
// directory pinned for scratch creation. Configured aliases can be inspected
// above, but only canonical paths with trusted ancestry reach the write tests.
func openGameStorageProbeDirectory(path string) (*os.Root, bool) {
	root, err := os.OpenRoot("/")
	if err != nil {
		return nil, false
	}
	for component := range strings.SplitSeq(strings.TrimPrefix(path, "/"), "/") {
		if component == "" {
			break
		}
		if !isTrustedStorageProbeDirectory(root) {
			_ = root.Close()
			return nil, false
		}
		next, err := openGameSwitchDirectory(root, component)
		_ = root.Close()
		if err != nil {
			return nil, false
		}
		root = next
	}
	if !isTrustedStorageProbeDirectory(root) {
		_ = root.Close()
		return nil, false
	}
	return root, true
}

func isTrustedStorageProbeDirectory(root *os.Root) bool {
	info, err := root.Stat(".")
	if err != nil || !info.IsDir() || info.Mode().Perm()&0o022 != 0 {
		return false
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	return ok && (stat.Uid == 0 || stat.Uid == uint32(os.Geteuid()))
}

func appendGameStorageBtrfsBacking(numbers []string, devices []gameStorageBlockDevice, softwareRAID string, controllers []string) ([]gameStorageBlockDevice, string, []string) {
	seen := make(map[string]bool)
	for _, entry := range devices {
		seen[entry.Device] = true
	}
	for _, number := range numbers {
		_, stack, raid, drivers := inspectGameStorageBlock("", number)
		controllers = append(controllers, drivers...)
		if raid == "detected" || (raid == "unknown" && softwareRAID == "none_detected") {
			softwareRAID = raid
		}
		for _, entry := range stack {
			if seen[entry.Device] {
				continue
			}
			if len(devices) >= gameStorageMaxBlockDevices {
				break
			}
			seen[entry.Device] = true
			devices = append(devices, entry)
		}
	}
	slices.Sort(controllers)
	return devices, softwareRAID, slices.Compact(controllers)
}

func populateGameStorageJSON(output map[string]string, key string, value any) {
	if jsonValue, err := json.Marshal(value); err == nil && len(jsonValue) <= 8192 {
		output[key] = string(jsonValue)
	}
}

type gameStorageMount struct {
	point, filesystem, source, device string
}

func gameStorageMountForDir(root *os.Root, path string) (gameStorageMount, bool) {
	dir, err := root.Open(".")
	if err != nil {
		return gameStorageMount{}, false
	}
	defer func() { _ = dir.Close() }()
	fd := int(dir.Fd())
	mountID, known := gameDepotMountID(fd)
	var stat unix.Stat_t
	if err := unix.Fstat(fd, &stat); err != nil {
		return gameStorageMount{}, false
	}
	device := fmt.Sprintf("%d:%d", unix.Major(uint64(stat.Dev)), unix.Minor(uint64(stat.Dev)))
	mounts, err := os.Open("/proc/self/mountinfo")
	if err != nil {
		return gameStorageMount{}, false
	}
	defer func() { _ = mounts.Close() }()
	return findGameStorageMount(io.LimitReader(mounts, 4<<20), path, strconv.FormatUint(mountID, 10), known, device)
}

func findGameStorageMount(mountInfo io.Reader, path, mountID string, mountIDKnown bool, device string) (gameStorageMount, bool) {
	scanner := bufio.NewScanner(mountInfo)
	var best gameStorageMount
	ambiguous := false
	for scanner.Scan() {
		fields := strings.Fields(scanner.Text())
		separator := slices.Index(fields, "-")
		if separator < 6 || len(fields)-separator < 4 || (mountIDKnown && fields[0] != mountID) ||
			(!mountIDKnown && fields[2] != device) {
			continue
		}
		point, ok := normalizeStorageDiagnosticsPath(mountInfoPathDecoder.Replace(fields[4]))
		if !ok || (path != point && !strings.HasPrefix(path, strings.TrimSuffix(point, "/")+"/")) {
			continue
		}
		mount := gameStorageMount{
			point: point, filesystem: fields[separator+1], source: mountInfoPathDecoder.Replace(fields[separator+2]),
			device: fields[2],
		}
		if mountIDKnown {
			return mount, true
		}
		if len(point) > len(best.point) {
			best, ambiguous = mount, false
		} else if len(point) == len(best.point) {
			ambiguous = true
		}
	}
	return best, scanner.Err() == nil && best.point != "" && !ambiguous
}

func gameStorageKernelRelease() string {
	var kernel unix.Utsname
	if err := unix.Uname(&kernel); err != nil {
		return ""
	}
	return unix.ByteSliceToString(kernel.Release[:])
}

// Check the existing builder's access with its actual credentials. Starting a
// child directly avoids PAM and never creates an account or changes permissions.
func gameStorageBuilderAccess(path string) string {
	if os.Geteuid() != 0 {
		return "unknown"
	}
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
	defer cancel()
	passwd, err := exec.CommandContext(ctx, "getent", "passwd", gameDepotCacheAccount).Output()
	var exitErr *exec.ExitError
	if errors.As(err, &exitErr) && exitErr.ExitCode() == 2 {
		return "absent"
	}
	if err != nil {
		return "unknown"
	}
	fields := strings.SplitN(strings.TrimSpace(string(passwd)), ":", 5)
	if len(fields) != 5 || fields[0] != gameDepotCacheAccount {
		return "unknown"
	}
	uid, uidErr := strconv.ParseUint(fields[2], 10, 32)
	gid, gidErr := strconv.ParseUint(fields[3], 10, 32)
	if uidErr != nil || uid == 0 || gidErr != nil || gid == 0 {
		return "unknown"
	}

	namedGroup, err := exec.CommandContext(ctx, "getent", "group", gameDepotCacheAccount).Output()
	if errors.As(err, &exitErr) && exitErr.ExitCode() == 2 {
		return "absent"
	}
	groupFields := strings.SplitN(strings.TrimSpace(string(namedGroup)), ":", 4)
	if err != nil || len(groupFields) != 4 || groupFields[0] != gameDepotCacheAccount {
		return "unknown"
	}
	if groupID, err := strconv.ParseUint(groupFields[2], 10, 32); err != nil || groupID == 0 {
		return "unknown"
	}
	groups, err := exec.CommandContext(ctx, "id", "-G", gameDepotCacheAccount).Output()
	if err != nil || len(groups) > 4096 {
		return "unknown"
	}
	credential := &syscall.Credential{Uid: uint32(uid), Gid: uint32(gid)}
	for _, field := range strings.Fields(string(groups)) {
		group, err := strconv.ParseUint(field, 10, 32)
		if err != nil {
			return "unknown"
		}
		credential.Groups = append(credential.Groups, uint32(group))
	}
	check := exec.CommandContext(ctx, "/bin/sh", "-c", `test -x "$1"`, "easywi-depot", path)
	check.SysProcAttr = &syscall.SysProcAttr{Credential: credential}
	err = check.Run()
	if err == nil {
		return "passed"
	}
	if errors.As(err, &exitErr) && exitErr.ExitCode() == 1 {
		return "denied"
	}
	return "unknown"
}

func gameStorageVirtualization() (string, string) {
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
	defer cancel()
	output, err := exec.CommandContext(ctx, "systemd-detect-virt").Output()
	kind := strings.TrimSpace(string(output))
	if err == nil {
		switch kind {
		case "kvm", "qemu", "amazon", "google", "xen", "vmware", "microsoft", "oracle", "parallels", "bhyve", "acrn", "powervm", "bochs", "uml", "zvm", "apple", "sre":
			return kind, "guest"
		case "lxc", "lxc-libvirt", "docker", "podman", "rkt", "systemd-nspawn", "openvz", "wsl", "proot", "pouch":
			return kind, "container"
		}
	}
	for _, path := range []string{"/.dockerenv", "/run/.containerenv"} {
		if _, err := os.Stat(path); err == nil {
			return "container", "container"
		}
	}
	if gameStorageSystemValue("/sys/hypervisor/type") == "xen" {
		return "xen", "guest"
	}
	for _, path := range []string{"/sys/class/dmi/id/sys_vendor", "/sys/class/dmi/id/product_name"} {
		value := gameStorageSystemValue(path)
		switch {
		case strings.Contains(value, "kvm"):
			return "kvm", "guest"
		case strings.Contains(value, "qemu"):
			return "qemu", "guest"
		}
	}
	var exitErr *exec.ExitError
	if kind == "none" && errors.As(err, &exitErr) && exitErr.ExitCode() == 1 {
		return "none_detected", "host"
	}
	return "unknown", "unknown"
}

// Inspect only fixed, small kernel attributes. Raw DMI data is never returned.
func gameStorageSystemValue(path string) string {
	file, err := os.Open(path)
	if err != nil {
		return ""
	}
	defer func() { _ = file.Close() }()
	value, err := io.ReadAll(io.LimitReader(file, 256))
	if err != nil {
		return ""
	}
	return strings.ToLower(strings.TrimFunc(string(value), func(r rune) bool {
		return unicode.IsSpace(r) || unicode.IsControl(r)
	}))
}
