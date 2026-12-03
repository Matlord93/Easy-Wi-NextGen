//go:build linux

package main

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"testing"
)

func TestStandaloneArchiveExchangePreservesWorldsAndAllowsRetry(t *testing.T) {
	tests := []struct {
		source, previousID, nextID, previousVersion, nextVersion, saves, config string
	}{
		{"factorio", "2001024", "2001025", "2.1.24", "2.1.25", "saves/world.zip", "server-settings.json"},
		{"terraria", "1461", "1462", "1.4.6.1", "1.4.6.2", "worlds/world.wld", "serverconfig.txt"},
	}
	for _, tt := range tests {
		t.Run(tt.source, func(t *testing.T) {
			pool := t.TempDir()
			current := filepath.Join(pool, "instance")
			writeStandaloneArchiveInstallFixture(t, current, tt.source, tt.previousID, tt.previousVersion)
			writeCS2BuildFixture(t, current, tt.saves, "customer world")
			writeCS2BuildFixture(t, current, tt.config, "customer configuration")
			writeCS2BuildFixture(t, current, "custom-map/metadata", "customer file")

			apply := func(commit bool) string {
				t.Helper()
				stage, err := os.MkdirTemp(pool, ".standalone-")
				if err != nil {
					t.Fatal(err)
				}
				server := filepath.Join(stage, "server")
				writeStandaloneArchiveInstallFixture(t, server, tt.source, tt.nextID, tt.nextVersion)
				writeCS2BuildFixture(t, server, tt.config, "publisher default")
				finish, err := activateStandaloneOfficialArchive(pool, current, stage, tt.source, os.Geteuid(), os.Getegid())
				if err != nil {
					t.Fatal(err)
				}
				finish(commit)
				return stage
			}
			assertCurrent := func(build, version string) {
				t.Helper()
				release, err := installedStandaloneOfficialArchive(current, tt.source)
				if err != nil || release.ID != build || release.Version != version {
					t.Fatalf("standalone publisher release: %v, %v", release, err)
				}
				assertGameBuildCloneFile(t, filepath.Join(current, tt.saves), "customer world")
				assertGameBuildCloneFile(t, filepath.Join(current, tt.config), "customer configuration")
				assertGameBuildCloneFile(t, filepath.Join(current, "custom-map/metadata"), "customer file")
			}
			for _, attempt := range []struct {
				commit         bool
				build, version string
			}{
				{false, tt.previousID, tt.previousVersion},
				{true, tt.nextID, tt.nextVersion},
			} {
				stage := apply(attempt.commit)
				assertCurrent(attempt.build, attempt.version)
				if _, err := os.Stat(stage); !errors.Is(err, os.ErrNotExist) {
					t.Fatalf("publisher staging was not cleaned: %v", err)
				}
			}
			if _, err := os.Stat(filepath.Join(pool, gameDepotCacheName)); !errors.Is(err, os.ErrNotExist) {
				t.Fatalf("standalone publisher installation created Shared Storage: %v", err)
			}
		})
	}
}

func TestStandaloneArchiveRequiresItsOwnMarker(t *testing.T) {
	path := t.TempDir()
	writeCS2BuildFixture(t, path, officialArchiveBuildMarker, "1462")
	release, err := installedStandaloneOfficialArchive(path, "terraria")
	if err != nil || release.ID != "" {
		t.Fatalf("an older publisher/Steam install should keep its old runtime: %+v, %v", release, err)
	}
	writeStandaloneArchiveInstallFixture(t, path, "terraria", "1462", "1.4.6.2")
	if _, err := installedStandaloneOfficialArchive(path, "factorio"); err == nil {
		t.Fatal("a marker for the wrong game must not reconfigure the runtime")
	}
}

func writeStandaloneArchiveInstallFixture(t *testing.T, path, source, build, version string) {
	t.Helper()
	profile, _ := officialArchiveProfile(source)
	if err := os.MkdirAll(filepath.Join(path, profile.GameDirectory), 0o700); err != nil {
		t.Fatal(err)
	}
	for _, executable := range profile.Executables {
		writeCS2BuildFixture(t, path, executable, "#!/bin/sh\n")
		if err := os.Chmod(filepath.Join(path, executable), 0o700); err != nil {
			t.Fatal(err)
		}
	}
	for _, file := range profile.RequiredFiles {
		writeCS2BuildFixture(t, path, file, "publisher stock")
	}
	data, err := json.Marshal(standaloneArchiveVersion{Source: source, Build: build, Version: version})
	if err != nil {
		t.Fatal(err)
	}
	writeCS2BuildFixture(t, path, standaloneArchiveMarker, string(data))
	writeCS2BuildFixture(t, path, officialArchiveBuildMarker, build)
}
