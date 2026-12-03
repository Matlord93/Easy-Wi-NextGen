package main

import (
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"runtime"
	"slices"
	"strconv"
	"strings"
	"unsafe"

	"golang.org/x/sys/unix"
)

type gameStorageBtrfsInfo struct {
	Membership    string
	Devices       []string
	DeviceNumbers []string
	Profiles      map[string][]string
}

// gameStorageBtrfsFSInfo matches the first fields and the fixed size of
// struct btrfs_ioctl_fs_info_args from linux/btrfs.h.
type gameStorageBtrfsFSInfo struct {
	_          uint64
	numDevices uint64
	fsid       [16]byte
	_          [992]byte
}

func inspectGameStorageBtrfs(root *os.Root) gameStorageBtrfsInfo {
	dir, err := root.Open(".")
	if err != nil {
		return gameStorageBtrfsInfo{Membership: "unknown"}
	}
	defer func() { _ = dir.Close() }()

	var info gameStorageBtrfsFSInfo
	_, _, errno := unix.Syscall(unix.SYS_IOCTL, dir.Fd(), gameStorageBtrfsFSInfoRequest(), uintptr(unsafe.Pointer(&info)))
	if errno != 0 {
		return gameStorageBtrfsInfo{Membership: "unknown"}
	}
	return inspectGameStorageBtrfsSysfs("/sys", info.fsid, info.numDevices)
}

func gameStorageBtrfsFSInfoRequest() uintptr {
	// BTRFS_IOC_FS_INFO is _IOR(BTRFS_IOCTL_MAGIC, 31, 1024-byte struct).
	// Linux MIPS and PowerPC use a different direction shift from asm-generic.
	const number = 1024<<16 | 0x94<<8 | 31
	switch runtime.GOARCH {
	case "mips", "mipsle", "mips64", "mips64le", "ppc64", "ppc64le":
		return 2<<29 | number
	default:
		return 2<<30 | number
	}
}

func inspectGameStorageBtrfsSysfs(sysRoot string, fsid [16]byte, expected uint64) gameStorageBtrfsInfo {
	info := gameStorageBtrfsInfo{Membership: "unknown"}
	if expected == 0 || fsid == ([16]byte{}) {
		return info
	}

	id := fmt.Sprintf("%x-%x-%x-%x-%x", fsid[:4], fsid[4:6], fsid[6:8], fsid[8:10], fsid[10:])
	path := filepath.Join(sysRoot, "fs", "btrfs", id)
	fsys, err := os.OpenRoot(path)
	if err != nil {
		return info
	}
	defer func() { _ = fsys.Close() }()

	info.Profiles = readGameStorageBtrfsProfiles(fsys)
	devices, complete := readGameStorageBtrfsMembers(sysRoot, path, fsys)
	if len(devices) == 0 {
		return info
	}
	info.Membership = "partial"
	if complete && uint64(len(devices)) == expected {
		info.Membership = "complete"
	}
	slices.SortFunc(devices, func(a, b gameStorageBtrfsMember) int { return strings.Compare(a.path, b.path) })
	for _, device := range devices {
		info.Devices = append(info.Devices, device.path)
		info.DeviceNumbers = append(info.DeviceNumbers, device.number)
	}
	return info
}

type gameStorageBtrfsMember struct {
	path   string
	number string
}

func readGameStorageBtrfsMembers(sysRoot, path string, fsys *os.Root) ([]gameStorageBtrfsMember, bool) {
	dir, err := fsys.Open("devices")
	if err != nil {
		return nil, false
	}
	defer func() { _ = dir.Close() }()

	names, err := dir.Readdirnames(gameStorageMaxBlockDevices + 1)
	if err != nil && !errors.Is(err, io.EOF) {
		return nil, false
	}
	complete := len(names) <= gameStorageMaxBlockDevices
	limit := min(len(names), gameStorageMaxBlockDevices)
	devices := make([]gameStorageBtrfsMember, 0, limit)
	seen := make(map[string]bool)
	for _, name := range names[:limit] {
		member, ok := readGameStorageBtrfsMember(sysRoot, path, fsys, name)
		if !ok || seen[member.number] {
			complete = false
			continue
		}
		seen[member.number] = true
		devices = append(devices, member)
	}
	return devices, complete
}

func readGameStorageBtrfsMember(sysRoot, path string, fsys *os.Root, name string) (gameStorageBtrfsMember, bool) {
	link, err := fsys.Readlink(filepath.Join("devices", name))
	if err != nil {
		return gameStorageBtrfsMember{}, false
	}
	if !filepath.IsAbs(link) {
		link = filepath.Join(path, "devices", link)
	}
	target, err := filepath.EvalSymlinks(link)
	if err != nil || !strings.HasPrefix(target, filepath.Join(sysRoot, "devices")+"/") {
		return gameStorageBtrfsMember{}, false
	}
	device := readGameStorageDevice(target)
	number := normalizeGameStorageBlockNumber(readGameStorageBlockAttribute(filepath.Join(target, "dev")))
	if device.Device == "" || number == "" {
		return gameStorageBtrfsMember{}, false
	}
	return gameStorageBtrfsMember{path: device.Device, number: number}, true
}

func readGameStorageBtrfsProfiles(fsys *os.Root) map[string][]string {
	profiles := make(map[string][]string)
	for _, allocation := range []string{"data", "metadata", "mixed", "system"} {
		for _, profile := range []string{"single", "dup", "raid0", "raid1", "raid1c3", "raid1c4", "raid10", "raid5", "raid6"} {
			if gameStorageBtrfsProfileHasBytes(fsys, filepath.Join("allocation", allocation, profile, "total_bytes")) {
				profiles[allocation] = append(profiles[allocation], profile)
			}
		}
	}
	return profiles
}

func gameStorageBtrfsProfileHasBytes(fsys *os.Root, path string) bool {
	file, err := fsys.Open(path)
	if err != nil {
		return false
	}
	defer func() { _ = file.Close() }()
	data, err := io.ReadAll(io.LimitReader(file, 32))
	if err != nil || len(data) >= 32 {
		return false
	}
	bytes, err := strconv.ParseUint(strings.TrimSpace(string(data)), 10, 64)
	return err == nil && bytes > 0
}
