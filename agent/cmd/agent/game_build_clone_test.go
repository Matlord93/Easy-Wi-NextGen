package main

import (
	"context"
	"errors"
	"io"
	"os"
	"path/filepath"
	"runtime"
	"testing"
)

func TestCloneGameBuildCopiesPrivateWritableFiles(t *testing.T) {
	base := t.TempDir()
	source, destination := filepath.Join(base, "source"), filepath.Join(base, "destination")
	executable := filepath.Join("game", "start.sh")
	writeGameBuildCloneFixtureFile(t, filepath.Join(source, executable), "launcher", 0o555)
	writeGameBuildCloneFixtureFile(t, filepath.Join(source, "manifest"), "data", 0o444)

	mode, err := cloneGameBuildWith(t.Context(), source, destination, func(_, _ *os.File) (bool, error) {
		return false, nil
	})
	if err != nil || mode != "copy" {
		t.Fatalf("clone returned mode %q, err %v", mode, err)
	}
	clonePath := filepath.Join(destination, executable)
	if runtime.GOOS != "windows" {
		info, err := os.Stat(clonePath)
		if err != nil || info.Mode().Perm() != 0o700 {
			t.Fatalf("clone failed to retain private executable mode: %v, %v", info, err)
		}
	}
	assertGameBuildCloneFile(t, clonePath, "launcher")
	assertGameBuildCloneFile(t, filepath.Join(destination, "manifest"), "data")
	if err := os.WriteFile(clonePath, []byte("tenant changes"), 0o700); err != nil {
		t.Fatal(err)
	}
	assertGameBuildCloneFile(t, filepath.Join(source, executable), "launcher")
}

func TestCloneGameBuildReportsReflinkOnlyWhenEveryFileIsCloned(t *testing.T) {
	base := t.TempDir()
	source := filepath.Join(base, "source")
	writeGameBuildCloneFixtureFile(t, filepath.Join(source, "a"), "shared", 0o600)
	writeGameBuildCloneFixtureFile(t, filepath.Join(source, "b"), "copied", 0o600)

	for _, want := range []string{"copy", "reflink"} {
		t.Run(want, func(t *testing.T) {
			destination := filepath.Join(base, want)
			mode, err := cloneGameBuildWith(t.Context(), source, destination, func(destination, source *os.File) (bool, error) {
				if want == "copy" && filepath.Base(source.Name()) == "b" {
					return false, nil
				}
				_, err := io.Copy(destination, source)
				return err == nil, err
			})
			if err != nil || mode != want {
				t.Fatalf("clone returned mode %q, err %v", mode, err)
			}
			assertGameBuildCloneFile(t, filepath.Join(destination, "a"), "shared")
			assertGameBuildCloneFile(t, filepath.Join(destination, "b"), "copied")
		})
	}
}

func TestCloneGameBuildCancellationCleansThePartialDestination(t *testing.T) {
	base := t.TempDir()
	source, destination := filepath.Join(base, "source"), filepath.Join(base, "destination")
	writeGameBuildCloneFixtureFile(t, filepath.Join(source, "a-success"), "materialized file", 0o600)
	writeGameBuildCloneFixtureFile(t, filepath.Join(source, "b-cancel"), "file remaining", 0o600)
	if err := os.Mkdir(destination, 0o700); err != nil {
		t.Fatal(err)
	}

	ctx, cancel := context.WithCancel(t.Context())
	defer cancel()
	mode, err := cloneGameBuildWith(ctx, source, destination, func(_, source *os.File) (bool, error) {
		if filepath.Base(source.Name()) == "b-cancel" {
			cancel()
		}
		return false, nil
	})
	if mode != "" || !errors.Is(err, context.Canceled) {
		t.Fatalf("clone returned mode %q, err %v", mode, err)
	}
	entries, err := os.ReadDir(destination)
	if err != nil || len(entries) != 0 {
		t.Fatalf("partial clone left %d entries (directory error %v)", len(entries), err)
	}
}

func TestCloneGameBuildDoesNotTouchOccupiedOrNestedDestinations(t *testing.T) {
	base := t.TempDir()
	source, destination := filepath.Join(base, "source"), filepath.Join(base, "destination")
	writeGameBuildCloneFixtureFile(t, filepath.Join(source, "launcher"), "game", 0o600)
	writeGameBuildCloneFixtureFile(t, filepath.Join(destination, "config"), "tenant settings", 0o600)

	for _, path := range []string{source, destination, filepath.Join(source, "nested"), base} {
		if mode, err := cloneGameBuild(t.Context(), source, path); mode != "" || err == nil {
			t.Fatalf("unsafe destination %q returned mode %q, err %v", path, mode, err)
		}
	}
	assertGameBuildCloneFile(t, filepath.Join(source, "launcher"), "game")
	assertGameBuildCloneFile(t, filepath.Join(destination, "config"), "tenant settings")
	if _, err := os.Stat(filepath.Join(source, "nested")); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("clone wrote inside its source: %v", err)
	}
}

func writeGameBuildCloneFixtureFile(t *testing.T, path, value string, mode os.FileMode) {
	t.Helper()
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte(value), mode); err != nil {
		t.Fatal(err)
	}
}

func assertGameBuildCloneFile(t *testing.T, path, want string) {
	t.Helper()
	got, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	if string(got) != want {
		t.Fatalf("%s contains %q, want %q", path, got, want)
	}
}
