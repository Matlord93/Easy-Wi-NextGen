//go:build linux

package main

import (
	"os"
	"path/filepath"
	"testing"

	"golang.org/x/sys/unix"
)

func TestDownloadedPalworldSteamClientPrefersThePublisherLibrary(t *testing.T) {
	depot := t.TempDir()
	uid := os.Geteuid()
	if err := verifyDownloadedPalworldSteamClient(depot, uid); err == nil {
		t.Fatal("an incomplete build was accepted without a Steam library")
	}
	writeCS2BuildFixture(t, depot, palworldSteamClientFallback, "SteamCMD runtime")
	if err := verifyDownloadedPalworldSteamClient(depot, uid); err != nil {
		t.Fatal(err)
	}
	writeCS2BuildFixture(t, depot, palworldSteamClient, "")
	if err := verifyDownloadedPalworldSteamClient(depot, uid); err == nil {
		t.Fatal("the SteamCMD fallback masked an empty publisher library")
	}
	if err := os.Remove(filepath.Join(depot, palworldSteamClient)); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(filepath.Join(depot, palworldSteamClientFallback), filepath.Join(depot, palworldSteamClient)); err != nil {
		t.Fatal(err)
	}
	if err := verifyDownloadedPalworldSteamClient(depot, uid); err == nil {
		t.Fatal("a symbolic link was accepted as the publisher library")
	}
	if err := os.Remove(filepath.Join(depot, palworldSteamClient)); err != nil {
		t.Fatal(err)
	}
	writeCS2BuildFixture(t, depot, palworldSteamClient, "publisher runtime")
	if err := verifyDownloadedPalworldSteamClient(depot, uid); err != nil {
		t.Fatal(err)
	}
}

func TestPrepareSteamDepotExecutableAddsOnlyOwnerExecute(t *testing.T) {
	for _, test := range []struct {
		name          string
		appID         string
		platforms     []string
		paths         []string
		publisherMode os.FileMode
	}{
		{"Satisfactory", "1690800", []string{"linux"}, []string{satisfactoryLinuxLauncher, satisfactoryLinuxExecutable}, 0o640},
		{"Valheim", "896660", []string{"linux"}, []string{"valheim_server.x86_64"}, 0o600},
		{"ARK", "376030", []string{"linux"}, []string{arkLinuxExecutable}, 0o640},
		{"Conan Enhanced", "443030", []string{"linux"}, []string{conanEnhancedLinuxExecutable}, 0o640},
		{"Palworld", "2394010", []string{"linux"}, []string{"PalServer.sh", "Pal/Binaries/Linux/PalServer-Linux-Shipping"}, 0o600},
		{"Project Zomboid", "380870", []string{"linux"}, []string{"start-server.sh", "ProjectZomboid64", "jre64/bin/java"}, 0o600},
		{"Left 4 Dead 2 hybrid depot", "222860", []string{"windows", "linux"}, []string{"srcds_run"}, 0o644},
	} {
		t.Run(test.name, func(t *testing.T) {
			depot := t.TempDir()
			for _, path := range test.paths {
				writeCS2BuildFixture(t, depot, path, "publisher executable")
				if err := os.Chmod(filepath.Join(depot, path), test.publisherMode); err != nil {
					t.Fatal(err)
				}
			}
			unrelated := filepath.Join(depot, "publisher-data")
			if err := os.WriteFile(unrelated, []byte("other publisher file"), 0o600); err != nil {
				t.Fatal(err)
			}

			recipe := gameDepotRecipe{AppID: test.appID, Platforms: test.platforms, RequireReflink: true}
			for range 2 {
				if err := prepareSteamDepotExecutable(depot, recipe, os.Geteuid()); err != nil {
					t.Fatal(err)
				}
			}
			for _, path := range test.paths {
				info, err := os.Stat(filepath.Join(depot, path))
				if err != nil {
					t.Fatal(err)
				}
				if got, want := info.Mode().Perm(), test.publisherMode|0o100; got != want {
					t.Errorf("publisher executable %q mode = %#o, want %#o", path, got, want)
				}
			}
			info, err := os.Stat(unrelated)
			if err != nil {
				t.Fatal(err)
			}
			if got := info.Mode().Perm(); got != 0o600 {
				t.Errorf("unrelated publisher file mode = %#o, want 0600", got)
			}
		})
	}
}

func TestPrepareSteamDepotExecutableLeavesOtherDepotsUntouched(t *testing.T) {
	for _, recipe := range []gameDepotRecipe{
		{AppID: "896660", Platforms: []string{"windows"}},
		{AppID: "480", Platforms: []string{"linux"}},
		{Source: "factorio", Platforms: []string{"linux"}},
	} {
		t.Run(recipe.identity(), func(t *testing.T) {
			// These recipes must return without inspecting the download directory.
			if err := prepareSteamDepotExecutable(filepath.Join(t.TempDir(), "not-downloaded"), recipe, os.Geteuid()); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestPrepareSteamDepotExecutableRejectsLinks(t *testing.T) {
	for _, test := range []struct {
		name string
		link func(oldname, newname string) error
	}{
		{"symlink", os.Symlink},
		{"hard link", os.Link},
	} {
		t.Run(test.name, func(t *testing.T) {
			outside := filepath.Join(t.TempDir(), "other-file")
			if err := os.WriteFile(outside, []byte("unrelated data"), 0o600); err != nil {
				t.Fatal(err)
			}
			depot := t.TempDir()
			binary := filepath.Join(depot, conanEnhancedLinuxExecutable)
			if err := os.MkdirAll(filepath.Dir(binary), 0o700); err != nil {
				t.Fatal(err)
			}
			if err := test.link(outside, binary); err != nil {
				t.Fatal(err)
			}
			recipe := gameDepotRecipe{AppID: "443030", Platforms: []string{"linux"}, RequireReflink: true}
			if err := prepareSteamDepotExecutable(depot, recipe, os.Geteuid()); err == nil {
				t.Fatal("the Steam depot executable is a link")
			}
			info, err := os.Stat(outside)
			if err != nil {
				t.Fatal(err)
			}
			if got := info.Mode().Perm(); got != 0o600 {
				t.Errorf("linked file mode = %#o, want 0600", got)
			}
		})
	}
}

func TestPrepareSteamDepotExecutableRejectsFIFO(t *testing.T) {
	depot := t.TempDir()
	binary := filepath.Join(depot, arkLinuxExecutable)
	if err := os.MkdirAll(filepath.Dir(binary), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := unix.Mkfifo(binary, 0o600); err != nil {
		t.Fatal(err)
	}
	recipe := gameDepotRecipe{AppID: "376030", Platforms: []string{"linux"}, RequireReflink: true}
	if err := prepareSteamDepotExecutable(depot, recipe, os.Geteuid()); err == nil {
		t.Fatal("the Steam depot executable is a FIFO")
	}
}
