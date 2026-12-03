//go:build linux

package main

import (
	"bytes"
	"context"
	"debug/elf"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"runtime"
	"strconv"
	"strings"
	"time"

	"golang.org/x/sys/cpu"
	"golang.org/x/sys/unix"
)

func windroseSharedDepotRuntimeAvailable() bool {
	if runtime.GOARCH != "amd64" || !cpu.X86.HasAVX2 {
		return false
	}
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
	defer cancel()
	paths, err := exec.CommandContext(ctx, "ldconfig", "-p").Output()
	if err != nil {
		return false
	}
	for line := range strings.SplitSeq(string(paths), "\n") {
		fields := strings.Fields(line)
		if len(fields) == 4 && fields[0] == "libcurl.so.4" && strings.Contains(fields[1], "x86-64") && fields[2] == "=>" {
			info, err := os.Stat(fields[3])
			if err == nil && info.Mode().IsRegular() {
				return true
			}
		}
	}
	return false
}

func verifyWindroseSharedSnapshot(root *os.Root) error {
	for _, path := range windroseSharedDepotProfile().Executables {
		file, err := root.Open(path)
		if err != nil {
			return err
		}
		header, parseErr := elf.NewFile(file)
		_ = file.Close()
		if parseErr != nil || header.Class != elf.ELFCLASS64 || header.Machine != elf.EM_X86_64 ||
			(header.Type != elf.ET_EXEC && header.Type != elf.ET_DYN) {
			return fmt.Errorf("the Windrose executable %s must be a Linux amd64 ELF", path)
		}
	}
	if _, err := root.Lstat(windroseNativeConfig); !errors.Is(err, os.ErrNotExist) {
		if err != nil {
			return err
		}
		return errors.New("the Windrose snapshot must omit instance server configuration")
	}
	info, err := root.Lstat(windroseNativeSaves)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	if !info.IsDir() {
		return errors.New("the Windrose snapshot save path must be a directory")
	}
	saves, err := root.Open(windroseNativeSaves)
	if err != nil {
		return err
	}
	defer func() { _ = saves.Close() }()
	if _, err := saves.ReadDir(1); !errors.Is(err, io.EOF) {
		if err != nil {
			return err
		}
		return errors.New("the Windrose snapshot must omit instance saves")
	}
	return nil
}

func ensureWindroseSharedConfig(instanceDir string, payload map[string]any) error {
	return applyWindroseConfig(instanceDir, payload, nil, nil)
}

func applyWindroseSharedRuntimeConfig(instanceDir string, payload map[string]any, files []configOverrideFile) error {
	if !usesWindroseManagedConfig(payload) {
		return nil
	}
	var replacement []byte
	for _, file := range files {
		if !isWindroseSharedConfigPath(payload, file.path) {
			continue
		}
		if replacement != nil || len(file.content) == 0 {
			return errors.New("expected a single nonempty Windrose configuration override")
		}
		replacement = file.content
	}
	return applyWindroseConfig(instanceDir, payload, replacement, func() error {
		service := payloadValue(payload, "service_name")
		if service == "" {
			id := payloadValue(payload, "instance_id")
			if id == "" {
				return errors.New("identify the Windrose service before writing its configuration")
			}
			service = "gs-" + id
		}
		running, err := checkGameSwitchService(service, instanceDir)
		if err != nil {
			return fmt.Errorf("confirm that Windrose has stopped before changing its configuration: %w", err)
		}
		if running {
			return errors.New("stop Windrose before changing its configuration")
		}
		return nil
	})
}

func applyWindroseConfig(instanceDir string, payload map[string]any, replacement []byte, beforeWrite func() error) error {
	if !usesWindroseManagedConfig(payload) {
		return nil
	}
	reservations := make(map[string]string)
	applyPortReservations(reservations, payload)
	port, err := strconv.Atoi(reservations["PORT_GAME"])
	if err != nil || port < 1 || port > 65535 || reservations["PORT_GAME_TCP"] != strconv.Itoa(port) {
		return errors.New("bind Windrose to the same reserved game port for UDP and TCP")
	}

	root, err := os.OpenRoot(instanceDir)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()
	dir, err := root.Open(".")
	if err != nil {
		return err
	}
	defer func() { _ = dir.Close() }()
	owner, err := dir.Stat()
	if err != nil {
		return err
	}
	current, mode, err := readWindroseConfig(dir)
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	slots, _ := strconv.Atoi(parseEnvVars(payload)["MAX_PLAYERS"])
	if slots < 1 {
		slots = 8
	}
	updated, err := configureWindroseDirectConnection(current, replacement, port, slots, usesWindroseWineConfig(payload))
	if err != nil {
		return err
	}
	if mode == 0o600 && bytes.Equal(updated, current) {
		return nil
	}
	if beforeWrite != nil {
		if err := beforeWrite(); err != nil {
			return err
		}
	}
	return publishInstanceRootFile(root, windroseNativeConfig, bytes.NewReader(updated), 0o600, owner)
}

func readWindroseConfig(dir *os.File) ([]byte, os.FileMode, error) {
	file, err := openGameDepotOverlayChild(int(dir.Fd()), windroseNativeConfig, unix.O_RDONLY)
	if err != nil {
		return nil, 0, err
	}
	defer func() { _ = file.Close() }()
	info, err := file.Stat()
	if err != nil {
		return nil, 0, err
	}
	if !info.Mode().IsRegular() {
		return nil, 0, errors.New("the Windrose ServerDescription.json must be a regular file")
	}
	const maxConfigSize = 1 << 20
	content, err := io.ReadAll(io.LimitReader(file, maxConfigSize+1))
	if err != nil {
		return nil, 0, err
	}
	if len(content) == 0 || len(content) > maxConfigSize {
		return nil, 0, errors.New("the Windrose ServerDescription.json is empty or exceeds the size limit")
	}
	return content, info.Mode().Perm(), nil
}

func configureWindroseDirectConnection(current, replacement []byte, port, slots int, allowLegacyWineConfig bool) ([]byte, error) {
	desired := current
	if replacement != nil {
		desired = replacement
	}
	var config, settings map[string]json.RawMessage
	changed := desired == nil
	if changed {
		config = map[string]json.RawMessage{"Version": json.RawMessage("1")}
		settings = map[string]json.RawMessage{
			"ServerName":     json.RawMessage(`"Easy-Wi Windrose"`),
			"MaxPlayerCount": json.RawMessage(strconv.Itoa(slots)),
		}
	} else {
		var migrated bool
		var err error
		config, settings, migrated, err = parseWindroseDescription(desired, allowLegacyWineConfig)
		if err != nil {
			return nil, err
		}
		changed = migrated
		if migrated && replacement != nil && current != nil {
			// Older panel overrides cover only the fields in the stock seed.
			// Keep the identity and other fields already written by the server.
			original, persistent, _, err := parseWindroseDescription(current, true)
			if err != nil {
				return nil, err
			}
			for key, value := range settings {
				persistent[key] = value
			}
			config, settings = original, persistent
		}
	}
	for key, value := range map[string]string{
		"UseDirectConnection":              "true",
		"DirectConnectionServerPort":       strconv.Itoa(port),
		"DirectConnectionProxyAddress":     `"0.0.0.0"`,
		"CanLaunchMultipleServerInstances": "true",
	} {
		if string(settings[key]) != value {
			settings[key] = json.RawMessage(value)
			changed = true
		}
	}
	if !changed {
		return desired, nil
	}
	value, err := json.Marshal(settings)
	if err != nil {
		return nil, err
	}
	config["ServerDescription_Persistent"] = value
	updated, err := json.MarshalIndent(config, "", "  ")
	if err != nil {
		return nil, err
	}
	return append(updated, '\n'), nil
}

func parseWindroseDescription(content []byte, allowLegacyWineConfig bool) (config, settings map[string]json.RawMessage, migrated bool, err error) {
	content = bytes.TrimPrefix(content, []byte{0xef, 0xbb, 0xbf})
	if err := json.Unmarshal(content, &config); err != nil || config == nil {
		return nil, nil, false, errors.New("the Windrose ServerDescription.json must be a valid JSON object")
	}
	if allowLegacyWineConfig && isLegacyWindroseWineConfig(config) {
		// The former beacon number is reserved by the panel but is unused by the game.
		delete(config, "BeaconPort")
		return map[string]json.RawMessage{"Version": json.RawMessage("1")}, config, true, nil
	}
	if string(config["Version"]) != "1" {
		return nil, nil, false, errors.New("the Windrose ServerDescription.json uses an unsupported version")
	}
	if err := json.Unmarshal(config["ServerDescription_Persistent"], &settings); err != nil || settings == nil {
		return nil, nil, false, errors.New("the Windrose ServerDescription.json needs ServerDescription_Persistent settings")
	}
	return config, settings, false, nil
}

func isLegacyWindroseWineConfig(config map[string]json.RawMessage) bool {
	if len(config) != 7 {
		return false
	}
	for _, key := range []string{"ServerName", "Password"} {
		if len(config[key]) == 0 || config[key][0] != '"' {
			return false
		}
	}
	for _, key := range []string{"IsPasswordProtected", "UseDirectConnection"} {
		if value := string(config[key]); value != "true" && value != "false" {
			return false
		}
	}
	for _, key := range []string{"MaxPlayerCount", "DirectConnectionServerPort", "BeaconPort"} {
		if _, err := strconv.Atoi(string(config[key])); err != nil {
			return false
		}
	}
	return true
}
