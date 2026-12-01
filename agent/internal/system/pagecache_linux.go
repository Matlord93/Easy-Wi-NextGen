//go:build linux

package system

import (
	"os"
	"path/filepath"
	"time"

	"golang.org/x/sys/unix"
)

func releaseFileFromPageCache(file *os.File) {
	if file == nil {
		return
	}
	_ = unix.Fadvise(int(file.Fd()), 0, 0, unix.FADV_DONTNEED)
}

const (
	installCacheWalkTimeout = 2 * time.Second
	installCacheWalkEntries = 8192
	installCacheWalkDepth   = 32
	installCacheMinFileSize = 1 << 20
)

// ReleaseInstalledFilesFromPageCache advises Linux that recently installed files
// under this gameserver directory can leave the page cache. Dirty pages are left
// to the kernel's normal writeback. This is best effort, including on kernels
// without openat2, so the installation does not depend on cache reclamation.
func ReleaseInstalledFilesFromPageCache(baseDir, installDir string, started time.Time) {
	releaseInstalledFilesFromPageCache(baseDir, installDir, started.Truncate(time.Second), time.Now().Add(installCacheWalkTimeout), releaseFileFromPageCache)
}

func releaseInstalledFilesFromPageCache(baseDir, installDir string, started, deadline time.Time, advise func(*os.File)) {
	relative, err := filepath.Rel(baseDir, installDir)
	if err != nil || !filepath.IsAbs(baseDir) || !filepath.IsLocal(relative) || relative == "." {
		return
	}
	base, err := unix.Open(baseDir, unix.O_PATH|unix.O_DIRECTORY|unix.O_CLOEXEC, 0)
	if err != nil {
		return
	}
	defer func() { _ = unix.Close(base) }()

	root, err := openInstallCachePath(base, relative, unix.O_DIRECTORY)
	if err != nil {
		return
	}
	defer func() { _ = root.Close() }()
	remaining := installCacheWalkEntries
	walkInstallCache(root, started, deadline, &remaining, 0, advise)
}

func openInstallCachePath(parent int, name string, flags int) (*os.File, error) {
	fd, err := unix.Openat2(parent, name, &unix.OpenHow{
		Flags:   uint64(unix.O_RDONLY | unix.O_CLOEXEC | unix.O_NONBLOCK | flags),
		Resolve: unix.RESOLVE_BENEATH | unix.RESOLVE_NO_SYMLINKS | unix.RESOLVE_NO_XDEV,
	})
	if err != nil {
		return nil, err
	}
	return os.NewFile(uintptr(fd), name), nil
}

func walkInstallCache(dir *os.File, started, deadline time.Time, remaining *int, depth int, advise func(*os.File)) {
	for *remaining > 0 && time.Now().Before(deadline) {
		entries, err := dir.ReadDir(64)
		for _, entry := range entries {
			if *remaining == 0 || !time.Now().Before(deadline) {
				return
			}
			*remaining--
			switch {
			case entry.IsDir() && depth < installCacheWalkDepth:
				child, err := openInstallCachePath(int(dir.Fd()), entry.Name(), unix.O_DIRECTORY)
				if err == nil {
					walkInstallCache(child, started, deadline, remaining, depth+1, advise)
					_ = child.Close()
				}
			case entry.Type().IsRegular():
				adviseInstalledFile(dir, entry.Name(), started, advise)
			}
		}
		if err != nil {
			return
		}
	}
}

func adviseInstalledFile(dir *os.File, name string, started time.Time, advise func(*os.File)) {
	file, err := openInstallCachePath(int(dir.Fd()), name, 0)
	if err != nil {
		return
	}
	defer func() { _ = file.Close() }()

	var stat unix.Stat_t
	if err := unix.Fstat(int(file.Fd()), &stat); err != nil || stat.Mode&unix.S_IFMT != unix.S_IFREG ||
		stat.Nlink != 1 || stat.Size < installCacheMinFileSize || time.Unix(int64(stat.Ctim.Sec), int64(stat.Ctim.Nsec)).Before(started) {
		return
	}
	advise(file)
}
