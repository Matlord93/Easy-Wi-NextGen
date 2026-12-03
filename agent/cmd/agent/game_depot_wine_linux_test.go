//go:build linux

package main

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"golang.org/x/sys/unix"
)

func TestWineSharedSteamCommandUsesOnlyTheWindowsDepot(t *testing.T) {
	for _, appID := range []string{"1829350", "2278520"} {
		t.Run(appID, func(t *testing.T) {
			recipe := gameDepotRecipe{AppID: appID, Platforms: []string{"windows"}, RequireReflink: true}
			if _, supported := recipe.sharedUpdateProfile(); !supported {
				t.Fatal("Windows must be supported for the Shared Wine recipe")
			}
			commands := buildGameDepotSteamCommands(recipe, filepath.Join(t.TempDir(), "Game files"))
			if len(commands) != 1 || !strings.Contains(commands[0], " +@sSteamCmdForcePlatformType windows +force_install_dir ") ||
				!strings.Contains(commands[0], " +login anonymous +app_update "+appID+" validate +quit") {
				t.Fatalf("unexpected SteamCMD commands for a Shared Wine build: %q", commands)
			}

			recipe.Platforms = []string{"linux"}
			if _, supported := recipe.sharedUpdateProfile(); supported {
				t.Fatal("the Windows game must not be downloaded as a Linux depot")
			}
		})
	}
}

func TestWineSharedDepotsPreserveInstanceDataAndRegeneratePrefixes(t *testing.T) {
	tests := []struct {
		appID string
		save  string
	}{
		{"1829350", "save-data/Saves/world/save.dat"},
		{"2278520", "savegame/world"},
	}
	for _, tt := range tests {
		t.Run(tt.appID, func(t *testing.T) {
			previous, live, staged := t.TempDir(), t.TempDir(), t.TempDir()
			profile, supported := wineSharedDepotProfile(tt.appID)
			if !supported || !profile.RequireStopped || len(profile.GeneratedPaths) != 1 {
				t.Fatal("Wine profile must require a stopped instance and own one generated prefix")
			}
			for _, name := range profile.RequiredFiles {
				writeCS2BuildFixture(t, previous, name, "stable Windows binary or asset")
				writeCS2BuildFixture(t, live, name, "stable Windows binary or asset")
				writeCS2BuildFixture(t, staged, name, "updated Windows binary or asset")
			}
			writeCS2BuildFixture(t, live, tt.save, "private save")
			prefix := profile.GeneratedPaths[0]
			// A real Wine prefix contains an absolute dosdevices/z: symlink.
			writeCS2BuildFixture(t, live, prefix+"/system.reg", "regenerated Wine registry")
			if err := os.Mkdir(filepath.Join(live, prefix, "dosdevices"), 0700); err != nil {
				t.Fatal(err)
			}
			if err := os.Symlink("/", filepath.Join(live, prefix, "dosdevices", "z:")); err != nil {
				t.Fatal(err)
			}

			uid, gid := os.Geteuid(), os.Getegid()
			if err := mergeGameDepotOverlay(live, previous, staged, uid, gid, profile); err != nil {
				t.Fatalf("stage updated Wine game: %v", err)
			}
			if data, err := os.ReadFile(filepath.Join(staged, tt.save)); err != nil || string(data) != "private save" {
				t.Fatalf("private save was not preserved: %q, %v", data, err)
			}
			if _, err := os.Lstat(filepath.Join(staged, prefix)); !errors.Is(err, os.ErrNotExist) {
				t.Fatalf("generated prefix was copied into the new build: %v", err)
			}

			// A tenant can also replace the prefix itself with a symlink.
			prefixPath := filepath.Join(live, prefix)
			if err := os.RemoveAll(prefixPath); err != nil {
				t.Fatal(err)
			}
			if err := os.Symlink("/", prefixPath); err != nil {
				t.Fatal(err)
			}
			nextStage := t.TempDir()
			if err := mergeGameDepotOverlay(live, previous, nextStage, uid, gid, profile); err != nil {
				t.Fatalf("the discarded prefix shouldn't block a build swap: %v", err)
			}
			if _, err := os.Lstat(filepath.Join(nextStage, prefix)); !errors.Is(err, os.ErrNotExist) {
				t.Fatalf("generated prefix symlink was copied: %v", err)
			}
		})
	}
}

func TestWineSharedEnshroudedConfigBindsReservedPortAndKeepsSettings(t *testing.T) {
	instance := t.TempDir()
	configPath := filepath.Join(instance, enshroudedWineConfig)
	job := enshroudedWineFixture("12", "27012", "udp")
	if err := ensureEnshroudedWineConfig(instance, job); err != nil {
		t.Fatal(err)
	}
	content, err := os.ReadFile(configPath)
	if err != nil {
		t.Fatal(err)
	}
	var config struct {
		QueryPort  int
		SlotCount  int
		UserGroups []enshroudedWineRole
	}
	if err := json.Unmarshal(content, &config); err != nil {
		t.Fatal(err)
	}
	if config.QueryPort != 27012 || config.SlotCount != 12 || len(config.UserGroups) != 4 {
		t.Fatalf("unexpected generated Enshrouded port, slots, or roles: %d, %d, %d", config.QueryPort, config.SlotCount, len(config.UserGroups))
	}
	passwords := make(map[string]bool)
	for _, role := range config.UserGroups {
		if len(role.Password) != 16 || passwords[role.Password] {
			t.Fatal("new Enshrouded role passwords must be nonempty and distinct")
		}
		passwords[role.Password] = true
	}
	if info, err := os.Stat(configPath); err != nil || info.Mode().Perm() != 0600 {
		t.Fatalf("generated Enshrouded config must be private: %v", err)
	}
	if err := ensureEnshroudedWineConfig(instance, job); err != nil {
		t.Fatal(err)
	}
	if next, err := os.ReadFile(configPath); err != nil || string(next) != string(content) {
		t.Fatal("unchanged reservations must not regenerate role passwords")
	}
	customerConfig := `{"name":"Private realm","saveDirectory":".\\savegame","logDirectory":"logs","gamePort":15636,"queryPort":15637,"slotCount":16,"userGroups":[{"name":"Admin","password":"private"}],"futureSetting":{"limit":9007199254740993}}`
	if err := os.WriteFile(configPath, []byte(customerConfig), 0600); err != nil {
		t.Fatal(err)
	}
	if err := ensureEnshroudedWineConfig(instance, job); err != nil {
		t.Fatal(err)
	}
	updated, err := os.ReadFile(configPath)
	if err != nil {
		t.Fatal(err)
	}
	for _, setting := range []string{`"queryPort": 27012`, `"slotCount": 12`, `"password": "private"`, `"name": "Private realm"`, `"limit": 9007199254740993`} {
		if !strings.Contains(string(updated), setting) {
			t.Errorf("config is missing expected %s after applying reserved port", setting)
		}
	}
	if strings.Contains(string(updated), `"gamePort"`) {
		t.Fatal("a legacy gamePort can no longer override the reserved port")
	}
}

func TestWineSharedEnshroudedRejectsWrongReservationAndUnsafeConfig(t *testing.T) {
	instance := t.TempDir()
	if err := ensureEnshroudedWineConfig(instance, enshroudedWineFixture("16", "27020", "tcp")); err == nil {
		t.Fatal("accepted a non-UDP port")
	}
	configPath := filepath.Join(instance, enshroudedWineConfig)
	external := filepath.Join(t.TempDir(), "other-instance.json")
	content := []byte(`{"saveDirectory":"../another-server/savegame"}`)
	if err := os.WriteFile(external, content, 0600); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(external, configPath); err != nil {
		t.Fatal(err)
	}
	job := enshroudedWineFixture("16", "27020", "udp")
	if err := ensureEnshroudedWineConfig(instance, job); err == nil {
		t.Fatal("accepted a configuration symlink")
	}
	if next, err := os.ReadFile(external); err != nil || string(next) != string(content) {
		t.Fatal("the target of the symlink was modified")
	}
	if err := os.Remove(configPath); err != nil {
		t.Fatal(err)
	}
	if err := unix.Mkfifo(configPath, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := ensureEnshroudedWineConfig(instance, job); err == nil {
		t.Fatal("accepted a configuration FIFO")
	}
	if err := os.Remove(configPath); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(configPath, content, 0600); err != nil {
		t.Fatal(err)
	}
	if err := ensureEnshroudedWineConfig(instance, job); err == nil {
		t.Fatal("accepted an external save directory")
	}
	if next, err := os.ReadFile(configPath); err != nil || string(next) != string(content) {
		t.Fatal("the rejected configuration was modified")
	}
}

func TestEnshroudedWineSeparateUsesTheWindowsDepotForStockJobs(t *testing.T) {
	payload := map[string]any{
		"game_key":              "enshrouded",
		"steam_app_id":          "2278520",
		"start_params":          enshroudedWineStart,
		"enshrouded_wine_slots": "12",
	}
	instanceDir := filepath.Join(t.TempDir(), "Steam (world)")
	if err := os.Mkdir(instanceDir, 0o750); err != nil {
		t.Fatal(err)
	}
	for _, validate := range []bool{false, true} {
		command := buildSteamCmdCommand("$STEAMCMD_EXEC", instanceDir, "2278520", validate)
		forced := withWineWindowsSteamPlatform(command, payload)
		if !strings.Contains(forced, " +@sSteamCmdForcePlatformType windows +force_install_dir ") || !strings.Contains(forced, " +app_update 2278520") {
			t.Fatalf("expected Windows SteamCMD for stock Enshrouded: %s", forced)
		}
		if got := withWineWindowsSteamPlatform(forced, payload); got != forced {
			t.Fatalf("found duplicate platform setting: %s", got)
		}
	}
	if err := verifySteamWineExecutable(instanceDir, payload); err == nil {
		t.Fatal("an incomplete Enshrouded depot passed validation")
	}
	if err := os.WriteFile(filepath.Join(instanceDir, "enshrouded_server.exe"), []byte("Windows PE fixture"), 0o640); err != nil {
		t.Fatal(err)
	}
	if err := verifySteamWineExecutable(instanceDir, payload); err != nil {
		t.Fatal(err)
	}
	command := buildSteamCmdCommand("$STEAMCMD_EXEC", instanceDir, "2278520", true)
	delete(payload, "enshrouded_wine_slots")
	if got := withWineWindowsSteamPlatform(command, payload); got != command {
		t.Fatalf("changed a custom template's Steam platform: %s", got)
	}
	payload["wine_shared_slots"] = "12"
	if got := withWineWindowsSteamPlatform(command, payload); got != command {
		t.Fatalf("shared jobs should select the platform from the depot recipe: %s", got)
	}
}

func TestEnshroudedWineSeparateKeepsExistingInstanceSettings(t *testing.T) {
	instance := t.TempDir()
	configPath := filepath.Join(instance, enshroudedWineConfig)
	before := `{"name":"Private world","saveDirectory":".\\worlds\\original","logDirectory":"private-logs","queryPort":15637,"gamePort":15636,"slotCount":16,"userGroups":[{"name":"Admin","password":"private"}]}`
	if err := os.WriteFile(configPath, []byte(before), 0o600); err != nil {
		t.Fatal(err)
	}
	reservations := []any{
		map[string]any{"role": "game", "protocol": "udp", "port": 27012},
		map[string]any{"role": "query", "protocol": "udp", "port": 27013},
	}
	payload := map[string]any{
		"game_key":              "enshrouded",
		"enshrouded_wine_slots": "12",
		"port_reservations":     reservations,
	}
	if err := ensureEnshroudedWineConfig(instance, payload); err != nil {
		t.Fatal(err)
	}
	content, err := os.ReadFile(configPath)
	if err != nil {
		t.Fatal(err)
	}
	for _, expected := range []string{`"Private world"`, `".\\worlds\\original"`, `"private-logs"`, `"password": "private"`, `"queryPort": 27012`, `"slotCount": 12`} {
		if !strings.Contains(string(content), expected) {
			t.Errorf("the configuration did not retain %s", expected)
		}
	}
	if strings.Contains(string(content), `"gamePort"`) {
		t.Fatal("the outdated game port overrides the managed port")
	}
	if err := ensureEnshroudedWineConfig(instance, payload); err != nil {
		t.Fatal(err)
	}
	if repeated, err := os.ReadFile(configPath); err != nil || string(repeated) != string(content) {
		t.Fatal("the same reservations should leave the configuration unchanged")
	}
	if _, err := enshroudedReservedPort(payload, true); err == nil {
		t.Fatal("shared mode accepted a legacy two-port reservation")
	}
	reservations[1] = map[string]any{"role": "query", "protocol": "tcp", "port": 27013}
	if _, err := enshroudedReservedPort(payload, false); err == nil {
		t.Fatal("dedicated mode accepted a mismatched protocol")
	}
}

func TestVRisingWineSeedsBookedCapacityAndPreservesAdminReserve(t *testing.T) {
	for _, slotField := range []string{"wine_shared_slots", "v_rising_wine_slots"} {
		t.Run(slotField, func(t *testing.T) {
			instance := t.TempDir()
			job := map[string]any{"game_key": "v_rising", slotField: "24"}
			if err := ensureVRisingWineConfig(instance, job); err != nil {
				t.Fatal(err)
			}
			configPath := filepath.Join(instance, vRisingWineConfig)
			content, err := os.ReadFile(configPath)
			if err != nil {
				t.Fatal(err)
			}
			if !strings.Contains(string(content), `"MaxConnectedUsers": 24`) || !strings.Contains(string(content), `"MaxConnectedAdmins": 0`) {
				t.Fatal("new V Rising config doesn't use the booked capacity")
			}
			if !isManagedWineConfigPath(job, vRisingWineConfig) {
				t.Fatal("the V Rising host config should remain private when saved")
			}
			customer := []byte(`{"MaxConnectedUsers":22,"MaxConnectedAdmins":2,"Password":"private"}`)
			if err := os.WriteFile(configPath, customer, 0600); err != nil {
				t.Fatal(err)
			}
			if err := ensureVRisingWineConfig(instance, job); err != nil {
				t.Fatal(err)
			}
			if next, err := os.ReadFile(configPath); err != nil || string(next) != string(customer) {
				t.Fatal("V Rising config overrides must remain unchanged across starts")
			}
		})
	}
}

func enshroudedWineFixture(slots, port, protocol string) map[string]any {
	return map[string]any{
		"game_key": "enshrouded", "wine_shared_slots": slots,
		"port_reservations": []any{map[string]any{"role": "game", "protocol": protocol, "port": port}},
	}
}
