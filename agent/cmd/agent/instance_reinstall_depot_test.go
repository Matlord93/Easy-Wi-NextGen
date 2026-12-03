package main

import (
	"os"
	"path/filepath"
	"testing"

	"easywi/agent/internal/jobs"
)

func TestGameserverReinstallStagesDepotBeforeReplacingTheInstance(t *testing.T) {
	pool := t.TempDir()
	instance := filepath.Join(pool, "server")
	if err := os.Mkdir(instance, 0o750); err != nil {
		t.Fatal(err)
	}
	oldSave := filepath.Join(instance, "old-save")
	if err := os.WriteFile(oldSave, []byte("previous world"), 0o600); err != nil {
		t.Fatal(err)
	}
	originalInstaller := reinstallGameDepot
	t.Cleanup(func() { reinstallGameDepot = originalInstaller })
	reinstallGameDepot = func(_ jobs.Job, actualPool, stage string, _, _ int, _ JobLogSender) (gameDepotCacheResult, error) {
		if actualPool != pool || stage == instance {
			t.Fatalf("expected the same storage pool and a separate stage, got %q and %q", actualPool, stage)
		}
		if err := os.WriteFile(filepath.Join(stage, "game.bin"), []byte("published build"), 0o600); err != nil {
			t.Fatal(err)
		}
		return gameDepotCacheResult{buildID: "42", mode: "reflink"}, nil
	}

	result, staging, err := stageGameDepotForReinstall(testReinstallDepotJob(true), pool, 123, 123, nil)
	if err != nil || result.buildID != "42" || staging == "" {
		t.Fatalf("game build was not staged: %+v %q %v", result, staging, err)
	}
	if content, err := os.ReadFile(oldSave); err != nil || string(content) != "previous world" {
		t.Fatalf("staging changed the old installation: %q, %v", content, err)
	}

	if err := os.RemoveAll(instance); err != nil {
		t.Fatal(err)
	}
	if err := publishReinstallGameDepot(pool, filepath.Join(staging, "server"), instance); err != nil {
		t.Fatal(err)
	}
	if content, err := os.ReadFile(filepath.Join(instance, "game.bin")); err != nil || string(content) != "published build" {
		t.Fatalf("the build was not published to the original instance path: %q, %v", content, err)
	}
}

func TestGameserverReinstallOnlyFallsBackAfterAnOptionalMiss(t *testing.T) {
	pool := t.TempDir()
	originalInstaller := reinstallGameDepot
	t.Cleanup(func() { reinstallGameDepot = originalInstaller })
	reinstallGameDepot = func(_ jobs.Job, _, _ string, _, _ int, _ JobLogSender) (gameDepotCacheResult, error) {
		return gameDepotCacheResult{}, nil
	}

	for _, required := range []bool{false, true} {
		result, stage, err := stageGameDepotForReinstall(testReinstallDepotJob(required), pool, 123, 123, nil)
		if (err != nil) != required || result.buildID != "" || stage != "" {
			t.Fatalf("unexpected result with required=%t: %+v %q %v", required, result, stage, err)
		}
	}
	entries, err := os.ReadDir(pool)
	if err != nil || len(entries) != 0 {
		t.Fatalf("temporary game files were left behind: %v, %v", entries, err)
	}
}

func TestGameserverReinstallRejectsIncompleteRequiredDepot(t *testing.T) {
	job := jobs.Job{Payload: map[string]any{
		"game_depot_cache": map[string]any{"require_reflink": true},
	}}
	if cached, staged, err := stageGameDepotForReinstall(job, t.TempDir(), 123, 123, nil); err == nil || cached.buildID != "" || staged != "" {
		t.Fatalf("required shared storage was bypassed: %+v %q %v", cached, staged, err)
	}
}

func testReinstallDepotJob(required bool) jobs.Job {
	return jobs.Job{Payload: map[string]any{
		"steam_app_id": "730", "game_key": "cs2",
		"game_depot_cache": map[string]any{"steam_app_id": "730", "platforms": []string{"linux"}, "require_reflink": required},
	}}
}
