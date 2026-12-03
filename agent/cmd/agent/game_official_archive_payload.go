package main

import (
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"time"
)

func readStandaloneOfficialArchive(payload map[string]any) (string, error) {
	rawSource, marked := payload["official_game_archive"]
	if !marked {
		return "", nil
	}
	source, _ := rawSource.(string)
	var appID string
	switch source {
	case "factorio":
		appID = "427520"
	case "terraria":
		appID = "105600"
	default:
		return "", errors.New("invalid official_game_archive; expected factorio or terraria")
	}
	game, _ := payload["game_key"].(string)
	if game != source || payloadValue(payload, "steam_app_id") != appID {
		return "", errors.New("official archive does not match the game identity")
	}
	if _, cached := payload["game_depot_cache"]; cached ||
		parsePayloadBool(payloadValue(payload, "use_shared_storage"), false) ||
		parsePayloadBool(payloadValue(payload, "shared_enabled"), false) ||
		shouldUseSharedStorage(payload, "sniper_install") ||
		strings.EqualFold(strings.TrimSpace(payloadValue(payload, "gameserver_storage_mode")), "shared") {
		return "", errors.New("standalone official archives cannot use shared gameserver storage")
	}
	if _, err := standaloneOfficialArchiveSlots(payload); err != nil {
		return "", err
	}
	return source, nil
}

func standaloneOfficialArchiveSlots(payload map[string]any) (uint64, error) {
	slots, err := strconv.ParseUint(payloadValue(payload, "official_game_archive_slots"), 10, 16)
	if err != nil || slots == 0 {
		return 0, errors.New("official_game_archive_slots must be an integer from 1 to 65535")
	}
	return slots, nil
}

func standaloneOfficialArchiveStartup(source string, payload map[string]any) string {
	var launcher string
	switch source {
	case "factorio":
		launcher = factorioArchiveLauncher
	case "terraria":
		launcher = terrariaArchiveLauncher
	default:
		return ""
	}
	slots, err := standaloneOfficialArchiveSlots(payload)
	if err != nil {
		return ""
	}
	return "exec ./" + launcher + " {{PORT_GAME}} " + strconv.FormatUint(slots, 10)
}

func availableStandaloneOfficialArchives() []string {
	if runtime.GOOS != "linux" || runtime.GOARCH != "amd64" || os.Geteuid() != 0 || !commandExists("/bin/bash") {
		return nil
	}
	var archives []string
	if commandExists("xz") {
		archives = append(archives, "factorio")
	}
	if standaloneTerrariaRuntimeAvailable() {
		archives = append(archives, "terraria")
	}
	return archives
}

func standaloneTerrariaRuntimeAvailable() bool {
	if !commandExists("/lib64/ld-linux-x86-64.so.2") {
		return false
	}
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
	defer cancel()
	version, err := exec.CommandContext(ctx, "getconf", "GNU_LIBC_VERSION").Output()
	if err != nil {
		return false
	}
	var major, minor int
	// The publisher's Linux distribution ships SDL3, which requires glibc 2.29.
	if _, err := fmt.Sscanf(string(version), "glibc %d.%d", &major, &minor); err != nil || major < 2 || (major == 2 && minor < 29) {
		return false
	}
	cache, err := exec.CommandContext(ctx, "ldconfig", "-p").Output()
	return err == nil && standaloneTerrariaLibrariesPresent(string(cache))
}

func standaloneTerrariaLibrariesPresent(cache string) bool {
	// The Linux launcher and the publisher's bundled C++ libraries depend
	// on these system libraries. The agent only checks the installed ones.
	required := map[string]bool{"libgcc_s.so.1": true, "libstdc++.so.6": true, "libz.so.1": true}
	for line := range strings.SplitSeq(cache, "\n") {
		fields := strings.Fields(line)
		if len(fields) < 4 || !required[fields[0]] || !strings.Contains(fields[1], "x86-64") || fields[len(fields)-2] != "=>" {
			continue
		}
		path := fields[len(fields)-1]
		if !filepath.IsAbs(path) {
			continue
		}
		if info, err := os.Stat(path); err == nil && info.Mode().IsRegular() {
			delete(required, fields[0])
		}
	}
	return len(required) == 0
}
