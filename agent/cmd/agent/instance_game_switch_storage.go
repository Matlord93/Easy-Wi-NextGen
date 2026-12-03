package main

import (
	"bufio"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
)

func clearGameSwitchTarget(plan gameSwitchPlan) error {
	root, realRoot, err := openGameSwitchRoot(plan)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()
	profiles, err := openGameSwitchDirectory(root, gameserverProfilesDirectory)
	if os.IsNotExist(err) {
		return nil
	}
	if err != nil {
		return err
	}
	defer func() { _ = profiles.Close() }()
	profileRoot := filepath.Join(realRoot, gameserverProfilesDirectory)
	if err := verifyGameSwitchRemovals(profileRoot, []string{filepath.Join(profileRoot, plan.targetTemplateID)}); err != nil {
		return err
	}
	if err := profiles.RemoveAll(plan.targetTemplateID); err != nil {
		return err
	}
	if plan.source == plan.root {
		remaining, err := gameSwitchRemovalEntries(profiles, "")
		if err != nil {
			return err
		}
		if len(remaining) == 0 {
			return root.Remove(gameserverProfilesDirectory)
		}
	}
	return nil
}

func deleteOldGameSwitchData(plan gameSwitchPlan) error {
	root, realRoot, err := openGameSwitchRoot(plan)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()
	profiles, err := openGameSwitchDirectory(root, gameserverProfilesDirectory)
	if err != nil {
		return err
	}
	defer func() { _ = profiles.Close() }()
	if info, err := profiles.Lstat(plan.targetTemplateID); err != nil || !info.IsDir() {
		return errors.New("activated game directory is unavailable; existing data was preserved")
	}

	oldFiles, err := gameSwitchRemovalEntries(root, gameserverProfilesDirectory)
	if err != nil {
		return err
	}
	oldProfiles, err := gameSwitchRemovalEntries(profiles, plan.targetTemplateID)
	if err != nil {
		return err
	}
	paths := make([]string, 0, len(oldFiles)+len(oldProfiles))
	for _, name := range oldFiles {
		paths = append(paths, filepath.Join(realRoot, name))
	}
	profileRoot := filepath.Join(realRoot, gameserverProfilesDirectory)
	for _, name := range oldProfiles {
		paths = append(paths, filepath.Join(profileRoot, name))
	}
	if err := verifyGameSwitchRemovals(profileRoot, paths); err != nil {
		return err
	}
	for _, name := range oldFiles {
		if err := root.RemoveAll(name); err != nil {
			return fmt.Errorf("remove old game entry %q: %w", name, err)
		}
	}
	for _, name := range oldProfiles {
		if err := profiles.RemoveAll(name); err != nil {
			return fmt.Errorf("remove old game profile %q: %w", name, err)
		}
	}
	return nil
}

func openGameSwitchRoot(plan gameSwitchPlan) (*os.Root, string, error) {
	base := filepath.Dir(plan.home)
	relative, err := filepath.Rel(base, plan.root)
	if err != nil || !filepath.IsLocal(relative) || relative == "." {
		return nil, "", errors.New("invalid gameserver root relative to the provisioning base")
	}
	root, err := os.OpenRoot(base)
	if err != nil {
		return nil, "", err
	}
	// The operator may select a symlink as the base. Within it we only open
	// actual directories from the expected account down to its instance.
	for part := range strings.SplitSeq(relative, string(filepath.Separator)) {
		next, err := openGameSwitchDirectory(root, part)
		_ = root.Close()
		if err != nil {
			return nil, "", err
		}
		root = next
	}
	realPath, err := filepath.EvalSymlinks(plan.root)
	if err != nil {
		_ = root.Close()
		return nil, "", err
	}
	info, err := os.Stat(realPath)
	if err != nil {
		_ = root.Close()
		return nil, "", err
	}
	if opened, err := root.Stat("."); err != nil || !os.SameFile(info, opened) {
		_ = root.Close()
		return nil, "", errors.New("gameserver root changed during validation")
	}
	return root, realPath, nil
}

func openGameSwitchDirectory(root *os.Root, name string) (*os.Root, error) {
	info, err := root.Lstat(name)
	if err != nil {
		return nil, err
	}
	if !info.IsDir() {
		return nil, fmt.Errorf("gameserver path %q must be a regular directory", name)
	}
	dir, err := root.OpenRoot(name)
	if err != nil {
		return nil, err
	}
	if opened, err := dir.Stat("."); err != nil || !os.SameFile(info, opened) {
		_ = dir.Close()
		return nil, fmt.Errorf("gameserver path %q changed during validation", name)
	}
	return dir, nil
}

func gameSwitchRemovalEntries(root *os.Root, keep string) ([]string, error) {
	dir, err := root.Open(".")
	if err != nil {
		return nil, err
	}
	defer func() { _ = dir.Close() }()
	entries, err := dir.ReadDir(-1)
	if err != nil {
		return nil, err
	}
	remove := make([]string, 0, len(entries))
	for _, entry := range entries {
		if entry.Name() != keep {
			remove = append(remove, entry.Name())
		}
	}
	return remove, nil
}

func verifyGameSwitchRemovals(profileRoot string, paths []string) error {
	if len(paths) == 0 {
		return nil
	}
	f, err := os.Open("/proc/self/mountinfo")
	if err != nil {
		return fmt.Errorf("verify filesystem boundaries before deleting game data: %w", err)
	}
	defer func() { _ = f.Close() }()
	return verifyGameSwitchMountpoints(bufio.NewScanner(f), profileRoot, paths)
}

var mountInfoPathDecoder = strings.NewReplacer(`\040`, " ", `\011`, "\t", `\012`, "\n", `\134`, `\`)

func verifyGameSwitchMountpoints(scanner *bufio.Scanner, profileRoot string, paths []string) error {
	for scanner.Scan() {
		fields := strings.Fields(scanner.Text())
		if len(fields) < 5 || !filepath.IsAbs(fields[4]) {
			return errors.New("invalid filesystem mount information")
		}
		mountpoint := filepath.Clean(mountInfoPathDecoder.Replace(fields[4]))
		if mountpoint == profileRoot {
			return fmt.Errorf("gameserver profile directory %q is a mount point", profileRoot)
		}
		for _, path := range paths {
			if mountpoint == path || strings.HasPrefix(mountpoint, path+string(filepath.Separator)) {
				return fmt.Errorf("cannot delete game data at mounted path %q", mountpoint)
			}
		}
	}
	return scanner.Err()
}
