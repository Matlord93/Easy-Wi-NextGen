package main

import (
	"fmt"
	"maps"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestStandaloneOfficialArchivePayload(t *testing.T) {
	if source, err := readStandaloneOfficialArchive(nil); source != "" || err != nil {
		t.Fatalf("unmarked jobs should keep their original install path: %q, %v", source, err)
	}
	for _, tt := range []struct {
		source, appID string
	}{
		{source: "factorio", appID: "427520"},
		{source: "terraria", appID: "105600"},
	} {
		t.Run(tt.source, func(t *testing.T) {
			payload := map[string]any{
				"official_game_archive": tt.source, "official_game_archive_slots": "65535",
				"game_key": tt.source, "steam_app_id": tt.appID, "gameserver_storage_mode": "dedicated",
				"target_version": "1.2.3", "target_build_id": "123", "use_shared_storage": false,
			}
			if source, err := readStandaloneOfficialArchive(payload); source != tt.source || err != nil {
				t.Fatalf("valid standalone archive payload was denied: %q, %v", source, err)
			}
		})
	}
}

func TestDedicatedOfficialArchiveIgnoresStaleSharedStorageMetadata(t *testing.T) {
	payload := map[string]any{
		"official_game_archive": "factorio", "official_game_archive_slots": "8",
		"game_key": "factorio", "steam_app_id": "427520", "gameserver_storage_mode": "dedicated",
		"use_shared_storage": true, "game_depot_cache": map[string]any{"require_reflink": true},
	}
	if source, err := readStandaloneOfficialArchive(payload); source != "factorio" || err != nil {
		t.Fatalf("the independent publisher install rejected stale Shared metadata: %q, %v", source, err)
	}
}

func TestStandaloneOfficialArchiveRejectsInvalidMarkersAndSharedPayloads(t *testing.T) {
	base := map[string]any{
		"official_game_archive": "factorio", "official_game_archive_slots": float64(8),
		"game_key": "factorio", "steam_app_id": "427520", "gameserver_storage_mode": "auto",
	}
	for _, tt := range []struct {
		key   string
		value any
	}{
		{key: "official_game_archive", value: nil},
		{key: "official_game_archive", value: " Factorio "},
		{key: "official_game_archive", value: "https://example.invalid/server.zip"},
		{key: "official_game_archive", value: []byte("factorio")},
		{key: "game_key", value: "terraria"},
		{key: "steam_app_id", value: "105600"},
		{key: "game_depot_cache", value: nil},
		{key: "game_depot_cache", value: map[string]any{"source": "factorio"}},
		{key: "use_shared_storage", value: true},
		{key: "use_shared_storage", value: "yes"},
		{key: "shared_enabled", value: true},
		{key: "gameserver_storage_mode", value: "shared"},
		{key: "install_mode", value: "shared_reinstall"},
		{key: "official_game_archive_slots", value: "0"},
		{key: "official_game_archive_slots", value: "-1"},
		{key: "official_game_archive_slots", value: "65536"},
		{key: "official_game_archive_slots", value: float64(1.5)},
		{key: "official_game_archive_slots", value: "16; printf foo"},
	} {
		t.Run(fmt.Sprintf("%s/%v", tt.key, tt.value), func(t *testing.T) {
			payload := maps.Clone(base)
			payload[tt.key] = tt.value
			if source, err := readStandaloneOfficialArchive(payload); source != "" || err == nil {
				t.Fatalf("invalid marked job was accepted: %q, %v", source, err)
			}
		})
	}
}

func TestStandaloneOfficialArchiveStartupUsesTheFixedLaunchers(t *testing.T) {
	payload := map[string]any{
		"official_game_archive_slots": "0016", "start_params": "custom command",
		"PORT_GAME": "43000",
	}
	for _, tt := range []struct {
		source, command string
	}{
		{source: "factorio", command: "exec ./easywi-factorio-start.sh {{PORT_GAME}} 16"},
		{source: "terraria", command: "exec ./easywi-terraria-start.sh {{PORT_GAME}} 16"},
		{source: "custom", command: ""},
	} {
		if got := standaloneOfficialArchiveStartup(tt.source, payload); got != tt.command {
			t.Errorf("startup for %s = %q, expected %q", tt.source, got, tt.command)
		}
	}
	payload["official_game_archive_slots"] = "16 $(printf foo)"
	if got := standaloneOfficialArchiveStartup("factorio", payload); got != "" {
		t.Fatalf("startup interpolated invalid slots: %q", got)
	}
}

func TestStandaloneTerrariaRuntimeRequiresInstalledAmd64Libraries(t *testing.T) {
	dir := t.TempDir()
	var cache strings.Builder
	for _, name := range []string{"libgcc_s.so.1", "libstdc++.so.6", "libz.so.1"} {
		path := filepath.Join(dir, name)
		if err := os.WriteFile(path, nil, 0600); err != nil {
			t.Fatal(err)
		}
		_, _ = fmt.Fprintf(&cache, "%s (libc6,x86-64) => %s\n", name, path)
	}
	if !standaloneTerrariaLibrariesPresent(cache.String()) {
		t.Fatal("all required libraries were present in the amd64 cache")
	}
	if standaloneTerrariaLibrariesPresent(strings.ReplaceAll(cache.String(), "x86-64", "i386")) {
		t.Fatal("libraries for another architecture should not satisfy Terraria runtime")
	}
	if err := os.Remove(filepath.Join(dir, "libz.so.1")); err != nil {
		t.Fatal(err)
	}
	if standaloneTerrariaLibrariesPresent(cache.String()) {
		t.Fatal("an installed-library cache entry must still refer to an existing file")
	}
}
