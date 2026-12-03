//go:build linux

package main

import (
	"debug/elf"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestGameDepotRegistrationSealsBuildAndDefersActivation(t *testing.T) {
	pool := t.TempDir()
	cache, err := openGameDepotPool(pool)
	if err != nil {
		t.Fatal(err)
	}
	recipe := gameDepotRecipe{Source: "dayz", Platforms: []string{"linux"}, RequireReflink: true}
	const first, second = "123", "124"
	firstTree := fixtureRegisteredDayZ(t, recipe, first)
	if err := registerGameDepot(t.Context(), cache, recipe, first, firstTree); err != nil {
		t.Fatal(err)
	}
	recipeDir := gameDepotRecipeDirectory(cache, recipe)
	if _, err := os.Stat(filepath.Join(recipeDir, "public.json")); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("registration must leave activation to the regular jobs: %v", err)
	}
	if got := registeredGameDepotsForPool(pool); len(got) != 1 || got[0] != "dayz" {
		t.Fatalf("expected DayZ to be advertised only on its registered pool, got %v", got)
	}
	if got := registeredGameDepotsForPool(t.TempDir()); len(got) != 0 {
		t.Fatalf("another storage pool must not inherit the registration: %v", got)
	}
	if _, err := resolveRegisteredGameDepot(recipeDir, recipe); err != nil {
		t.Fatal(err)
	}
	secondTree := fixtureRegisteredDayZ(t, recipe, second)
	if err := registerGameDepot(t.Context(), cache, recipe, "125", secondTree); err == nil || !strings.Contains(err.Error(), "Steam build") {
		t.Fatalf("expected the appmanifest to constrain the build identifier, got %v", err)
	}
	if err := registerGameDepot(t.Context(), cache, recipe, second, secondTree); err != nil {
		t.Fatal(err)
	}
	if err := registerGameDepot(t.Context(), cache, recipe, first, firstTree); err == nil || !strings.Contains(err.Error(), "older") {
		t.Fatalf("registration must not downgrade existing instances: %v", err)
	}
	old, err := os.ReadFile(filepath.Join(recipeDir, "public.json"))
	if err != nil {
		t.Fatal(err)
	}
	var published gameDepotIndex
	if err := json.Unmarshal(old, &published); err != nil {
		t.Fatal(err)
	}
	if published.BuildID != first {
		t.Fatalf("registration prematurely changed the prepared build: %s", published.BuildID)
	}
	build, err := resolveRegisteredGameDepot(recipeDir, recipe)
	if err != nil || build.id != second {
		t.Fatalf("the next refresh must select the newly registered build: %+v (%v)", build, err)
	}
	if err := verifyGameDepot(filepath.Join(recipeDir, first), recipe, first); err != nil {
		t.Fatalf("keep the old build available for a safe exchange: %v", err)
	}
}

func TestGameDepotRegistrationRejectsCredentialsAndUnsealedSources(t *testing.T) {
	recipe := gameDepotRecipe{Source: "dayz", Platforms: []string{"linux"}, RequireReflink: true}
	profile, _ := recipe.sharedUpdateProfile()
	for _, path := range []string{"config/loginusers.vdf", "steamapps/ssfn1234", ".hytale-downloader-credentials.json", ".easywi-publisher-build"} {
		t.Run(path, func(t *testing.T) {
			source := fixtureRegisteredDayZ(t, recipe, "123")
			writeCS2BuildFixture(t, source, path, "must never enter the cache")
			if err := verifyFreshDepotInput(t.Context(), source, profile, recipe.Source); err == nil {
				t.Fatal("authentication or control file accepted")
			}
		})
	}
	source := fixtureRegisteredDayZ(t, recipe, "123")
	if err := os.Symlink(profile.Executables[0], filepath.Join(source, "link")); err != nil {
		t.Fatal(err)
	}
	if err := verifyFreshDepotInput(t.Context(), source, profile, recipe.Source); err == nil {
		t.Fatal("publisher snapshot accepted a symbolic link")
	}
	if err := os.Remove(filepath.Join(source, "link")); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(filepath.Join(source, profile.Executables[0]), 0o777); err != nil {
		t.Fatal(err)
	}
	if err := verifyFreshDepotInput(t.Context(), source, profile, recipe.Source); err == nil {
		t.Fatal("source file writable by another account")
	}
}

func fixtureRegisteredDayZ(t *testing.T, recipe gameDepotRecipe, build string) string {
	t.Helper()
	source := t.TempDir()
	profile, ok := recipe.sharedUpdateProfile()
	if !ok {
		t.Fatal("missing DayZ profile")
	}
	if err := os.MkdirAll(filepath.Join(source, profile.GameDirectory), 0o700); err != nil {
		t.Fatal(err)
	}
	for _, name := range profile.RequiredFiles {
		writeCS2BuildFixture(t, source, name, "synthetic release content")
	}
	writeCS2BuildFixture(t, source, "serverDZ.cfg", stockDayZImportConfig)
	for _, name := range profile.Executables {
		writeBohemiaTestELF(t, filepath.Join(source, name), elf.EM_X86_64)
	}
	writeCS2BuildFixture(t, source, "steamapps/appmanifest_223350.acf", `"AppState" { "appid" "223350" "buildid" "`+build+`" }`)
	return source
}
