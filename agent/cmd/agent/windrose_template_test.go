package main

import (
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
)

func TestStockWindroseWineReinstallUsesWindowsDepotAndChecksItsExecutable(t *testing.T) {
	if runtime.GOOS != "linux" {
		t.Skip("Windrose Wine uses Linux")
	}
	payload := map[string]any{"game_key": "windrose", "steam_app_id": "4129620", "start_params": windroseWineStart}
	instance := t.TempDir()
	command := buildSteamCmdCommand("$STEAMCMD_EXEC", instance, "4129620", true)
	forced := withWineWindowsSteamPlatform(command, payload)
	if !strings.Contains(forced, " +@sSteamCmdForcePlatformType windows +force_install_dir ") || !strings.Contains(forced, " +app_update 4129620 validate ") {
		t.Fatalf("expected current Windows depot during reinstall: %s", forced)
	}
	if got := withWineWindowsSteamPlatform(forced, payload); got != forced {
		t.Fatalf("the Windows platform was set twice: %s", got)
	}
	for _, start := range []string{`exec {{arg:INSTANCE_DIR}}/` + windroseNativeExecutable + " R5 -log", windroseWineStart + " -custom"} {
		payload["start_params"] = start
		if got := withWineWindowsSteamPlatform(command, payload); got != command {
			t.Fatalf("unexpected Windows platform for %s", start)
		}
	}
	payload["start_params"] = windroseWineStart
	if err := verifySteamWineExecutable(instance, payload); err == nil {
		t.Fatal("missing Windows executable was not detected")
	}
	executable := filepath.Join(instance, filepath.FromSlash(windroseExeRelativePath))
	if err := os.MkdirAll(filepath.Dir(executable), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(executable, []byte("Windrose test executable"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := verifySteamWineExecutable(instance, payload); err != nil {
		t.Fatal(err)
	}
}
