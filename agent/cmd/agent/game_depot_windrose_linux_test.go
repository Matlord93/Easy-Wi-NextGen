//go:build linux

package main

import (
	"encoding/base64"
	"encoding/binary"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"golang.org/x/sys/unix"
)

func TestWindroseWineFreshInstallUsesReservedDirectConnectionPort(t *testing.T) {
	dir := t.TempDir()
	payload := windroseWineConfigTestPayload()
	if usesWindroseSharedConfig(payload) {
		t.Fatal("Wine must not enter native Windrose setup")
	}
	if !isWindroseSharedConfigPath(payload, "/"+windroseNativeConfig) {
		t.Fatal("Wine must route its server description through the managed writer")
	}
	if err := ensureWindroseSharedConfig(dir, payload); err != nil {
		t.Fatal(err)
	}
	description := readWindroseTestConfig(t, dir)
	if description["Version"] != float64(1) {
		t.Fatalf("expected the versioned publisher config: %v", description)
	}
	settings, ok := description["ServerDescription_Persistent"].(map[string]any)
	if !ok || settings["DirectConnectionServerPort"] != float64(7780) || settings["UseDirectConnection"] != true ||
		settings["MaxPlayerCount"] != float64(14) || settings["CanLaunchMultipleServerInstances"] != true {
		t.Fatalf("missing installed Wine network or player settings: %v", settings)
	}
	if _, exists := settings["BeaconPort"]; exists {
		t.Fatal("the spare UDP port must not be used by Windrose")
	}
}

func TestWindroseWineMigratesLegacySeedOnlyWhileStopped(t *testing.T) {
	dir := t.TempDir()
	payload := windroseWineConfigTestPayload()
	const legacy = `{"ServerName":"Private world","MaxPlayerCount":6,"IsPasswordProtected":true,"Password":"private","UseDirectConnection":false,"DirectConnectionServerPort":7777,"BeaconPort":7778}`
	writeCS2BuildFixture(t, dir, windroseNativeConfig, legacy)
	writeCS2BuildFixture(t, dir, windroseNativeSaves+"/world.db", "world data")
	serviceState := "active"
	oldRunner := commandOutputRunner
	t.Cleanup(func() { commandOutputRunner = oldRunner })
	commandOutputRunner = func(name string, args ...string) (string, error) {
		if name != "systemctl" || len(args) < 2 || args[0] != "show" || args[len(args)-1] != "gs-21" {
			t.Fatalf("unexpected state check: %s %v", name, args)
		}
		return "LoadState=loaded\nWorkingDirectory=" + dir + "\nActiveState=" + serviceState + "\n", nil
	}
	if err := applyWindroseSharedRuntimeConfig(dir, payload, nil); err == nil {
		t.Fatal("migrated legacy config while Windrose was running")
	}
	current, err := os.ReadFile(filepath.Join(dir, windroseNativeConfig))
	if err != nil || string(current) != legacy {
		t.Fatalf("the live config was modified: %v", err)
	}
	serviceState = "inactive"
	if err := applyWindroseSharedRuntimeConfig(dir, payload, nil); err != nil {
		t.Fatal(err)
	}
	description := readWindroseTestConfig(t, dir)
	settings, ok := description["ServerDescription_Persistent"].(map[string]any)
	if !ok || settings["ServerName"] != "Private world" || settings["MaxPlayerCount"] != float64(6) ||
		settings["Password"] != "private" || settings["IsPasswordProtected"] != true ||
		settings["UseDirectConnection"] != true || settings["DirectConnectionServerPort"] != float64(7780) {
		t.Fatalf("Wine configuration migration lost private or managed settings: %v", settings)
	}
	save, err := os.ReadFile(filepath.Join(dir, windroseNativeSaves, "world.db"))
	if err != nil || string(save) != "world data" {
		t.Fatalf("migration modified save data: %v", err)
	}
	serviceState = "active"
	if err := applyWindroseSharedRuntimeConfig(dir, payload, nil); err != nil {
		t.Fatalf("a restart with the managed configuration must succeed: %v", err)
	}
}

func TestWindroseWineExistingConfigPreservesIdentity(t *testing.T) {
	dir := t.TempDir()
	payload := windroseWineConfigTestPayload()
	const description = `{"Version":1,"DeploymentId":"vendor-build","ServerDescription_Persistent":{"PersistentServerId":"identity","WorldIslandId":"world","InviteCode":"private-invite","Password":"private-password","MaxPlayerCount":7,"DirectConnectionServerPort":7777,"UserSelectedRegion":"EU"}}`
	writeCS2BuildFixture(t, dir, windroseNativeConfig, description)
	if err := ensureWindroseSharedConfig(dir, payload); err != nil {
		t.Fatal(err)
	}
	updated := readWindroseTestConfig(t, dir)
	settings, ok := updated["ServerDescription_Persistent"].(map[string]any)
	if updated["DeploymentId"] != "vendor-build" || !ok || settings["PersistentServerId"] != "identity" ||
		settings["WorldIslandId"] != "world" || settings["InviteCode"] != "private-invite" ||
		settings["Password"] != "private-password" || settings["MaxPlayerCount"] != float64(7) ||
		settings["UserSelectedRegion"] != "EU" || settings["DirectConnectionServerPort"] != float64(7780) {
		t.Fatalf("lost existing Wine config state: %v", updated)
	}
}

func TestWindroseWineLegacyOverrideKeepsVersionedIdentity(t *testing.T) {
	const installed = `{"Version":1,"DeploymentId":"vendor-build","ServerDescription_Persistent":{"PersistentServerId":"identity","WorldIslandId":"world","InviteCode":"private-invite","ServerName":"Current"}}`
	const override = `{"ServerName":"Customer server","MaxPlayerCount":6,"IsPasswordProtected":true,"Password":"private","UseDirectConnection":false,"DirectConnectionServerPort":7777,"BeaconPort":7778}`
	updated, err := configureWindroseDirectConnection([]byte(installed), []byte(override), 7780, 8, true)
	if err != nil {
		t.Fatal(err)
	}
	description, settings, _, err := parseWindroseDescription(updated, false)
	if err != nil {
		t.Fatal(err)
	}
	if string(description["DeploymentId"]) != `"vendor-build"` || string(settings["PersistentServerId"]) != `"identity"` ||
		string(settings["WorldIslandId"]) != `"world"` || string(settings["InviteCode"]) != `"private-invite"` ||
		string(settings["ServerName"]) != `"Customer server"` || string(settings["Password"]) != `"private"` ||
		string(settings["DirectConnectionServerPort"]) != "7780" {
		t.Fatalf("legacy override lost existing or edited settings: %s", updated)
	}
}

func TestWindroseWineRejectsUnsupportedSchemaWithoutTouchingIt(t *testing.T) {
	dir := t.TempDir()
	payload := windroseWineConfigTestPayload()
	const config = `{"ServerName":"Custom","MaxPlayerCount":6,"IsPasswordProtected":true,"Password":"private","UseDirectConnection":false,"DirectConnectionServerPort":7777,"BeaconPort":7778,"DeploymentId":"unrecognized"}`
	writeCS2BuildFixture(t, dir, windroseNativeConfig, config)
	if err := ensureWindroseSharedConfig(dir, payload); err == nil {
		t.Fatal("unrecognized config schema should be left untouched")
	}
	payload["start_params"] = "wine custom-windrose.exe"
	if isWindroseSharedConfigPath(payload, windroseNativeConfig) {
		t.Fatal("custom start command must not opt in to managed Wine config")
	}
	if err := ensureWindroseSharedConfig(dir, payload); err != nil {
		t.Fatalf("custom start command must avoid managed config: %v", err)
	}
	content, err := os.ReadFile(filepath.Join(dir, windroseNativeConfig))
	if err != nil || string(content) != config {
		t.Fatalf("unrecognized configuration modified: %v", err)
	}
}

func TestWindroseConfigRejectsFIFOWithoutWaitingForAWriter(t *testing.T) {
	dir := t.TempDir()
	config := filepath.Join(dir, windroseNativeConfig)
	if err := os.MkdirAll(filepath.Dir(config), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := unix.Mkfifo(config, 0o600); err != nil {
		t.Fatal(err)
	}
	done := make(chan error, 1)
	go func() {
		done <- ensureWindroseSharedConfig(dir, windroseWineConfigTestPayload())
	}()
	select {
	case err := <-done:
		if err == nil || !strings.Contains(err.Error(), "must be a regular file") {
			t.Fatalf("expected the FIFO to be rejected: %v", err)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("opening the Windrose configuration FIFO waited for a writer")
	}
}

func windroseWineConfigTestPayload() map[string]any {
	return map[string]any{
		"instance_id":                  "21",
		"game_key":                     "windrose",
		"steam_app_id":                 "4129620",
		"start_params":                 windroseWineStart,
		"windrose_wine_managed_config": "true",
		"env_vars": []any{
			map[string]any{"key": "MAX_PLAYERS", "value": "14"},
		},
		"port_reservations": []any{
			map[string]any{"role": "game", "protocol": "udp", "port": 7780},
			map[string]any{"role": "beacon", "protocol": "udp", "port": 7781},
			map[string]any{"role": "game_tcp", "protocol": "tcp", "port": 7780},
		},
	}
}

func readWindroseTestConfig(t *testing.T, dir string) map[string]any {
	t.Helper()
	content, err := os.ReadFile(filepath.Join(dir, windroseNativeConfig))
	if err != nil {
		t.Fatal(err)
	}
	var config map[string]any
	if err := json.Unmarshal(content, &config); err != nil {
		t.Fatal(err)
	}
	return config
}

func TestWindroseSharedRuntimeWritesConfigOnlyAfterStop(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, windroseNativeConfig)
	payload := map[string]any{
		"instance_id":             "21",
		"base_dir":                filepath.Dir(dir),
		"install_path":            dir,
		"game_key":                "windrose",
		"windrose_managed_config": "true",
		"env_vars": []any{
			map[string]any{"key": "MAX_PLAYERS", "value": "14"},
		},
		"port_reservations": []any{
			map[string]any{"role": "game", "protocol": "udp", "port": 7780},
			map[string]any{"role": "game_tcp", "protocol": "tcp", "port": 7780},
		},
	}
	if err := ensureWindroseSharedConfig(dir, payload); err != nil {
		t.Fatal(err)
	}
	initial, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(initial), `"MaxPlayerCount": 14`) ||
		!strings.Contains(string(initial), `"DirectConnectionServerPort": 7780`) {
		t.Fatalf("install did not use the instance's slots and port: %s", initial)
	}
	calls := 0
	state := "active"
	oldRunner := commandOutputRunner
	t.Cleanup(func() { commandOutputRunner = oldRunner })
	commandOutputRunner = func(name string, args ...string) (string, error) {
		calls++
		if name != "systemctl" || len(args) < 2 || args[0] != "show" || args[len(args)-1] != "gs-21" {
			t.Fatalf("unexpected state check: %s %v", name, args)
		}
		return "LoadState=loaded\nWorkingDirectory=" + dir + "\nActiveState=" + state + "\n", nil
	}
	if _, err := applyInstanceRuntimeOverrides(payload); err != nil || calls != 0 {
		t.Fatalf("an unchanged config must allow an ordinary restart: %v, checks=%d", err, calls)
	}

	const override = `{"Version":1,"ServerDescription_Persistent":{"ServerName":"Custom","Password":"private","DirectConnectionServerPort":7777,"WorldIslandId":"World42"}}`
	payload["config_files"] = []any{map[string]any{
		"path":           "/" + windroseNativeConfig,
		"content_base64": base64.StdEncoding.EncodeToString([]byte(override)),
	}}
	for _, currentState := range []string{"active", "activating", "deactivating", "unknown"} {
		state = currentState
		if _, err := applyInstanceRuntimeOverrides(payload); err == nil || !strings.Contains(err.Error(), "Windrose") {
			t.Fatalf("allowed configuration to change while service state is %q: %v", state, err)
		}
		content, err := os.ReadFile(path)
		if err != nil || string(content) != string(initial) {
			t.Fatalf("runtime override changed the active config: %v", err)
		}
	}

	state = "inactive"
	if updates, err := applyInstanceRuntimeOverrides(payload); err != nil || updates["config_files_applied"] != "1" {
		t.Fatalf("stopped service did not accept its private configuration override: %v, %v", updates, err)
	}
	applied, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	for _, value := range []string{
		`"DirectConnectionServerPort": 7780`,
		`"UseDirectConnection": true`,
		`"ServerName": "Custom"`,
		`"Password": "private"`,
		`"WorldIslandId": "World42"`,
	} {
		if !strings.Contains(string(applied), value) {
			t.Errorf("applying override lost %s: %s", value, applied)
		}
	}
	info, err := os.Stat(path)
	if err != nil || info.Mode().Perm() != 0o600 {
		t.Fatalf("configuration is not private: %v, %v", info, err)
	}

	checks := calls
	state = "active"
	if _, err := applyInstanceRuntimeOverrides(payload); err != nil || calls != checks {
		t.Fatalf("a repeated override changed normalized bytes: %v, checks=%d", err, calls)
	}
}

func TestWindroseSharedUpdateKeepsPrivateFilesOutsideVendorSnapshot(t *testing.T) {
	const oldBuild, newBuild = "101", "102"
	previous, live, stage := t.TempDir(), t.TempDir(), t.TempDir()
	recipe := gameDepotRecipe{Source: "windrose", Platforms: []string{"linux"}, RequireReflink: true}
	profile, supported := recipe.sharedUpdateProfile()
	if !supported {
		t.Fatal("Windrose native snapshot profile is unavailable")
	}
	// A minimal x86-64 ELF header keeps this fixture independent of the test
	// worker architecture and avoids executing a downloaded server artifact.
	header := []byte{0x7f, 'E', 'L', 'F', 2, 1, 1}
	header = append(header, make([]byte, 64-len(header))...)
	binary.LittleEndian.PutUint16(header[16:], 2)
	binary.LittleEndian.PutUint16(header[18:], 62)
	binary.LittleEndian.PutUint32(header[20:], 1)
	binary.LittleEndian.PutUint16(header[52:], uint16(len(header)))
	for _, root := range []string{previous, live, stage} {
		if err := os.Chmod(root, 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.MkdirAll(filepath.Join(root, profile.GameDirectory), 0o750); err != nil {
			t.Fatal(err)
		}
		for _, name := range profile.Executables {
			writeCS2BuildFixture(t, root, name, string(header))
			if err := os.Chmod(filepath.Join(root, name), 0o700); err != nil {
				t.Fatal(err)
			}
		}
		for _, name := range profile.RequiredFiles {
			writeCS2BuildFixture(t, root, name, "synthetic Windrose runtime")
		}
		if err := os.MkdirAll(filepath.Join(root, "R5", "Content", "Paks"), 0o750); err != nil {
			t.Fatal(err)
		}
	}
	writeCS2BuildFixture(t, previous, officialArchiveBuildMarker, oldBuild)
	writeCS2BuildFixture(t, live, officialArchiveBuildMarker, oldBuild)
	writeCS2BuildFixture(t, stage, officialArchiveBuildMarker, newBuild)
	if err := verifyGameDepot(previous, recipe, oldBuild); err != nil {
		t.Fatal(err)
	}
	if err := verifyGameDepot(stage, recipe, newBuild); err != nil {
		t.Fatal(err)
	}
	if err := verifyGameDepot(live, recipe, oldBuild); err != nil {
		t.Fatal(err)
	}

	files := map[string]string{
		windroseNativeConfig:              `{"Version":1,"ServerDescription_Persistent":{"ServerName":"Private world"}}`,
		windroseNativeSaves + "/world.db": "private saved world",
	}
	for name, content := range files {
		writeCS2BuildFixture(t, live, name, content)
		if err := verifyGameDepot(live, recipe, oldBuild); err == nil || !strings.Contains(err.Error(), "snapshot must omit") {
			t.Errorf("a published snapshot accepted %s", name)
		}
		if err := os.Remove(filepath.Join(live, name)); err != nil {
			t.Fatal(err)
		}
	}
	for name, content := range files {
		writeCS2BuildFixture(t, live, name, content)
	}
	if err := mergeGameDepotOverlay(live, previous, stage, os.Geteuid(), os.Getegid(), profile); err != nil {
		t.Fatal(err)
	}
	for name, expected := range files {
		got, err := os.ReadFile(filepath.Join(stage, name))
		if err != nil || string(got) != expected {
			t.Errorf("staged file %s lost instance data: %v", name, err)
		}
	}
}
