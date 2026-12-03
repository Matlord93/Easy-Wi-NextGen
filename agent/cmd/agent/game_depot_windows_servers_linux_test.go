//go:build linux

package main

import (
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strings"
	"testing"
)

func TestGameDepotConanKeepsTheWorldDatabaseAndRequiresTheEnhancedLinuxRuntime(t *testing.T) {
	recipe, ok := readGameDepotRecipe(gameDepotTestPayload("443030", []any{"linux"}, true))
	if !ok {
		t.Fatal("expected Conan Enhanced Linux Shared recipe")
	}
	profile, ok := recipe.sharedUpdateProfile()
	if !ok || !profile.RequireStopped || !profile.DeferRunningAutoApply {
		t.Fatal("a Conan world database requires a stopped server before its build changes")
	}
	previous, live, staged := t.TempDir(), t.TempDir(), t.TempDir()
	const build = "27042000"
	writeCS2BuildFixture(t, staged, "steamapps/appmanifest_443030.acf", `"AppState" { "appid" "443030" "buildid" "27042000" }`)
	for _, file := range profile.UnmodifiedPaths {
		for _, path := range []string{previous, live, staged} {
			contents := "original"
			if path == staged {
				contents = "replacement"
			}
			writeCS2BuildFixture(t, path, file, contents)
			if slices.Contains(profile.Executables, file) {
				if err := os.Chmod(filepath.Join(path, file), 0o700); err != nil {
					t.Fatal(err)
				}
			}
		}
	}
	for _, file := range []string{
		"ConanSandbox/Saved/game_0.db",
		"ConanSandbox/Saved/game_0.db-wal",
		"ConanSandbox/Saved/Config/LinuxServer/ServerSettings.ini",
		"ConanSandbox/Mods/modlist.txt",
		"steamapps/workshop/content/440900/12345/mod.pak",
	} {
		writeCS2BuildFixture(t, live, file, "customer")
	}
	if err := verifyGameDepot(staged, recipe, build); err != nil {
		t.Fatal(err)
	}
	if err := mergeGameDepotOverlay(live, previous, staged, os.Geteuid(), os.Getegid(), profile); err != nil {
		t.Fatal(err)
	}
	for name, expected := range map[string]string{
		"ConanSandbox/Saved/game_0.db":                             "customer",
		"ConanSandbox/Saved/game_0.db-wal":                         "customer",
		"ConanSandbox/Saved/Config/LinuxServer/ServerSettings.ini": "customer",
		"ConanSandbox/Mods/modlist.txt":                            "customer",
		"steamapps/workshop/content/440900/12345/mod.pak":          "customer",
		conanEnhancedLinuxExecutable:                               "replacement",
	} {
		data, err := os.ReadFile(filepath.Join(staged, name))
		if err != nil || string(data) != expected {
			t.Errorf("staged %s: got %q with error %v, want %q", name, data, err, expected)
		}
	}
	writeCS2BuildFixture(t, live, conanEnhancedLinuxExecutable, "local binary patch")
	if err := verifyUnmodifiedGameDepotRuntime(live, previous, os.Geteuid(), os.Getegid(), profile); !errors.Is(err, errGameDepotRuntimeModified) {
		t.Fatalf("local runtime patch was not detected: %v", err)
	}
	if err := os.Remove(filepath.Join(staged, conanEnhancedLinuxExecutable)); err != nil {
		t.Fatal(err)
	}
	if err := verifyGameDepot(staged, recipe, build); err == nil {
		t.Fatal("incomplete or legacy Conan depot unexpectedly passed the native runtime check")
	}
}

func TestGameDepotConanLaunchesEnhancedBinaryWithItsMapAndPortArguments(t *testing.T) {
	instanceDir := filepath.Join(t.TempDir(), `conan host's "files"`)
	executable := filepath.Join(instanceDir, conanEnhancedLinuxExecutable)
	writeCS2BuildFixture(t, instanceDir, conanEnhancedLinuxExecutable, "#!/bin/sh\npwd\nprintf '%s\\n' \"$@\"\n")
	if err := os.Chmod(executable, 0o700); err != nil {
		t.Fatal(err)
	}
	const template = `exec {{arg:INSTANCE_DIR}}/ConanSandbox/Binaries/Linux/ConanSandboxServer-Linux-Shipping ConanSandbox -log -stdout -FullStdOutLogOutput -Port={{PORT_GAME}} -QueryPort={{PORT_QUERY}} -RconPort={{PORT_RCON}} -MaxPlayers=24 '-ini:Engine:[/Script/ConanSandbox.SystemSettings]:ModFileDownload.DownloadPortOffset=0'`
	command, err := renderGameserverCommand(template, map[string]string{
		"INSTANCE_DIR": instanceDir,
		"PORT_GAME":    "27021",
		"PORT_QUERY":   "27023",
		"PORT_RCON":    "27024",
	})
	if err != nil {
		t.Fatal(err)
	}
	scriptHome := t.TempDir()
	if _, err := writeStartScriptInGameDir(scriptHome, instanceDir, command); err != nil {
		t.Fatal(err)
	}
	script := filepath.Join(scriptHome, "_easywi", "start.sh")
	output, err := exec.CommandContext(t.Context(), "/bin/bash", script).CombinedOutput()
	if err != nil {
		t.Fatalf("run Conan startup: %v, %s", err, output)
	}
	expected := []string{
		instanceDir, "ConanSandbox", "-log", "-stdout", "-FullStdOutLogOutput",
		"-Port=27021", "-QueryPort=27023", "-RconPort=27024", "-MaxPlayers=24",
		"-ini:Engine:[/Script/ConanSandbox.SystemSettings]:ModFileDownload.DownloadPortOffset=0",
	}
	if actual := strings.Split(strings.TrimSpace(string(output)), "\n"); !slices.Equal(actual, expected) {
		t.Fatalf("unexpected Conan working directory or arguments: got %q, want %q", actual, expected)
	}
}
