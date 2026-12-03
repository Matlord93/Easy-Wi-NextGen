package main

import (
	"errors"
	"os"
	"path/filepath"
	"testing"
)

func TestCloneGameBuildUsesNativeReflinkOrIndependentCopy(t *testing.T) {
	base := t.TempDir()
	supported := probeSharedGameDepot(base)
	entries, err := os.ReadDir(base)
	if err != nil || len(entries) != 0 {
		t.Fatalf("reflink probe left %d entries (directory error %v)", len(entries), err)
	}
	source, destination := filepath.Join(base, "source"), filepath.Join(base, "destination")
	original := filepath.Join(source, "payload")
	writeGameBuildCloneFixtureFile(t, original, "pristine", 0o400)

	mode, err := cloneGameBuild(t.Context(), source, destination)
	if err != nil || (mode != "copy" && mode != "reflink") {
		t.Fatalf("native clone returned mode %q, err %v", mode, err)
	}
	if supported && mode != "reflink" {
		t.Fatalf("shared storage probe passed but clone used %s", mode)
	}
	t.Logf("filesystem clone strategy: %s", mode)
	clone := filepath.Join(destination, "payload")
	assertGameBuildCloneFile(t, clone, "pristine")
	statOriginal, err := os.Stat(original)
	if err != nil {
		t.Fatal(err)
	}
	statClone, err := os.Stat(clone)
	if err != nil {
		t.Fatal(err)
	}
	if os.SameFile(statOriginal, statClone) {
		t.Fatal("snapshot shares the source inode")
	}
	if err := os.WriteFile(clone, []byte("changed"), 0o600); err != nil {
		t.Fatal(err)
	}
	assertGameBuildCloneFile(t, original, "pristine")
}

func TestGameDepotProbeLeavesIneligiblePoolAlone(t *testing.T) {
	base := t.TempDir()
	missing := filepath.Join(base, "missing")
	if probeSharedGameDepot(missing) {
		t.Fatal("reflink reported on a nonexistent pool")
	}
	if _, err := os.Stat(missing); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("probe created a missing pool: %v", err)
	}
	if err := os.Chmod(base, 0o777); err != nil {
		t.Fatal(err)
	}
	if probeSharedGameDepot(base) {
		t.Fatal("reflink reported on a world-writable storage pool")
	}
	entries, err := os.ReadDir(base)
	if err != nil || len(entries) != 0 {
		t.Fatalf("probe touched the untrusted pool: %v, %v", entries, err)
	}
}

func TestGameDepotMountPreflightDoesNotRejectSameMountOrUnknownPath(t *testing.T) {
	pool := t.TempDir()
	instance := filepath.Join(pool, "instance")
	if err := os.Mkdir(instance, 0o700); err != nil {
		t.Fatal(err)
	}
	if gameDepotCrossesMount(pool, instance) {
		t.Fatal("an instance in the same directory tree was treated as a different mount")
	}
	if gameDepotCrossesMount(pool, filepath.Join(pool, "missing")) {
		t.Fatal("an unknown mount must defer to the publication checks")
	}
}

func TestCloneGameBuildRejectsLinksAndRemovesNewPartialTree(t *testing.T) {
	base := t.TempDir()
	source, destination := filepath.Join(base, "source"), filepath.Join(base, "destination")
	writeGameBuildCloneFixtureFile(t, filepath.Join(source, "0-valid", "safe"), "cloned before the link", 0o600)
	outside := filepath.Join(base, "protected")
	writeGameBuildCloneFixtureFile(t, outside, "private", 0o600)
	if err := os.Symlink(outside, filepath.Join(source, "z-link")); err != nil {
		t.Fatal(err)
	}

	if mode, err := cloneGameBuild(t.Context(), source, destination); mode != "" || err == nil {
		t.Fatalf("clone with symlink returned mode %q, err %v", mode, err)
	}
	if _, err := os.Stat(destination); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("partial clone remains: %v", err)
	}
	assertGameBuildCloneFile(t, outside, "private")
}
