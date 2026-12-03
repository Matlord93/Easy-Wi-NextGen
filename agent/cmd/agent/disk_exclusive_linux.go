//go:build linux

package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"math"
	"os"
	"path/filepath"
	"strconv"
	"syscall"
	"time"
	"unsafe"

	"easywi/agent/internal/jobs"
	"golang.org/x/sys/unix"
)

const (
	exclusiveDiskTimeout = 12 * time.Second

	// Linux FS_IOC_FIEMAP is _IOWR('f', 11, struct fiemap), with a 32-byte
	// header and a flexible array of 56-byte extents.
	diskFiemapRequest = 3<<30 | 32<<16 | 'f'<<8 | 11
	diskExtentLast    = 0x0001
	diskExtentUnknown = 0x0002
	diskExtentDelayed = 0x0004
	diskExtentInline  = 0x0200
	diskExtentShared  = 0x2000
)

type diskFiemapExtent struct {
	logical uint64
	_       uint64
	length  uint64
	_       [2]uint64
	flags   uint32
	_       [3]uint32
}

type diskFiemap struct {
	start  uint64
	length uint64
	flags  uint32
	mapped uint32
	count  uint32
	_      uint32
	extent [128]diskFiemapExtent
}

type exclusiveDiskUsage struct {
	bytes  uint64
	shared bool
}

type exclusiveDiskScan struct {
	usage     exclusiveDiskUsage
	hardLinks map[[2]uint64]struct{}
	buffer    diskFiemap
}

var errExclusiveDiskFilesystem = errors.New("filesystem does not report exclusive disk use")

func recordInstanceExclusiveDiskUsage(job jobs.Job, path string, observed os.FileInfo, output map[string]string) {
	requested := payloadValue(job.Payload, "disk_usage_mode")
	switch requested {
	case "dedicated":
		output["disk_usage_mode"] = "dedicated"
		return
	case "reflink":
		// If the optional measurement fails, the Panel still knows that the
		// logical size must not be presented as this instance's disk use.
		output["disk_usage_mode"] = "reflink"
	case "auto":
	default:
		return
	}

	usage, err := measureInstanceExclusiveDiskUsage(job, path, observed)
	if errors.Is(err, errExclusiveDiskFilesystem) && requested == "auto" {
		output["disk_usage_mode"] = "dedicated"
		return
	}
	if err != nil {
		return
	}
	if requested == "auto" && !usage.shared {
		output["disk_usage_mode"] = "dedicated"
		return
	}
	output["disk_usage_mode"] = "reflink"
	output["exclusive_bytes"] = strconv.FormatUint(usage.bytes, 10)
}

func measureInstanceExclusiveDiskUsage(job jobs.Job, path string, observed os.FileInfo) (exclusiveDiskUsage, error) {
	pool, instanceDir, _, err := gameDepotInstancePaths(job)
	if err != nil || instanceDir != path {
		return exclusiveDiskUsage{}, errors.New("instance storage path is unavailable")
	}
	// The operator's pool can itself be a mount or alias. Below it use the
	// existing descriptor-based path checks used by the build updater.
	poolDir, err := os.Open(pool)
	if err != nil {
		return exclusiveDiskUsage{}, err
	}
	defer func() { _ = poolDir.Close() }()
	name, err := filepath.Rel(pool, instanceDir)
	if err != nil {
		return exclusiveDiskUsage{}, err
	}
	dir, err := openGameDepotOverlayChild(int(poolDir.Fd()), name, unix.O_RDONLY|unix.O_DIRECTORY)
	if err != nil {
		return exclusiveDiskUsage{}, err
	}
	defer func() { _ = dir.Close() }()
	current, err := dir.Stat()
	if err != nil || !os.SameFile(observed, current) {
		return exclusiveDiskUsage{}, errors.New("instance storage path changed during the scan")
	}

	var fs unix.Statfs_t
	if err := unix.Fstatfs(int(dir.Fd()), &fs); err != nil {
		return exclusiveDiskUsage{}, err
	}
	switch uint32(fs.Type) {
	case unix.BTRFS_SUPER_MAGIC, unix.XFS_SUPER_MAGIC:
	default:
		return exclusiveDiskUsage{}, errExclusiveDiskFilesystem
	}

	ctx, cancel := context.WithTimeout(context.Background(), exclusiveDiskTimeout)
	defer cancel()
	scan := exclusiveDiskScan{hardLinks: make(map[[2]uint64]struct{})}
	if err := scan.directory(ctx, dir, 0); err != nil {
		return exclusiveDiskUsage{}, err
	}
	currentDir, err := openGameDepotOverlayChild(int(poolDir.Fd()), name, unix.O_PATH|unix.O_DIRECTORY)
	if err != nil {
		return exclusiveDiskUsage{}, err
	}
	defer func() { _ = currentDir.Close() }()
	current, err = currentDir.Stat()
	if err != nil || !os.SameFile(observed, current) {
		return exclusiveDiskUsage{}, errors.New("instance storage path changed during the scan")
	}
	return scan.usage, ctx.Err()
}

func (scan *exclusiveDiskScan) directory(ctx context.Context, dir *os.File, depth int) error {
	if depth > 64 {
		return errors.New("gameserver disk scan directory nesting is too deep")
	}
	for {
		if err := ctx.Err(); err != nil {
			return err
		}
		entries, err := dir.ReadDir(128)
		for _, entry := range entries {
			if err := ctx.Err(); err != nil {
				return err
			}
			if err := scan.entry(ctx, int(dir.Fd()), entry, depth); err != nil && !errors.Is(err, os.ErrNotExist) {
				return err
			}
		}
		if err == io.EOF {
			return nil
		}
		if err != nil {
			return err
		}
	}
}

func (scan *exclusiveDiskScan) entry(ctx context.Context, parent int, entry os.DirEntry, depth int) error {
	if entry.IsDir() {
		dir, err := openGameDepotOverlayChild(parent, entry.Name(), unix.O_RDONLY|unix.O_DIRECTORY)
		if err != nil {
			return err
		}
		defer func() { _ = dir.Close() }()
		return scan.directory(ctx, dir, depth+1)
	}
	if !entry.Type().IsRegular() {
		return nil
	}
	// An entry can change between readdir and open. Only reopen a pinned
	// regular file, so a link, FIFO or device is never opened for I/O.
	handle, err := openGameDepotOverlayChild(parent, entry.Name(), unix.O_PATH|unix.O_NOFOLLOW)
	if err != nil {
		return err
	}
	defer func() { _ = handle.Close() }()
	info, err := handle.Stat()
	if err != nil || !info.Mode().IsRegular() {
		return err
	}
	if stat, ok := info.Sys().(*syscall.Stat_t); ok && stat.Nlink > 1 {
		key := [2]uint64{uint64(stat.Dev), stat.Ino}
		if _, seen := scan.hardLinks[key]; seen {
			return nil
		}
		scan.hardLinks[key] = struct{}{}
	}
	file, err := os.Open(fmt.Sprintf("/proc/self/fd/%d", handle.Fd()))
	if err != nil {
		return err
	}
	defer func() { _ = file.Close() }()
	return scan.file(ctx, file)
}

func (scan *exclusiveDiskScan) file(ctx context.Context, file *os.File) error {
	query := &scan.buffer
	for offset := uint64(0); ; {
		if err := ctx.Err(); err != nil {
			return err
		}
		query.start, query.length, query.flags, query.mapped = offset, math.MaxUint64-offset, 0, 0
		query.count = uint32(len(query.extent))
		_, _, errno := unix.Syscall(unix.SYS_IOCTL, file.Fd(), diskFiemapRequest, uintptr(unsafe.Pointer(query)))
		if errno != 0 {
			return fmt.Errorf("measure gameserver file extents: %w", errno)
		}
		if query.mapped == 0 {
			return nil
		}
		if query.mapped > query.count {
			return errors.New("invalid gameserver disk extent count")
		}
		for _, extent := range query.extent[:query.mapped] {
			if err := scan.usage.add(extent); err != nil {
				return err
			}
		}
		last := query.extent[query.mapped-1]
		if last.flags&diskExtentLast != 0 {
			return nil
		}
		if last.length > math.MaxUint64-last.logical || last.logical+last.length <= offset {
			return errors.New("invalid gameserver disk extent range")
		}
		offset = last.logical + last.length
	}
}

func (usage *exclusiveDiskUsage) add(extent diskFiemapExtent) error {
	// Inline data belongs to filesystem metadata, and delayed allocation
	// has no assigned disk blocks yet. Holes are absent from FIEMAP.
	if extent.flags&(diskExtentInline|diskExtentDelayed) != 0 {
		return nil
	}
	if extent.flags&diskExtentUnknown != 0 {
		return errors.New("unknown gameserver disk extent")
	}
	if extent.flags&diskExtentShared != 0 {
		usage.shared = true
		return nil
	}
	if extent.length > math.MaxInt64-usage.bytes {
		return errors.New("exclusive gameserver disk usage is too large")
	}
	usage.bytes += extent.length
	return nil
}
