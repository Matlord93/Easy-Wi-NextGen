//go:build linux

package main

import (
	"archive/zip"
	"bytes"
	"encoding/binary"
	"errors"
	"io"
	"os"
	"path/filepath"
	"testing"
)

func TestGameDepotHytaleImportValidatesArchiveDirectoryAndLauncherManifest(t *testing.T) {
	const jarPath = "Server/HytaleServer.jar"
	const assetsPath = "Assets.zip"
	for _, tt := range []struct {
		name        string
		jarEntry    string
		jarManifest string
		truncated   bool
		wantErr     bool
	}{
		{"publisher files", "META-INF/MANIFEST.MF", "Manifest-Version: 1.0\r\nMain-Class: com.hypixel.hytale.Main\r\n\r\n", false, false},
		{"missing JAR manifest", "not-a-manifest", "", false, true},
		{"missing main class", "META-INF/MANIFEST.MF", "Manifest-Version: 1.0\r\n\r\n", false, true},
		{"truncated asset archive", "META-INF/MANIFEST.MF", "Main-Class: com.hypixel.hytale.Main\r\n", true, true},
	} {
		t.Run(tt.name, func(t *testing.T) {
			dir := t.TempDir()
			writeCS2BuildFixture(t, dir, jarPath, hytaleArchiveFixture(t, tt.jarEntry, tt.jarManifest))
			assets := hytaleArchiveFixture(t, "asset.json", "{}")
			if tt.truncated {
				assets = assets[:4]
			}
			writeCS2BuildFixture(t, dir, assetsPath, assets)
			root, err := os.OpenRoot(dir)
			if err != nil {
				t.Fatal(err)
			}
			defer func() { _ = root.Close() }()
			if err := verifyHytaleDepotImport(root); (err != nil) != tt.wantErr {
				t.Fatalf("unexpected import result: %v", err)
			}
		})
	}
}

func TestGameDepotHytaleImportBoundsZip64DirectoryBeforeAllocation(t *testing.T) {
	var data [56 + 20 + 22]byte
	footer, locator, end := data[:56], data[56:76], data[76:]
	copy(footer, []byte("PK\x06\x06"))
	binary.LittleEndian.PutUint64(footer[4:], 44)
	binary.LittleEndian.PutUint64(footer[40:], 4<<20)
	copy(locator, []byte("PK\x06\x07"))
	binary.LittleEndian.PutUint32(locator[16:], 1)
	copy(end, []byte("PK\x05\x06"))
	binary.LittleEndian.PutUint16(end[8:], 65535)
	binary.LittleEndian.PutUint16(end[10:], 65535)

	for _, count := range []uint64{70_000, hytaleZipEntryLimit + 1} {
		binary.LittleEndian.PutUint64(footer[24:], count)
		binary.LittleEndian.PutUint64(footer[32:], count)
		err := checkHytaleZipMetadata(bytes.NewReader(data[:]), int64(len(data)))
		if (err != nil) != (count > hytaleZipEntryLimit) {
			t.Fatalf("zip64 directory with %d entries: %v", count, err)
		}
	}
}

func hytaleArchiveFixture(t *testing.T, name, data string) string {
	t.Helper()
	var buffer bytes.Buffer
	writer := zip.NewWriter(&buffer)
	entry, err := writer.Create(name)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := io.WriteString(entry, data); err != nil {
		t.Fatal(err)
	}
	if err := writer.Close(); err != nil {
		t.Fatal(err)
	}
	return buffer.String()
}

func TestGameDepotHytaleRuntimeRequiresJava25(t *testing.T) {
	dir := t.TempDir()
	t.Setenv("PATH", dir)
	java := filepath.Join(dir, "java")
	if err := os.WriteFile(java, []byte("#!/bin/sh\nprintf '%s\\n' 'openjdk version \"21.0.1\"' >&2\n"), 0o700); err != nil {
		t.Fatal(err)
	}
	if hytaleSharedDepotRuntimeAvailable() {
		t.Fatal("Java 21 must not advertise Hytale Shared Storage")
	}
	if err := os.WriteFile(java+"25", []byte("#!/bin/sh\nprintf '%s\\n' 'openjdk version \"25.0.1\"' >&2\n"), 0o700); err != nil {
		t.Fatal(err)
	}
	if !hytaleSharedDepotRuntimeAvailable() {
		t.Fatal("the game role's Java 25 executable must advertise Hytale Shared Storage")
	}
}

func TestGameDepotHytaleRejectsCredentialsAndStateInPublishedSnapshots(t *testing.T) {
	for _, privatePath := range []string{
		".hytale-downloader-credentials.json", "Server/auth.enc", "Server/auth.key",
		"Server/Licenses/auth.key", "Server/Licenses/.hytale-downloader-credentials.json",
		"Server/config.json", "Server/universe/worlds/default/config.json", "start.sh",
	} {
		t.Run(privatePath, func(t *testing.T) {
			dir := t.TempDir()
			for _, archive := range []string{"Assets.zip", "Server/HytaleServer.jar"} {
				writeCS2BuildFixture(t, dir, archive, "PK\x03\x04published runtime")
			}
			writeCS2BuildFixture(t, dir, "Server/HytaleServer.aot", "optional compiled JDK cache")
			writeCS2BuildFixture(t, dir, "Server/Licenses/LICENSE.txt", "publisher license text")
			root, err := os.OpenRoot(dir)
			if err != nil {
				t.Fatal(err)
			}
			defer func() { _ = root.Close() }()

			if err := verifyHytaleSharedDepot(root); err != nil {
				t.Fatalf("rejected clean publisher files: %v", err)
			}
			writeCS2BuildFixture(t, dir, privatePath, "data that cannot be published")
			if err := verifyHytaleSharedDepot(root); err == nil {
				t.Fatalf("accepted private path %q into shared publisher files", privatePath)
			}
		})
	}
}

func TestGameDepotHytaleUpdatePreservesInstanceAuthenticationAndWorlds(t *testing.T) {
	previous, live, staged := t.TempDir(), t.TempDir(), t.TempDir()
	for _, path := range hytaleSharedDepotProfile().RequiredFiles {
		for _, old := range []string{previous, live} {
			writeCS2BuildFixture(t, old, path, "PK\x03\x04old runtime")
		}
		writeCS2BuildFixture(t, staged, path, "PK\x03\x04new runtime")
	}
	privatePaths := []string{
		"Server/auth.enc", "Server/auth.key", "Server/config.json",
		"Server/universe/worlds/default/config.json", "Server/mods/custom.jar",
	}
	for _, path := range privatePaths {
		writeCS2BuildFixture(t, live, path, "private data")
		if err := os.Chmod(filepath.Join(live, path), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	if err := mergeGameDepotOverlay(live, previous, staged, os.Geteuid(), os.Getegid(), hytaleSharedDepotProfile()); err != nil {
		t.Fatal(err)
	}
	for _, name := range privatePaths {
		path := filepath.Join(staged, name)
		data, err := os.ReadFile(path)
		if err != nil || string(data) != "private data" {
			t.Fatalf("staged %s content = %q, err = %v", name, data, err)
		}
		info, err := os.Stat(path)
		if err != nil || info.Mode().Perm() != 0o600 {
			t.Fatalf("staged %s lost its private permissions: %v, %v", name, info, err)
		}
	}
	for _, name := range hytaleSharedDepotProfile().RequiredFiles {
		data, err := os.ReadFile(filepath.Join(staged, name))
		if err != nil || string(data) != "PK\x03\x04new runtime" {
			t.Fatalf("staged %s content = %q, err = %v", name, data, err)
		}
	}
}

func TestGameDepotHytaleUpdateProtectsThePublisherAssets(t *testing.T) {
	previous, live := t.TempDir(), t.TempDir()
	writeCS2BuildFixture(t, previous, "Assets.zip", "official original")
	writeCS2BuildFixture(t, live, "Assets.zip", "modified assets")
	if err := verifyUnmodifiedGameDepotRuntime(live, previous, os.Geteuid(), os.Getegid(), hytaleSharedDepotProfile()); !errors.Is(err, errGameDepotRuntimeModified) {
		t.Fatalf("expected changed assets to require a manual update, got %v", err)
	}
}
