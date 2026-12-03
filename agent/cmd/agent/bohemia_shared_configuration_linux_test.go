//go:build linux

package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"easywi/agent/internal/jobs"
)

func bohemiaTestPayload(game string, roles []string) map[string]any {
	reservations := make([]any, 0, len(roles))
	for index, role := range roles {
		reservations = append(reservations, map[string]any{"role": role, "protocol": "udp", "port": 27000 + index})
	}
	return map[string]any{
		"game_key": game, "bohemia_shared_config": "true", "bohemia_player_limit": "32",
		"port_reservations": reservations,
	}
}

func TestBohemiaSharedDayZConfigPreservesMissionAndBindsPorts(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "serverDZ.cfg")
	original := "// steamQueryPort = 9999;\r\n" +
		"hostname = \"DayZ; # { } \"\"Team\"\"\";\r\n" +
		"maxPlayers = 64;\r\n" +
		"steamqueryport = /* old */ 2305; // reserved port\r\n" +
		"class Missions { class DayZ { template = \"dayzOffline.chernarusplus\"; }; };\r\n"
	if err := os.WriteFile(path, []byte(original), 0o644); err != nil {
		t.Fatal(err)
	}
	payload := bohemiaTestPayload("dayz", []string{"game", "steam_network", "client", "query"})
	if err := ensureBohemiaSharedConfig(dir, payload); err != nil {
		t.Fatal(err)
	}
	want := strings.Replace(strings.Replace(original, "maxPlayers = 64", "maxPlayers = 32", 1), "/* old */ 2305", "/* old */ 27003", 1) + "clientPort = 27002;\r\n"
	content, err := os.ReadFile(path)
	if err != nil || string(content) != want {
		t.Fatalf("managed config: %v\n%s", err, content)
	}
	info, err := os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}
	if info.Mode().Perm() != 0o600 {
		t.Fatalf("config permissions were not made private: %o", info.Mode().Perm())
	}
	if err := ensureBohemiaSharedConfig(dir, payload); err != nil {
		t.Fatal(err)
	}
	nextInfo, err := os.Stat(path)
	if err != nil || !os.SameFile(info, nextInfo) {
		t.Fatalf("a repeated start replaced the unchanged private config: %v", err)
	}

	payload["port_reservations"] = bohemiaTestPayload("dayz", []string{"game", "steam_network", "query", "client"})["port_reservations"]
	if err := ensureBohemiaSharedConfig(dir, payload); err == nil {
		t.Fatal("an incorrect reservation changed the expected config")
	}
}

func TestBohemiaSharedArmaCreatesConfigAndRetainsLowerPlayerLimit(t *testing.T) {
	dir := t.TempDir()
	payload := bohemiaTestPayload("arma3", []string{"game", "query", "steam_master", "voice_reserved", "battleye"})
	payload["env_vars"] = []any{map[string]any{"key": "SERVER_NAME", "value": "Coop \"Friday\"\n"}}
	if err := ensureBohemiaSharedConfig(dir, payload); err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(dir, "server.cfg")
	content, err := os.ReadFile(path)
	if err != nil || string(content) != "hostname = \"Coop Friday\";\nmaxPlayers = 32;\n" {
		t.Fatalf("seeded config: %v\n%s", err, content)
	}
	updated := "hostname = \"A3 Coop\";\nmaxPlayers = 8;\n"
	if err := os.WriteFile(path, []byte(updated), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := ensureBohemiaSharedConfig(dir, payload); err != nil {
		t.Fatal(err)
	}
	content, err = os.ReadFile(path)
	if err != nil || string(content) != updated {
		t.Fatalf("customer limit: %v\n%s", err, content)
	}
}

func TestBohemiaSharedConfigRejectsUnresolvedPortDefinitions(t *testing.T) {
	fields := []bohemiaManagedSetting{{key: "steamQueryPort", limit: 27003}}
	for _, invalid := range []string{
		"#include \"other.cfg\"\n",
		"steamQueryPort = 2305; SteamQueryPort = 2399;",
		"steamQueryPort = 2305 + 2;",
		"// empty\nclass Missions { template = \"unclosed; };",
		"/* unclosed comment",
	} {
		if _, err := configureBohemiaSharedSettings(invalid, fields); err == nil {
			t.Errorf("accepted invalid config %q", invalid)
		}
	}
}

func TestBohemiaSharedDayZUnitStopsWithInterrupt(t *testing.T) {
	payload := bohemiaTestPayload("dayz", []string{"game", "steam_network", "client", "query"})
	payload["game_depot_cache"] = map[string]any{
		"source": "dayz", "platforms": []any{"linux"}, "require_reflink": true,
	}
	unit := withDepotGameStopSignal("[Service]\nRestart=on-failure\n", jobs.Job{Payload: payload})
	if !strings.Contains(unit, "KillMode=mixed\nKillSignal=SIGINT\nTimeoutStopSec=130s") {
		t.Fatal("the DayZ server needs its documented interrupt signal")
	}
}
