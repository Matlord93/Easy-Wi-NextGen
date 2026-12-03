//go:build linux

package main

import (
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strings"
	"testing"
)

func TestVRisingWineForcesWindowsOnlyForTheManagedStockLaunch(t *testing.T) {
	payload := map[string]any{
		"game_key":     "v_rising",
		"steam_app_id": "1829350",
		"start_params": vRisingWineStartPrefix + "-persistentDataPath ./save-data",
	}
	command := buildSteamCmdCommand("$STEAMCMD_EXEC", filepath.Join(t.TempDir(), "V Rising"), "1829350", true)
	forced := withWineWindowsSteamPlatform(command, payload)
	if !strings.Contains(forced, " +@sSteamCmdForcePlatformType windows +force_install_dir ") ||
		!strings.Contains(forced, " +app_update 1829350 validate +quit") {
		t.Fatalf("managed V Rising must install the Windows depot: %s", forced)
	}
	if repeated := withWineWindowsSteamPlatform(forced, payload); repeated != forced {
		t.Fatalf("platform directive was duplicated: %s", repeated)
	}
	payload["start_params"] = "custom-wine-launcher"
	if got := withWineWindowsSteamPlatform(command, payload); got != command {
		t.Fatalf("custom V Rising command was changed: %s", got)
	}
	payload["game_key"] = "v_rising_windows"
	payload["start_params"] = vRisingWineStartPrefix + "-persistentDataPath ./save-data"
	if got := withWineWindowsSteamPlatform(command, payload); got != command {
		t.Fatalf("Windows template was changed: %s", got)
	}
}

func TestVRisingWineLaunchKeepsTheWorkingDirectoryAndNativeArguments(t *testing.T) {
	bin := t.TempDir()
	instanceDir := filepath.Join(t.TempDir(), "V Rising (world)")
	if err := os.Mkdir(instanceDir, 0o750); err != nil {
		t.Fatal(err)
	}
	xvfb := filepath.Join(bin, "xvfb-run")
	if err := os.WriteFile(xvfb, []byte("#!/bin/sh\npwd\nprintf '%s\\n' \"$WINEPREFIX\" \"$@\"\n"), 0o750); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", bin+string(os.PathListSeparator)+os.Getenv("PATH"))
	template := vRisingWineStartPrefix + "-batchmode -nographics -persistentDataPath ./save-data -serverName {{arg:SERVER_NAME}} -gamePort {{PORT_GAME}} -queryPort {{PORT_QUERY}}"
	command, err := renderGameserverCommand(template, map[string]string{
		"SERVER_NAME": `Count's "new" world`,
		"PORT_GAME":   "27021",
		"PORT_QUERY":  "27022",
	})
	if err != nil {
		t.Fatal(err)
	}
	if _, err := writeStartScriptInGameDir(instanceDir, instanceDir, command); err != nil {
		t.Fatal(err)
	}
	output, err := exec.CommandContext(t.Context(), "/bin/bash", filepath.Join(instanceDir, "_easywi", "start.sh")).CombinedOutput()
	if err != nil {
		t.Fatalf("run the managed V Rising launch: %v, %s", err, output)
	}
	actual := strings.Split(strings.TrimSpace(string(output)), "\n")
	if len(actual) < 2 || actual[0] != instanceDir || !strings.HasSuffix(actual[1], "/.wine-vrising") {
		t.Fatalf("unexpected working directory or Wine state directory: %q", actual)
	}
	expected := []string{
		"-a", "wine", "./VRisingServer.exe", "-batchmode", "-nographics",
		"-persistentDataPath", "./save-data", "-serverName", `Count's "new" world`,
		"-gamePort", "27021", "-queryPort", "27022",
	}
	if !slices.Equal(actual[2:], expected) {
		t.Fatalf("unexpected Wine server arguments: got %q, want %q", actual[2:], expected)
	}
}

func TestVRisingWineRequiresRegularServerExecutable(t *testing.T) {
	payload := map[string]any{
		"game_key":     "v_rising",
		"steam_app_id": "1829350",
		"start_params": vRisingWineStartPrefix + "-persistentDataPath ./save-data",
	}
	dir := t.TempDir()
	path := filepath.Join(dir, "VRisingServer.exe")
	if err := verifySteamWineExecutable(dir, payload); err == nil {
		t.Fatal("a Linux-only depot lacks the Windows server binary")
	}
	if err := os.WriteFile(path, []byte("Windows PE fixture"), 0o640); err != nil {
		t.Fatal(err)
	}
	if err := verifySteamWineExecutable(dir, payload); err != nil {
		t.Fatal(err)
	}
}
