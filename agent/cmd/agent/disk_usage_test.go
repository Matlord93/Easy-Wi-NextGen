//go:build linux

package main

import (
	"os"
	"path/filepath"
	"strconv"
	"testing"

	"easywi/agent/internal/jobs"
)

func TestInstanceDiskScanMeasuresStoredGameDirectory(t *testing.T) {
	base := t.TempDir()
	gameDir := filepath.Join(base, "game files")
	if err := os.Mkdir(gameDir, 0750); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(gameDir, "save data"), make([]byte, 4096), 0600); err != nil {
		t.Fatal(err)
	}
	link := filepath.Join(base, "linked game")
	if err := os.Symlink(gameDir, link); err != nil {
		t.Fatal(err)
	}
	job := jobs.Job{ID: "disk-scan", Payload: map[string]any{"base_dir": base, "instance_dir": gameDir}}
	result, _ := handleInstanceDiskScan(job)
	used, err := strconv.ParseInt(result.Output["used_bytes"], 10, 64)
	if result.Status != "success" || result.Output["path"] != gameDir || err != nil || used < 4096 {
		t.Fatalf("unexpected disk scan result: %+v", result)
	}

	job.Payload["instance_dir"] = link
	result, _ = handleInstanceDiskScan(job)
	if result.Status != "failed" || result.Output["used_bytes"] != "" {
		t.Fatalf("expected failure for a symlink instead of a directory: %+v", result)
	}
}

func TestInstanceDiskScanResolvesLegacyAccountAfterBaseDirectoryChanges(t *testing.T) {
	configuredBase := t.TempDir()
	legacyBase := t.TempDir()
	account := filepath.Join(legacyBase, buildInstanceUsername("42", "13"))
	instanceDir := filepath.Join(account, "games", "server files")
	if err := os.MkdirAll(instanceDir, 0o750); err != nil {
		t.Fatal(err)
	}

	payload := map[string]any{
		"base_dir": configuredBase, "instance_dir": instanceDir, "customer_id": "42", "instance_id": "13",
	}
	if _, err := resolveInstanceDir(payload); err == nil {
		t.Fatal("the legacy installation must be outside the currently configured base")
	}
	resolved, err := resolveInstanceDiskScanDir(payload, legacyBase)
	if err != nil || resolved != instanceDir {
		t.Fatalf("resolved %q, want legacy directory %q: %v", resolved, instanceDir, err)
	}

	otherAccount := filepath.Join(legacyBase, buildInstanceUsername("42", "130"))
	if err := os.Mkdir(otherAccount, 0o750); err != nil {
		t.Fatal(err)
	}
	alias := filepath.Join(account, "alias")
	if err := os.Symlink(otherAccount, alias); err != nil {
		t.Fatal(err)
	}
	for _, path := range []string{legacyBase, otherAccount, alias, filepath.Join(alias, "nested")} {
		payload["instance_dir"] = path
		if _, err := resolveInstanceDiskScanDir(payload, legacyBase); err == nil {
			t.Fatalf("expected unsafe legacy path %q to be rejected", path)
		}
	}
	payload["instance_dir"] = instanceDir
	delete(payload, "customer_id")
	if _, err := resolveInstanceDiskScanDir(payload, legacyBase); err == nil {
		t.Fatal("expected missing customer ID to block the legacy fallback")
	}
}
