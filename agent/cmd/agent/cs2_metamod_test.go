package main

import (
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"easywi/agent/internal/jobs"
)

const testCS2GameInfo = "GameInfo\r\n{\r\n\tFileSystem {\r\n\t\tSearchPaths\r\n\t\t{\r\n\t\t\t// Game csgo/addons/metamod\r\n\t\t\t\"Game\"  \"csgo\"\r\n\t\t}\r\n\t}\r\n}\r\n"

func TestCS2MetaModAddonInstallsAndReappliesSearchPath(t *testing.T) {
	baseDir := t.TempDir()
	instanceDir := filepath.Join(baseDir, "gs24")
	cssDir := filepath.Join(instanceDir, "game", "csgo")
	if err := os.MkdirAll(cssDir, 0755); err != nil {
		t.Fatal(err)
	}
	gameInfo := filepath.Join(cssDir, "gameinfo.gi")
	archive := buildAddonTarGz(t, map[string]string{"addons/metamod/bin/server.so": "metamod"})
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		_, _ = w.Write(archive)
	}))
	t.Cleanup(server.Close)
	job := jobs.Job{ID: "cs2-metamod", Payload: map[string]any{
		"instance_dir": instanceDir, "base_dir": baseDir,
		"plugin_id": "123", "plugin_name": "MetaMod:Source", "plugin_version": "2.0.0",
		"plugin_download_url":   server.URL + "/metamod-linux.tar.gz",
		"plugin_extract_subdir": "game/csgo",
	}}
	for _, update := range []bool{false, true} {
		if err := os.WriteFile(gameInfo, []byte(testCS2GameInfo), 0640); err != nil {
			t.Fatal(err)
		}
		result, _ := handleInstanceAddonInstallUpdate(job, update)
		if result.Status != "success" {
			t.Fatalf("update=%v: addon job failed: %v", update, result.Output)
		}
		data, err := os.ReadFile(gameInfo)
		if err != nil {
			t.Fatal(err)
		}
		if !strings.Contains(string(data), "\r\n\t\t\tGame\tcsgo/addons/metamod\r\n\t\t\t\"Game\"  \"csgo\"") {
			t.Fatalf("SearchPaths was not fixed: %s", data)
		}
		info, err := os.Stat(gameInfo)
		if err != nil || info.Mode().Perm() != 0640 {
			t.Fatalf("file mode not retained: %v, %v", info, err)
		}
		alreadyPatched, err := insertCS2MetamodSearchPath(string(data))
		if err != nil || alreadyPatched != string(data) {
			t.Fatalf("repeated patch must be stable: %v", err)
		}
	}
	if err := os.WriteFile(gameInfo, []byte(testCS2GameInfo), 0640); err != nil {
		t.Fatal(err)
	}
	if err := reapplyCS2MetamodSearchPath(instanceDir); err != nil {
		t.Fatal(err)
	}
	data, err := os.ReadFile(gameInfo)
	if err != nil || !strings.Contains(string(data), "\r\n\t\t\tGame\tcsgo/addons/metamod") {
		t.Fatalf("MetaMod was not re-enabled after the game replaced gameinfo.gi: %s (%v)", data, err)
	}
}

func TestCS2MetaModSearchPathRequiresSearchPathsBlock(t *testing.T) {
	unrelated := "GameInfo { OtherBlock { Game csgo } }"
	if updated, err := insertCS2MetamodSearchPath(unrelated); err == nil || updated != unrelated {
		t.Fatalf("unexpected change outside SearchPaths: %q (%v)", updated, err)
	}
}

func TestAddonUpdateDownloadFailureKeepsOldFiles(t *testing.T) {
	baseDir := t.TempDir()
	instanceDir := filepath.Join(baseDir, "gs25")
	if err := os.MkdirAll(instanceDir, 0755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(instanceDir, "existing.cfg"), []byte("installed"), 0644); err != nil {
		t.Fatal(err)
	}
	if err := writeAddonManifest(instanceDir, "123", addonManifest{PluginID: "123", Entries: []string{"existing.cfg"}}); err != nil {
		t.Fatal(err)
	}
	server := httptest.NewServer(http.NotFoundHandler())
	t.Cleanup(server.Close)
	result, _ := handleInstanceAddonUpdate(jobs.Job{ID: "download-fails", Payload: map[string]any{
		"instance_dir": instanceDir, "base_dir": baseDir,
		"plugin_id": "123", "plugin_download_url": server.URL + "/missing.zip",
	}})
	if result.Status != "failed" {
		t.Fatalf("expected failed job, got %s", result.Status)
	}
	if data, err := os.ReadFile(filepath.Join(instanceDir, "existing.cfg")); err != nil || string(data) != "installed" {
		t.Fatalf("the existing addon was lost: %q (%v)", data, err)
	}
}
