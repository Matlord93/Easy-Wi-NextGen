//go:build linux

package main

import (
	"archive/tar"
	"archive/zip"
	"bytes"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

func TestOfficialArchiveMetadataPinsPublisherAssetAndChecksum(t *testing.T) {
	checksum := strings.Repeat("a", 64)
	build, err := parseFactorioArchive("2.11.3", checksum+"  factorio-headless_linux_2.11.3.tar.xz\n")
	if err != nil || build.ID != "2011003" || build.Checksum != checksum ||
		build.URL != "https://factorio.com/get-download/2.11.3/headless/linux64" {
		t.Fatalf("unexpected Factorio release: %+v, %v", build, err)
	}
	next, err := parseFactorioArchive("2.1.13", checksum+"  factorio-headless_linux_2.1.13.tar.xz\n")
	if err != nil || next.ID == build.ID {
		t.Fatalf("ambiguous Factorio pins: %+v and %+v, %v", next, build, err)
	}
	if _, err := parseFactorioArchive("2.11.3", checksum+"  factorio-headless_linux-arm64_2.11.3.tar.xz\n"); err == nil {
		t.Fatal("Factorio must require the published checksum of the exact linux64 asset")
	}
	client, err := publisherArchiveClient("factorio", build)
	if err != nil {
		t.Fatal(err)
	}
	initial, err := http.NewRequest(http.MethodGet, build.URL, nil)
	if err != nil {
		t.Fatal(err)
	}
	for _, tt := range []struct {
		url     string
		allowed bool
	}{
		{"https://dl.factorio.com/releases/2.11.3_id/factorio-headless_linux_2.11.3.tar.xz?secure=token", true},
		{"https://dl.factorio.com/releases/2.11.4_id/factorio-headless_linux_2.11.4.tar.xz", false},
		{"https://dl.factorio.com.example.test/releases/id/factorio-headless_linux_2.11.3.tar.xz", false},
		{"http://dl.factorio.com/releases/id/factorio-headless_linux_2.11.3.tar.xz", false},
	} {
		target, err := http.NewRequest(http.MethodGet, tt.url, nil)
		if err != nil {
			t.Fatal(err)
		}
		if err := client.CheckRedirect(target, []*http.Request{initial}); (err == nil) != tt.allowed {
			t.Errorf("unexpected result for %q: %v", tt.url, err)
		}
	}
	terraria, err := parseTerrariaArchive([]byte(`{"expandtemplates":{"wikitext":"1.4.6.2"}}`))
	if err != nil || terraria.ID != "1462" || terraria.URL != "https://terraria.org/api/download/pc-dedicated-server/terraria-server-1462.zip" {
		t.Fatalf("unexpected Terraria release: %+v, %v", terraria, err)
	}
	if _, err := parseTerrariaArchive([]byte(`{"expandtemplates":{"wikitext":"https://example.test/a.zip"}}`)); err == nil {
		t.Fatal("Terraria metadata must only select a version, not a download URL")
	}
}

func TestOfficialArchiveExtractionKeepsLinuxFilesAndRejectsLinksAndTraversal(t *testing.T) {
	for _, tt := range []struct {
		name     string
		typeFlag byte
		reject   bool
	}{
		{"factorio/bin/x64/factorio", tar.TypeReg, false},
		{"factorio/../outside", tar.TypeReg, true},
		{"factorio/device", tar.TypeFifo, true},
		{"factorio/link", tar.TypeSymlink, true},
	} {
		t.Run(tt.name, func(t *testing.T) {
			var data bytes.Buffer
			writer := tar.NewWriter(&data)
			header := tar.Header{Name: tt.name, Typeflag: tt.typeFlag, Mode: 0o4755}
			if tt.typeFlag == tar.TypeReg {
				header.Size = 4
			}
			if err := writer.WriteHeader(&header); err != nil {
				t.Fatal(err)
			}
			if tt.typeFlag == tar.TypeReg {
				if _, err := writer.Write([]byte("test")); err != nil {
					t.Fatal(err)
				}
			}
			if err := writer.Close(); err != nil {
				t.Fatal(err)
			}
			root, err := os.OpenRoot(t.TempDir())
			if err != nil {
				t.Fatal(err)
			}
			t.Cleanup(func() { _ = root.Close() })
			if err := extractFactorioTar(tar.NewReader(&data), root); (err != nil) != tt.reject {
				t.Fatalf("unexpected unpacking result: %v", err)
			}
			if !tt.reject {
				info, err := root.Stat(factorioArchiveExecutable)
				if err != nil || info.Mode() != 0o755 {
					t.Fatalf("wrong executable permissions: %v, %v", info, err)
				}
			}
		})
	}

	directory := t.TempDir()
	snapshot, err := os.Create(filepath.Join(directory, "server.zip"))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = snapshot.Close() })
	zipWriter := zip.NewWriter(snapshot)
	for _, name := range []string{"1462/Linux/TerrariaServer.bin.x86_64", "1462/Windows/TerrariaServer.exe"} {
		entry, err := zipWriter.Create(name)
		if err != nil {
			t.Fatal(err)
		}
		if _, err := entry.Write([]byte("test")); err != nil {
			t.Fatal(err)
		}
	}
	if err := zipWriter.Close(); err != nil {
		t.Fatal(err)
	}
	root, err := os.OpenRoot(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = root.Close() })
	if err := unpackTerrariaArchive(snapshot, root, "1462"); err != nil {
		t.Fatal(err)
	}
	if info, err := root.Stat(terrariaArchiveExecutable); err != nil || info.Mode() != 0o744 {
		t.Fatalf("Terraria executable missing or lacks launch permission: %v, %v", info, err)
	}
	if _, err := root.Stat("TerrariaServer.exe"); !os.IsNotExist(err) {
		t.Fatalf("Windows build was materialized: %v", err)
	}
}

func TestOfficialArchiveLaunchersInitializeOnlyMissingWorldAndConfig(t *testing.T) {
	for _, tt := range []struct {
		source, launcher, command, executable, config, stub, args string
	}{
		{
			"factorio", factorioArchiveLauncher, factorioArchiveStart, factorioArchiveExecutable, "server-settings.json",
			"#!/bin/bash\nif [[ $1 = --create ]]; then printf 'world' > \"$2\"; exit; fi\nprintf '%s ' \"$@\"\n",
			"--start-server-load-latest --server-settings server-settings.json --port 32768 ",
		},
		{
			"terraria", terrariaArchiveLauncher, terrariaArchiveStart, terrariaArchiveExecutable, "serverconfig.txt",
			"#!/bin/bash\nprintf '%s ' \"$@\"\n",
			"-config serverconfig.txt -port 32768 -noupnp ",
		},
	} {
		t.Run(tt.source, func(t *testing.T) {
			dir := t.TempDir()
			binary := filepath.Join(dir, tt.executable)
			if err := os.MkdirAll(filepath.Dir(binary), 0o755); err != nil {
				t.Fatal(err)
			}
			if err := os.WriteFile(binary, []byte(tt.stub), 0o755); err != nil {
				t.Fatal(err)
			}
			if err := os.WriteFile(filepath.Join(dir, tt.launcher), []byte(tt.command), 0o755); err != nil {
				t.Fatal(err)
			}
			if tt.source == "factorio" {
				defaults, err := prepareFactorioArchiveConfigSeed([]byte(`{"description":"upstream example","visibility":{"public":true,"lan":true},"autosave_slots":5}`))
				if err != nil || !bytes.Contains(defaults, []byte(`"autosave_slots":5`)) || !bytes.Contains(defaults, []byte(`"public":false`)) {
					t.Fatalf("Factorio did not preserve the published settings schema: %s, %v", defaults, err)
				}
				if err := os.WriteFile(filepath.Join(dir, factorioArchiveConfigSeed), defaults, 0o644); err != nil {
					t.Fatal(err)
				}
			}
			run := func() {
				t.Helper()
				cmd := exec.CommandContext(t.Context(), filepath.Join(dir, tt.launcher), "32768", "12")
				cmd.Dir = dir
				output, err := cmd.CombinedOutput()
				if err != nil || string(output) != tt.args {
					t.Fatalf("launcher failed: %s (%v)", output, err)
				}
			}
			run()
			configPath := filepath.Join(dir, tt.config)
			config, err := os.ReadFile(configPath)
			if err != nil || !bytes.Contains(config, []byte("12")) {
				t.Fatalf("missing initial config with booked slot count: %s, %v", config, err)
			}
			if err := os.WriteFile(configPath, []byte("custom"), 0o600); err != nil {
				t.Fatal(err)
			}
			if tt.source == "factorio" {
				if err := os.WriteFile(filepath.Join(dir, "saves/easywi.zip"), []byte("retained world"), 0o600); err != nil {
					t.Fatal(err)
				}
			}
			run()
			if config, err := os.ReadFile(configPath); err != nil || string(config) != "custom" {
				t.Fatalf("existing config changed: %s, %v", config, err)
			}
			if tt.source == "factorio" {
				save, err := os.ReadFile(filepath.Join(dir, "saves/easywi.zip"))
				if err != nil || string(save) != "retained world" {
					t.Fatalf("existing Factorio world changed: %s, %v", save, err)
				}
			}
		})
	}
}
