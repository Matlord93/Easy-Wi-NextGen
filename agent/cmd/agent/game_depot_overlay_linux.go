//go:build linux

package main

import (
	"bytes"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"syscall"

	"golang.org/x/sys/unix"
)

var errGameDepotRuntimeModified = errors.New("local game runtime modifications require a manual update")

// mergeGameDepotOverlay builds the instance overlay in a private, disposable
// staging tree already populated with a new immutable Steam build. The caller
// validates both build roots and stops the server before reading its data.
func mergeGameDepotOverlay(instancePath, previousBasePath, stagedPath string, uid, gid int, profile gameDepotUpdateProfile) error {
	if len(profile.MutablePaths) == 0 && !isGameDepotOverlayPath(profile.GameDirectory) {
		return fmt.Errorf("invalid game directory for staged update")
	}
	for _, path := range profile.MutablePaths {
		if !isGameDepotOverlayPath(path) {
			return fmt.Errorf("invalid private gameserver path %q", path)
		}
	}
	origins := []string{instancePath}
	if previousBasePath != "" {
		origins = append(origins, previousBasePath)
	}
	for _, origin := range origins {
		if err := verifyGameBuildCloneOverlap(origin, filepath.Dir(stagedPath), filepath.Base(stagedPath)); err != nil {
			return err
		}
	}
	realInstancePath, err := filepath.EvalSymlinks(instancePath)
	if err != nil {
		return err
	}
	if err := verifyGameSwitchRemovals("", []string{realInstancePath}); err != nil {
		return fmt.Errorf("verify gameserver instance has no mounted paths: %w", err)
	}
	live, err := openGameDepotOverlayDirectory(instancePath)
	if err != nil {
		return fmt.Errorf("open current gameserver instance: %w", err)
	}
	defer func() { _ = live.Close() }()
	staged, err := os.OpenRoot(stagedPath)
	if err != nil {
		return fmt.Errorf("open staged gameserver build: %w", err)
	}
	defer func() { _ = staged.Close() }()
	previous := staged
	if previousBasePath != "" {
		previous, err = os.OpenRoot(previousBasePath)
		if err != nil {
			return fmt.Errorf("open previous gameserver build: %w", err)
		}
		defer func() { _ = previous.Close() }()
	}
	stagedDir, err := openGameDepotOverlayDirectory(stagedPath)
	if err != nil {
		return fmt.Errorf("open gameserver staging directory: %w", err)
	}
	defer func() { _ = stagedDir.Close() }()
	stagedInfo, err := stagedDir.Stat()
	if err != nil {
		return err
	}
	if !isPrivateGameBuildDestination(stagedInfo) {
		return fmt.Errorf("gameserver staging directory must be private and owned by the agent")
	}
	if err := verifyGameBuildRoot(staged, stagedInfo); err != nil {
		return err
	}
	merge := gameDepotOverlay{previous: previous, staged: staged, profile: profile, stageFD: int(stagedDir.Fd()), uid: uid, gid: gid}
	if err := merge.verifyUnmodifiedRuntime(live); err != nil {
		return err
	}
	if profile.MergeSevenDaysConfig {
		if err := merge.mergeSevenDaysToDieSharedConfig(live, true); err != nil {
			return fmt.Errorf("merge 7 Days to Die server configuration: %w", err)
		}
	}
	if err := merge.copyDirectory(live, ".", 0); err != nil {
		return err
	}
	if profile.CS2 {
		if err := reapplyCS2MetamodSearchPath(stagedPath); err != nil {
			return fmt.Errorf("restore MetaMod in staged CS2 build: %w", err)
		}
	}

	return nil
}

type gameDepotOverlay struct {
	previous *os.Root
	staged   *os.Root
	profile  gameDepotUpdateProfile
	stageFD  int
	uid      int
	gid      int
}

// Check protected Steam files before stopping the service. Merge rechecks
// them before staging customer data after the service has stopped.
func verifyUnmodifiedGameDepotRuntime(instancePath, previousBasePath string, uid, gid int, profile gameDepotUpdateProfile) error {
	if len(profile.UnmodifiedPaths) == 0 {
		return nil
	}
	live, err := openGameDepotOverlayDirectory(instancePath)
	if err != nil {
		return err
	}
	defer func() { _ = live.Close() }()
	previous, err := os.OpenRoot(previousBasePath)
	if err != nil {
		return err
	}
	defer func() { _ = previous.Close() }()
	merge := gameDepotOverlay{previous: previous, uid: uid, gid: gid, profile: profile}
	return merge.verifyUnmodifiedRuntime(live)
}

func isGameDepotOverlayPath(path string) bool {
	return filepath.IsLocal(path) && path != "." && filepath.Clean(path) == path
}

func (merge gameDepotOverlay) verifyUnmodifiedRuntime(live *os.File) error {
	for _, path := range merge.profile.UnmodifiedPaths {
		if !isGameDepotOverlayPath(path) {
			return fmt.Errorf("invalid protected gameserver runtime path %q", path)
		}
		baseline, err := merge.previous.Lstat(path)
		if os.IsNotExist(err) {
			// An instance file at a previously unused path is safe unless
			// the next depot installs a protected runtime file there.
			if merge.staged == nil {
				continue
			}
			if _, err = merge.staged.Lstat(path); os.IsNotExist(err) {
				continue
			}
		}
		if err != nil {
			return err
		}
		if err := merge.verifyRuntimeFile(int(live.Fd()), baseline, path); err != nil {
			return fmt.Errorf("gameserver runtime file %q: %w", path, err)
		}
	}
	if slices.Contains(merge.profile.GeneratedPaths, palworldGeneratedSteamClient) {
		if err := merge.verifyPalworldGeneratedSteamClient(int(live.Fd())); err != nil {
			return fmt.Errorf("gameserver runtime file %q: %w", palworldGeneratedSteamClient, err)
		}
	}
	return nil
}

// PalServer.sh only re-copies the library when its destination is absent.
// Drop the generated copy on update only when it matches the previous build.
func (merge gameDepotOverlay) verifyPalworldGeneratedSteamClient(liveFD int) error {
	handle, err := openGameDepotOverlayChild(liveFD, palworldGeneratedSteamClient, unix.O_PATH)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if errors.Is(err, unix.ELOOP) || errors.Is(err, unix.ENOTDIR) || errors.Is(err, unix.EXDEV) {
		return errGameDepotRuntimeModified
	}
	if err != nil {
		return err
	}
	defer func() { _ = handle.Close() }()
	info, err := handle.Stat()
	if err != nil {
		return err
	}
	owner, _ := fileOwnerIDs(info)
	if !info.Mode().IsRegular() || owner != merge.uid {
		return errGameDepotRuntimeModified
	}
	for _, path := range []string{palworldGeneratedSteamClient, palworldSteamClient, palworldSteamClientFallback} {
		baseline, err := merge.previous.Lstat(path)
		if errors.Is(err, os.ErrNotExist) {
			continue
		}
		if err != nil {
			return err
		}
		modified, err := merge.differsFromPreviousBuild(handle, info, baseline, path)
		if modified {
			return errGameDepotRuntimeModified
		}
		return err
	}
	return errGameDepotRuntimeModified
}

func (merge gameDepotOverlay) verifyRuntimeFile(liveFD int, baseline os.FileInfo, path string) error {
	handle, err := openGameDepotOverlayChild(liveFD, path, unix.O_PATH|unix.O_NOFOLLOW)
	if errors.Is(err, os.ErrNotExist) && baseline == nil {
		return nil
	}
	if errors.Is(err, os.ErrNotExist) || errors.Is(err, unix.ENOTDIR) || errors.Is(err, unix.ELOOP) || errors.Is(err, unix.EXDEV) {
		return errGameDepotRuntimeModified
	}
	if err != nil {
		return err
	}
	defer func() { _ = handle.Close() }()
	if baseline == nil {
		return errGameDepotRuntimeModified
	}
	info, err := handle.Stat()
	if err != nil {
		return err
	}
	uid, _ := fileOwnerIDs(info)
	if uid != merge.uid || info.Mode().Type() != baseline.Mode().Type() {
		return errGameDepotRuntimeModified
	}
	if baseline.Mode()&os.ModeSymlink != 0 {
		stockTarget, err := merge.previous.Readlink(path)
		if err != nil {
			return err
		}
		target, err := readGameDepotLink(int(handle.Fd()), "")
		if err != nil {
			return err
		}
		if target != stockTarget {
			return errGameDepotRuntimeModified
		}
		return nil
	}
	if !baseline.Mode().IsRegular() {
		return fmt.Errorf("unexpected file type %s in Steam build", baseline.Mode().Type())
	}
	modified, err := merge.differsFromPreviousBuild(handle, info, baseline, path)
	if modified {
		return errGameDepotRuntimeModified
	}
	return err
}

func (merge gameDepotOverlay) copyDirectory(live *os.File, relative string, depth int) error {
	if depth > 64 {
		return fmt.Errorf("gameserver update directory nesting is too deep at %q", relative)
	}
	for {
		entries, err := live.ReadDir(128)
		for _, entry := range entries {
			path := filepath.Join(relative, entry.Name())
			if slices.Contains(merge.profile.GeneratedPaths, path) {
				continue
			}
			switch path {
			case ".steamcmd", ".steam-dumps":
				continue
			case sevenDaysConfig:
				if merge.profile.MergeSevenDaysConfig {
					continue
				}
			}
			if err := merge.copyEntry(int(live.Fd()), entry, path, depth); err != nil {
				return fmt.Errorf("preserve gameserver instance entry %q: %w", path, err)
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

func (merge gameDepotOverlay) copyEntry(parent int, entry os.DirEntry, path string, depth int) error {
	baseline, err := merge.previous.Lstat(path)
	if err != nil && !os.IsNotExist(err) {
		return err
	}
	keepPath := merge.isMutablePath(path)
	preserve := baseline == nil || keepPath
	managedGameInfo := merge.profile.CS2 && path == filepath.Join(merge.profile.GameDirectory, "gameinfo.gi")
	switch {
	case entry.IsDir():
		dir, err := openGameDepotOverlayChild(parent, entry.Name(), unix.O_RDONLY|unix.O_DIRECTORY)
		if err != nil {
			return err
		}
		defer func() { _ = dir.Close() }()
		if baseline == nil || merge.profile.CS2 && keepPath {
			if err := merge.ensureDirectory(path); err != nil {
				return err
			}
		}
		return merge.copyDirectory(dir, path, depth+1)
	case entry.Type()&os.ModeSymlink != 0:
		if !preserve || managedGameInfo {
			return nil
		}
		return merge.copySymlink(parent, entry.Name(), path, baseline)
	case entry.Type().IsRegular():
		// O_PATH plus NO_XDEV recognizes mounted stock files too, without
		// letting unexpected device nodes open for I/O.
		handle, err := openGameDepotOverlayChild(parent, entry.Name(), unix.O_PATH)
		if err != nil {
			return err
		}
		defer func() { _ = handle.Close() }()
		info, err := handle.Stat()
		if err != nil {
			return err
		}
		if !info.Mode().IsRegular() {
			return fmt.Errorf("file is no longer regular")
		}
		if !preserve || managedGameInfo {
			return nil
		}
		if !merge.profile.CS2 && baseline != nil {
			// Keep only actual customizations to stock files shipped in a
			// directory where the game or its administrator stores changes.
			modified, err := merge.differsFromPreviousBuild(handle, info, baseline, path)
			if err != nil || !modified {
				return err
			}
		}
		return merge.copyRegular(handle, info, path)
	case entry.Type()&os.ModeSocket != 0:
		// Unix sockets from the old process must be created anew on start.
		return nil
	default:
		return fmt.Errorf("unsupported file type %s", entry.Type())
	}
}

func (merge gameDepotOverlay) isMutablePath(path string) bool {
	if len(merge.profile.MutablePaths) != 0 {
		for _, prefix := range merge.profile.MutablePaths {
			if path == prefix || strings.HasPrefix(path, prefix+"/") {
				return true
			}
		}
		return false
	}
	for part := range strings.SplitSeq(filepath.ToSlash(path), "/") {
		switch strings.ToLower(part) {
		case "cfg", "config", "configs", "addons", "plugins", "workshop", "logs", "save", "saves":
			return true
		}
	}
	switch strings.ToLower(filepath.Ext(path)) {
	case ".cfg", ".ini", ".log":
		return true
	}
	if merge.profile.CS2 {
		return false
	}
	if path == "steam_appid.txt" {
		return true
	}
	relative, withinGame := strings.CutPrefix(filepath.ToSlash(path), filepath.ToSlash(merge.profile.GameDirectory)+"/")
	if !withinGame {
		return false
	}
	first, _, _ := strings.Cut(strings.ToLower(relative), "/")
	switch first {
	case "maps", "mapsrc", "custom", "download", "downloads", "downloadlists",
		"lua", "data", "gamemodes", "cache", "scripts", "materials", "models",
		"sound", "resource", "particles", "screenshots", "demos",
		"gameinfo.txt", "steam.inf", "mapcycle.txt", "maplist.txt", "motd.txt", "motd_text.txt", "sv.db":
		return true
	default:
		return false
	}
}

func (merge gameDepotOverlay) differsFromPreviousBuild(handle *os.File, info, baseline os.FileInfo, path string) (bool, error) {
	if !baseline.Mode().IsRegular() || info.Size() != baseline.Size() {
		return true, nil
	}
	source, err := merge.openOwnedFile(handle, info)
	if err != nil {
		return false, err
	}
	defer func() { _ = source.Close() }()
	stock, err := merge.previous.Open(path)
	if err != nil {
		return false, err
	}
	defer func() { _ = stock.Close() }()
	var liveBytes, oldBytes [32 * 1024]byte
	for remaining := info.Size(); remaining > 0; {
		length := int(min(remaining, int64(len(liveBytes))))
		if _, err := io.ReadFull(source, liveBytes[:length]); err != nil {
			return false, err
		}
		if _, err := io.ReadFull(stock, oldBytes[:length]); err != nil {
			return false, err
		}
		if !bytes.Equal(liveBytes[:length], oldBytes[:length]) {
			return true, nil
		}
		remaining -= int64(length)
	}
	if err := verifyGameDepotOverlayFile(source, info); err != nil {
		return false, err
	}
	return false, nil
}

// Use opened descriptors for path traversal and prohibit both symbolic links
// and nested mount points, including bind mounts with the same device number.
func openGameDepotOverlayChild(parent int, name string, flags int) (*os.File, error) {
	if flags&unix.O_PATH == 0 {
		flags |= unix.O_NONBLOCK
	}
	fd, err := unix.Openat2(parent, name, &unix.OpenHow{
		Flags:   uint64(flags | unix.O_CLOEXEC),
		Resolve: unix.RESOLVE_BENEATH | unix.RESOLVE_NO_SYMLINKS | unix.RESOLVE_NO_XDEV,
	})
	if err != nil {
		return nil, err
	}
	return os.NewFile(uintptr(fd), name), nil
}

func openGameDepotOverlayDirectory(path string) (*os.File, error) {
	fd, err := unix.Open(path, unix.O_RDONLY|unix.O_CLOEXEC|unix.O_DIRECTORY|unix.O_NOFOLLOW, 0)
	if err != nil {
		return nil, err
	}
	return os.NewFile(uintptr(fd), path), nil
}

func (merge gameDepotOverlay) ensureDirectory(path string) error {
	if path == "." {
		return nil
	}
	info, err := merge.staged.Lstat(path)
	if err == nil {
		if !info.IsDir() {
			return fmt.Errorf("staged path %q is not a directory", path)
		}
		return nil
	}
	if !os.IsNotExist(err) {
		return err
	}
	if err := merge.ensureDirectory(filepath.Dir(path)); err != nil {
		return err
	}
	parent, err := openGameDepotOverlayChild(merge.stageFD, filepath.Dir(path), unix.O_RDONLY|unix.O_DIRECTORY)
	if err != nil {
		return err
	}
	defer func() { _ = parent.Close() }()
	name := filepath.Base(path)
	if err := unix.Mkdirat(int(parent.Fd()), name, 0750); err != nil {
		return err
	}
	dir, err := openGameDepotOverlayChild(int(parent.Fd()), name, unix.O_RDONLY|unix.O_DIRECTORY)
	if err != nil {
		return err
	}
	defer func() { _ = dir.Close() }()
	return dir.Chown(merge.uid, merge.gid)
}

func (merge gameDepotOverlay) openDestinationParent(path string) (*os.File, error) {
	dir := filepath.Dir(path)
	if err := merge.ensureDirectory(dir); err != nil {
		return nil, err
	}
	return openGameDepotOverlayChild(merge.stageFD, dir, unix.O_RDONLY|unix.O_DIRECTORY)
}

func (merge gameDepotOverlay) copySymlink(parent int, name, path string, baseline os.FileInfo) error {
	target, err := readGameDepotLink(parent, name)
	if err != nil {
		return err
	}
	if filepath.IsAbs(target) || !filepath.IsLocal(filepath.Join(filepath.Dir(path), target)) {
		return fmt.Errorf("symbolic link leaves the gameserver instance")
	}
	if !merge.profile.CS2 && baseline != nil && baseline.Mode()&os.ModeSymlink != 0 {
		stockTarget, err := merge.previous.Readlink(path)
		if err != nil || target == stockTarget {
			return err
		}
	}
	dest, err := merge.openDestinationParent(path)
	if err != nil {
		return err
	}
	defer func() { _ = dest.Close() }()
	destFD := int(dest.Fd())
	if err := removeGameDepotStagedFile(destFD, name); err != nil {
		return err
	}
	if err := unix.Symlinkat(target, destFD, name); err != nil {
		return err
	}
	return unix.Fchownat(destFD, name, merge.uid, merge.gid, unix.AT_SYMLINK_NOFOLLOW)
}

func readGameDepotLink(parent int, name string) (string, error) {
	var target [4096]byte
	size, err := unix.Readlinkat(parent, name, target[:])
	if err != nil {
		return "", err
	}
	if size == len(target) {
		return "", fmt.Errorf("gameserver symbolic link target is too long")
	}
	return string(target[:size]), nil
}

func (merge gameDepotOverlay) openOwnedFile(handle *os.File, info os.FileInfo) (*os.File, error) {
	// Instance-owned data may be written by the customer. Never read or
	// reassign other users' files, including hard links introduced locally.
	uid, _ := fileOwnerIDs(info)
	if uid != merge.uid {
		return nil, fmt.Errorf("unexpected file owner")
	}
	return os.Open(fmt.Sprintf("/proc/self/fd/%d", handle.Fd()))
}

func (merge gameDepotOverlay) copyRegular(handle *os.File, info os.FileInfo, path string) error {
	source, err := merge.openOwnedFile(handle, info)
	if err != nil {
		return err
	}
	defer func() { _ = source.Close() }()
	dest, err := merge.openDestinationParent(path)
	if err != nil {
		return err
	}
	defer func() { _ = dest.Close() }()
	name := filepath.Base(path)
	destFD := int(dest.Fd())
	if err := removeGameDepotStagedFile(destFD, name); err != nil {
		return err
	}
	fd, err := unix.Openat(destFD, name, unix.O_CREAT|unix.O_EXCL|unix.O_WRONLY|unix.O_CLOEXEC|unix.O_NOFOLLOW, 0600)
	if err != nil {
		return err
	}
	file := os.NewFile(uintptr(fd), name)
	defer func() { _ = file.Close() }()
	cloned, err := tryGameBuildReflink(file, source)
	if err != nil {
		return err
	}
	if !cloned {
		if _, err := io.CopyN(file, source, info.Size()); err != nil {
			return fmt.Errorf("copy instance file: %w", err)
		}
	}
	if err := verifyGameDepotOverlayFile(source, info); err != nil {
		return err
	}
	if err := file.Chown(merge.uid, merge.gid); err != nil {
		return err
	}
	if err := file.Chmod(info.Mode().Perm()); err != nil {
		return err
	}
	return file.Sync()
}

func verifyGameDepotOverlayFile(file *os.File, before os.FileInfo) error {
	after, err := file.Stat()
	if err != nil {
		return err
	}
	beforeStat, okBefore := before.Sys().(*syscall.Stat_t)
	afterStat, okAfter := after.Sys().(*syscall.Stat_t)
	if !okBefore || !okAfter || !os.SameFile(before, after) || before.Size() != after.Size() || beforeStat.Ctim != afterStat.Ctim {
		return fmt.Errorf("instance file changed during staging")
	}
	return nil
}

func removeGameDepotStagedFile(parent int, name string) error {
	err := unix.Unlinkat(parent, name, 0)
	if err != nil && !os.IsNotExist(err) {
		return err
	}
	return nil
}
