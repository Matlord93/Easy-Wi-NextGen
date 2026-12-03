//go:build linux

package main

import (
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestSquadDepotProfileVerifiesNativeRuntimeAndPreservesPrivateFiles(t *testing.T) {
	const oldBuild, newBuild = "123456", "234567"
	previous, live, stage := t.TempDir(), t.TempDir(), t.TempDir()
	recipe := gameDepotRecipe{AppID: "403240", Platforms: []string{"linux"}, RequireReflink: true}
	profile, supported := recipe.sharedUpdateProfile()
	if !supported {
		t.Fatal("the public Linux depot must have a Shared update profile")
	}
	const license = "SquadGame/ServerConfig/License.cfg"
	for _, root := range []string{previous, live, stage} {
		for _, name := range profile.Executables {
			writeCS2BuildFixture(t, root, name, "synthetic native runtime")
			if err := os.Chmod(filepath.Join(root, name), 0o700); err != nil {
				t.Fatal(err)
			}
		}
		for _, name := range profile.RequiredFiles {
			writeCS2BuildFixture(t, root, name, "synthetic depot data")
		}
		writeCS2BuildFixture(t, root, license, "")
	}
	writeCS2BuildFixture(t, previous, "steamapps/appmanifest_403240.acf", `"AppState" { "appid" "403240" "buildid" "`+oldBuild+`" }`)
	writeCS2BuildFixture(t, stage, "steamapps/appmanifest_403240.acf", `"AppState" { "appid" "403240" "buildid" "`+newBuild+`" }`)
	if err := verifyGameDepot(previous, recipe, oldBuild); err != nil {
		t.Fatal(err)
	}
	launcher := filepath.Join(stage, "SquadGameServer.sh")
	if err := os.Remove(launcher); err != nil {
		t.Fatal(err)
	}
	if err := verifyGameDepot(stage, recipe, newBuild); err == nil || !strings.Contains(err.Error(), "SquadGameServer.sh") {
		t.Fatalf("the incomplete Linux build must be rejected: %v", err)
	}
	writeCS2BuildFixture(t, stage, "SquadGameServer.sh", "new vendor launcher")
	if err := os.Chmod(launcher, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := verifyGameDepot(stage, recipe, newBuild); err != nil {
		t.Fatal(err)
	}

	localFiles := map[string]string{
		license:                           "local server license",
		"SquadGame/ServerConfig/Rcon.cfg": "Password=test-fixture",
		"SquadGame/Saved/Config/LinuxServer/Game.ini": "[Fixture]\nSeverity=0\n",
		"SquadGame/Plugins/Mods/100/installed.txt":    "local mod data",
		"steamapps/workshop/appworkshop_393380.acf":   "workshop install state",
	}
	for name, content := range localFiles {
		writeCS2BuildFixture(t, live, name, content)
	}
	if err := mergeGameDepotOverlay(live, previous, stage, os.Geteuid(), os.Getegid(), profile); err != nil {
		t.Fatal(err)
	}
	for name, content := range localFiles {
		got, err := os.ReadFile(filepath.Join(stage, name))
		if err != nil || string(got) != content {
			t.Errorf("staged file %s lost instance data: %v", name, err)
		}
	}
	got, err := os.ReadFile(launcher)
	if err != nil || string(got) != "new vendor launcher" {
		t.Fatalf("the new runtime must keep its Steam launcher: %q, %v", got, err)
	}
	writeCS2BuildFixture(t, live, "SquadGameServer.sh", "operator's launcher")
	if err := verifyUnmodifiedGameDepotRuntime(live, previous, os.Geteuid(), os.Getegid(), profile); !errors.Is(err, errGameDepotRuntimeModified) {
		t.Fatalf("a customized launcher must block automatic activation: %v", err)
	}
}
