//go:build linux

package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"easywi/agent/internal/jobs"
)

func TestGameDepotFactorioStopsWithSaveSignal(t *testing.T) {
	job := jobs.Job{Payload: map[string]any{
		"game_key":         "factorio",
		"game_depot_cache": map[string]any{"source": "factorio", "platforms": []any{"linux"}, "require_reflink": true},
	}}
	unit := withDepotGameStopSignal("[Service]\nRestart=on-failure\n", job)
	if !strings.Contains(unit, "KillMode=mixed\nKillSignal=SIGINT\nTimeoutStopSec=130s") {
		t.Fatal("Factorio must receive its save-on-exit signal")
	}
}

func TestGameDepotPublisherRecipeRequiresTheExactGameAndLinuxPlatform(t *testing.T) {
	for _, game := range []string{"factorio", "terraria", "fivem"} {
		t.Run(game, func(t *testing.T) {
			raw := map[string]any{"source": game, "platforms": []any{"linux"}, "require_reflink": true}
			payload := map[string]any{"game_key": game, "game_depot_cache": raw}
			if recipe, ok := readGameDepotRecipe(payload); !ok || recipe.identity() != game || recipe.AppID != "" {
				t.Fatalf("rejected exact publisher recipe: %+v", recipe)
			}
			for key, badValue := range map[string]any{
				"source":          "https://example.com/archive",
				"platforms":       []any{"windows"},
				"require_reflink": false,
			} {
				original := raw[key]
				raw[key] = badValue
				if _, ok := readGameDepotRecipe(payload); ok {
					t.Errorf("accepted unexpected %s: %v", key, badValue)
				}
				raw[key] = original
			}
			raw["steam_app_id"] = "730"
			if _, ok := readGameDepotRecipe(payload); ok {
				t.Fatal("accepted a publisher recipe mixed with Steam")
			}
			delete(raw, "steam_app_id")
			payload["game_key"] = "cs2"
			if _, ok := readGameDepotRecipe(payload); ok {
				t.Fatal("accepted a publisher recipe for another game")
			}
		})
	}
}

func TestGameDepotPublisherCacheRequiresVersionMarkerAndRuntime(t *testing.T) {
	recipe := gameDepotRecipe{Source: "fivem", Platforms: []string{"linux"}, RequireReflink: true}
	profile, _ := recipe.sharedUpdateProfile()
	tree := t.TempDir()
	const build = "123456"
	if err := os.MkdirAll(filepath.Join(tree, profile.GameDirectory), 0o700); err != nil {
		t.Fatal(err)
	}
	for _, executable := range profile.Executables {
		writeCS2BuildFixture(t, tree, executable, "#!/bin/sh\n")
		if err := os.Chmod(filepath.Join(tree, executable), 0o700); err != nil {
			t.Fatal(err)
		}
	}
	for _, name := range profile.RequiredFiles {
		writeCS2BuildFixture(t, tree, name, "synthetic release content")
	}
	if err := verifyGameDepot(tree, recipe, build); err == nil {
		t.Fatal("incomplete download was accepted without a verified build marker")
	}
	writeCS2BuildFixture(t, tree, officialArchiveBuildMarker, build)
	if err := verifyGameDepot(tree, recipe, build); err != nil {
		t.Fatal(err)
	}
	if err := verifyGameDepot(tree, recipe, "234567"); err == nil {
		t.Fatal("accepted an archive for a different build")
	}
}
