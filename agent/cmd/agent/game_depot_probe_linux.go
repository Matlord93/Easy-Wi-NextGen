package main

import (
	"crypto/rand"
	"errors"
	"os"
	"path/filepath"

	"golang.org/x/sys/unix"
)

// Directory renames cannot cross mount points, including bind mounts with the
// same device ID. If the mount IDs are unavailable, publication still checks
// the actual rename after acquiring the destination directory.
func gameDepotCrossesMount(pool, instanceDir string) bool {
	const flags = unix.O_PATH | unix.O_DIRECTORY | unix.O_CLOEXEC
	poolFD, err := unix.Open(pool, flags, 0)
	if err != nil {
		return false
	}
	defer func() { _ = unix.Close(poolFD) }()
	instanceFD, err := unix.Open(instanceDir, flags, 0)
	if err != nil {
		return false
	}
	defer func() { _ = unix.Close(instanceFD) }()

	poolMount, poolKnown := gameDepotMountID(poolFD)
	instanceMount, instanceKnown := gameDepotMountID(instanceFD)
	return poolKnown && instanceKnown && poolMount != instanceMount
}

func gameDepotMountID(fd int) (uint64, bool) {
	var stat unix.Statx_t
	if err := unix.Statx(fd, "", unix.AT_EMPTY_PATH, unix.STATX_MNT_ID, &stat); err != nil || stat.Mask&unix.STATX_MNT_ID == 0 {
		return 0, false
	}
	return stat.Mnt_id, true
}

// probeSharedGameDepot tests the operations used by installs and build exchanges
// without creating a cache or changing the pool's permissions.
func probeSharedGameDepot(pool string) bool {
	if !filepath.IsAbs(pool) {
		return false
	}
	root, err := os.OpenRoot(pool)
	if err != nil {
		return false
	}
	defer func() { _ = root.Close() }()
	return inspectGameDepotReflink(root, false).reason == "ok"
}

const probeNotTested = "not_tested"

type gameDepotProbeResult struct {
	reflink  string
	exchange string
	reason   string
}

func inspectGameDepotReflink(root *os.Root, testExchangeSeparately bool) (result gameDepotProbeResult) {
	result = gameDepotProbeResult{probeNotTested, probeNotTested, "probe_unavailable"}
	info, err := root.Stat(".")
	if err != nil {
		return result
	}
	if !isPrivateGameBuildDestination(info) {
		result.reason = "path_untrusted"
		return result
	}
	name := ".easywi-reflink-probe-" + rand.Text()
	result.reason = "probe_create_failed"
	if err := root.Mkdir(name, 0o700); err != nil {
		return result
	}
	defer func() {
		if err := root.RemoveAll(name); err != nil {
			result.reason = "probe_cleanup_failed"
		}
	}()
	probe, err := root.OpenRoot(name)
	if err != nil {
		return result
	}
	defer func() { _ = probe.Close() }()

	source, err := probe.OpenFile("source", os.O_CREATE|os.O_EXCL|os.O_RDWR, 0o600)
	if err != nil {
		return result
	}
	defer func() {
		if err := source.Close(); err != nil {
			result.reason = "probe_cleanup_failed"
		}
	}()
	const contents = "Easy-Wi reflink capability probe\n"
	if _, err := source.WriteString(contents); err != nil {
		result.reason = "probe_write_failed"
		return result
	}

	destination, err := probe.OpenFile("destination", os.O_CREATE|os.O_EXCL|os.O_RDWR, 0o600)
	if err != nil {
		return result
	}
	defer func() {
		if err := destination.Close(); err != nil {
			result.reason = "probe_cleanup_failed"
		}
	}()

	cloned, err := tryGameBuildReflink(destination, source)
	switch {
	case err != nil:
		result.reflink, result.reason = "error", "reflink_failed"
	case !cloned:
		result.reflink, result.reason = "unsupported", "reflink_unsupported"
	default:
		var readBack [len(contents)]byte
		if _, err := destination.ReadAt(readBack[:], 0); err != nil || string(readBack[:]) != contents {
			result.reflink, result.reason = "error", "reflink_verify_failed"
		} else {
			result.reflink, result.reason = "passed", "ok"
		}
	}
	if result.reflink == "passed" || testExchangeSeparately {
		result.exchange = probeGameDepotDirectoryExchange(probe)
	}
	if result.reason == "ok" && result.exchange != "passed" {
		result.reason = "atomic_exchange_" + result.exchange
	}
	return result
}

func probeGameDepotDirectoryExchange(probe *os.Root) string {
	for _, name := range []string{"current", "next"} {
		if err := probe.Mkdir(name, 0o700); err != nil {
			return "error"
		}
	}
	dir, err := probe.Open(".")
	if err != nil {
		return "error"
	}
	defer func() { _ = dir.Close() }()
	fd := int(dir.Fd())
	child, err := openGameDepotOverlayChild(fd, "current", unix.O_PATH|unix.O_DIRECTORY)
	if err == nil {
		if err = child.Close(); err == nil {
			err = unix.Renameat2(fd, "current", fd, "next", unix.RENAME_EXCHANGE)
		}
	}
	switch {
	case err == nil:
		return "passed"
	case errors.Is(err, unix.ENOSYS), errors.Is(err, unix.EINVAL), errors.Is(err, unix.EOPNOTSUPP), errors.Is(err, unix.EXDEV):
		return "unsupported"
	default:
		return "error"
	}
}
