//go:build linux

package main

import (
	"context"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"time"
)

func probeGameserverRuntime(payload map[string]any) string {
	instanceID, err := strconv.ParseUint(payloadValue(payload, "instance_id"), 10, 63)
	if err != nil || instanceID == 0 {
		return ""
	}
	unit := "gs-" + strconv.FormatUint(instanceID, 10) + ".service"
	ctx, cancel := context.WithTimeout(context.Background(), 750*time.Millisecond)
	defer cancel()
	command := exec.CommandContext(ctx, "systemctl", "show", "--no-pager", "--timestamp=us",
		"--property=LoadState,ActiveState,SubState,MainPID,ExecMainStartTimestamp,WorkingDirectory", "--", unit)
	command.Env = append(command.Environ(), "LC_ALL=C", "TZ=UTC")
	output, err := command.Output()
	if err != nil {
		return ""
	}
	return gameserverRuntimeFromUnit(string(output), payloadValue(payload, "instance_dir"), payloadValue(payload, "source_config_path"))
}

func gameserverRuntimeFromUnit(output, instanceDir, sourceConfigPath string) string {
	properties := make(map[string]string)
	for _, line := range strings.Split(output, "\n") {
		if key, value, found := strings.Cut(line, "="); found {
			properties[key] = value
		}
	}
	if properties["LoadState"] != "loaded" {
		return ""
	}
	if properties["SubState"] == "auto-restart" || properties["SubState"] == "auto-restart-queued" {
		return "starting"
	}
	switch properties["ActiveState"] {
	case "failed":
		return "crashed"
	case "inactive":
		return "offline"
	case "activating":
		return "starting"
	case "active", "reloading":
		pid, err := strconv.ParseUint(properties["MainPID"], 10, 32)
		if err != nil || pid == 0 {
			return ""
		}
	default:
		return ""
	}
	if filepath.IsAbs(instanceDir) && filepath.Clean(instanceDir) == properties["WorkingDirectory"] &&
		filepath.IsLocal(sourceConfigPath) && sourceConfigPath == filepath.Clean(sourceConfigPath) &&
		strings.EqualFold(filepath.Base(sourceConfigPath), "server.cfg") {
		startedAt, err := time.Parse("Mon 2006-01-02 15:04:05 MST", properties["ExecMainStartTimestamp"])
		if err == nil && sourceConfigTurnsOnLAN(instanceDir, sourceConfigPath, startedAt) {
			return "lan"
		}
	}
	return "running"
}

func sourceConfigTurnsOnLAN(instanceDir, relative string, startedAt time.Time) bool {
	root, err := os.OpenRoot(instanceDir)
	if err != nil {
		return false
	}
	defer func() { _ = root.Close() }()
	file, err := root.OpenFile(relative, os.O_RDONLY|syscall.O_NONBLOCK|syscall.O_NOFOLLOW, 0)
	if err != nil {
		return false
	}
	defer func() { _ = file.Close() }()

	const configSizeLimit = 1 << 20
	info, err := file.Stat()
	if err != nil || !info.Mode().IsRegular() || info.Size() > configSizeLimit {
		return false
	}
	data, err := io.ReadAll(io.LimitReader(file, configSizeLimit+1))
	if err != nil || len(data) > configSizeLimit {
		return false
	}
	current, err := root.Lstat(relative)
	if err != nil || !os.SameFile(info, current) || !current.ModTime().Before(startedAt) {
		return false
	}
	// Replacements and edits that preserved mtime must still predate this launch.
	stat, ok := current.Sys().(*syscall.Stat_t)
	return ok && time.Unix(stat.Ctim.Unix()).Before(startedAt) && sourceLANEnabled(string(data))
}

func sourceLANEnabled(config string) bool {
	config = strings.TrimPrefix(config, "\uFEFF")
	enabled := false
	for line := range strings.SplitSeq(config, "\n") {
		start := 0
		quoted := false
		for index := 0; index < len(line); index++ {
			char := line[index]
			if quoted && char == '\\' && index+1 < len(line) {
				index++
				continue
			}
			if char == '"' {
				quoted = !quoted
				continue
			}
			if quoted {
				continue
			}
			if char == '/' && index+1 < len(line) && line[index+1] == '/' {
				line = line[:index]
				break
			}
			if char == ';' {
				enabled = sourceLANCommand(line[start:index], enabled)
				start = index + 1
			}
		}
		if quoted {
			return false
		}
		enabled = sourceLANCommand(line[start:], enabled)
	}
	return enabled
}

func sourceLANCommand(command string, enabled bool) bool {
	fields := strings.Fields(command)
	if len(fields) == 0 {
		return enabled
	}
	switch strings.Trim(strings.ToLower(fields[0]), `"`) {
	case "sv_lan":
		return len(fields) == 2 && (fields[1] == "1" || fields[1] == `"1"`)
	case "exec", "execifexists", "exec_async":
		// A subsequently loaded file can override the last explicit value.
		return false
	default:
		return enabled
	}
}
