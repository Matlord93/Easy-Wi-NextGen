//go:build linux

package system

import (
	"errors"
	"os"
	"path/filepath"
	"reflect"
	"sort"
	"testing"
	"time"

	"golang.org/x/sys/unix"
)

func TestReleaseInstalledFilesFromPageCacheScopesAdviceToPrivateGameFiles(t *testing.T) {
	base := t.TempDir()
	install := filepath.Join(base, "instance")
	nested := filepath.Join(install, "game")
	if err := os.MkdirAll(nested, 0755); err != nil {
		t.Fatal(err)
	}
	writeCacheTestFile(t, filepath.Join(install, "server.jar"), installCacheMinFileSize)
	writeCacheTestFile(t, filepath.Join(nested, "assets.pak"), installCacheMinFileSize)
	writeCacheTestFile(t, filepath.Join(install, "settings.json"), 8)
	writeCacheTestFile(t, filepath.Join(base, "other-instance.bin"), installCacheMinFileSize)
	if err := os.Symlink(filepath.Join(base, "other-instance.bin"), filepath.Join(install, "other.bin")); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(base, filepath.Join(install, "other-server")); err != nil {
		t.Fatal(err)
	}
	if err := os.Link(filepath.Join(base, "other-instance.bin"), filepath.Join(install, "shared.bin")); err != nil {
		t.Fatal(err)
	}
	var files []string
	now := time.Now()
	releaseInstalledFilesFromPageCache(base, install, now.Add(-time.Minute), now.Add(time.Second), func(file *os.File) {
		files = append(files, file.Name())
	})
	sort.Strings(files)
	if want := []string{"assets.pak", "server.jar"}; !reflect.DeepEqual(files, want) {
		t.Fatalf("advised files = %v, want %v", files, want)
	}
}

func TestReleaseInstalledFilesFromPageCacheSkipsOldFilesAndUnsafeRoots(t *testing.T) {
	base := t.TempDir()
	install := t.TempDir()
	writeCacheTestFile(t, filepath.Join(install, "outside.bin"), installCacheMinFileSize)
	if err := os.Symlink(install, filepath.Join(base, "symlink")); err != nil {
		t.Fatal(err)
	}
	if err := os.Mkdir(filepath.Join(base, "instance"), 0755); err != nil {
		t.Fatal(err)
	}
	writeCacheTestFile(t, filepath.Join(base, "instance", "inside.bin"), installCacheMinFileSize)

	now := time.Now()
	for _, tc := range []struct {
		name      string
		directory string
		started   time.Time
		deadline  time.Time
	}{
		{"external directory", install, now.Add(-time.Minute), now.Add(time.Second)},
		{"base itself", base, now.Add(-time.Minute), now.Add(time.Second)},
		{"symlink root", filepath.Join(base, "symlink"), now.Add(-time.Minute), now.Add(time.Second)},
		{"old file", filepath.Join(base, "instance"), now.Add(time.Minute), now.Add(time.Second)},
		{"expired budget", filepath.Join(base, "instance"), now.Add(-time.Minute), now.Add(-time.Second)},
	} {
		t.Run(tc.name, func(t *testing.T) {
			releaseInstalledFilesFromPageCache(base, tc.directory, tc.started, tc.deadline, func(file *os.File) {
				t.Errorf("unexpected cache advice for %s", file.Name())
			})
		})
	}
}

func TestOpenInstallCachePathDoesNotCrossMounts(t *testing.T) {
	root, err := unix.Open("/", unix.O_DIRECTORY|unix.O_PATH|unix.O_CLOEXEC, 0)
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = unix.Close(root) }()

	child, err := openInstallCachePath(root, "proc", unix.O_DIRECTORY)
	if child != nil {
		_ = child.Close()
	}
	if !errors.Is(err, unix.EXDEV) {
		t.Fatalf("opening a separate mount returned %v, want %v", err, unix.EXDEV)
	}
}

func writeCacheTestFile(t *testing.T, path string, size int64) {
	t.Helper()
	file, err := os.Create(path)
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = file.Close() }()
	if err := file.Truncate(size); err != nil {
		t.Fatal(err)
	}
}
