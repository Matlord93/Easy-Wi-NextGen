//go:build linux

package main

import (
	"bytes"
	"fmt"
	"os"
	"sort"
	"strings"

	"golang.org/x/sys/unix"
)

func readSevenDaysDepotConfig(root *os.Root) ([]byte, os.FileInfo, error) {
	info, err := root.Lstat(sevenDaysConfig)
	if err != nil {
		return nil, nil, err
	}
	if !info.Mode().IsRegular() {
		return nil, nil, fmt.Errorf("%s must be a regular file", sevenDaysConfig)
	}
	f, err := root.Open(sevenDaysConfig)
	if err != nil {
		return nil, nil, err
	}
	defer func() { _ = f.Close() }()
	data, err := readSevenDaysDepotConfigBytes(f)
	return data, info, err
}

// Keep the next Steam build's defaults and comments. Carry over values
// explicitly changed by the instance only when that property still exists.
func mergeSevenDaysDepotConfig(previous, current, next []byte) ([]byte, error) {
	oldProps, err := parseSevenDaysDepotConfig(previous)
	if err != nil {
		return nil, fmt.Errorf("previous Steam configuration: %w", err)
	}
	currentProps, err := parseSevenDaysDepotConfig(current)
	if err != nil {
		return nil, fmt.Errorf("instance configuration: %w", err)
	}
	nextProps, err := parseSevenDaysDepotConfig(next)
	if err != nil {
		return nil, fmt.Errorf("new Steam configuration: %w", err)
	}
	overrides := make(map[string]string)
	keys := make([]string, 0, len(currentProps))
	for key := range currentProps {
		keys = append(keys, key)
	}
	sort.Strings(keys)
	var changed []string
	for _, key := range keys {
		value := currentProps[key]
		if old, known := oldProps[key]; known && old == value {
			continue
		}
		vendor, known := nextProps[key]
		if !known {
			if (key == "UserDataFolder" || key == "SaveGameFolder") && strings.TrimSpace(value) == "" {
				continue
			}
			return nil, fmt.Errorf("the new build no longer supports the customized setting %q. Review %s before updating", key, sevenDaysConfig)
		}
		if vendor != value {
			changed = append(changed, key)
			overrides[key] = value
		}
	}
	if len(changed) == 0 {
		return next, nil
	}
	return setSevenDaysConfigPorts(next, changed, overrides)
}

func verifySevenDaysDepotConfigTransition(instancePath, previousPath, nextPath string, uid, gid int) error {
	live, err := openGameDepotOverlayDirectory(instancePath)
	if err != nil {
		return err
	}
	defer func() { _ = live.Close() }()
	previous, err := os.OpenRoot(previousPath)
	if err != nil {
		return err
	}
	defer func() { _ = previous.Close() }()
	next, err := os.OpenRoot(nextPath)
	if err != nil {
		return err
	}
	defer func() { _ = next.Close() }()
	merge := gameDepotOverlay{previous: previous, staged: next, uid: uid, gid: gid}
	return merge.mergeSevenDaysToDieSharedConfig(live, false)
}

func (merge gameDepotOverlay) mergeSevenDaysToDieSharedConfig(live *os.File, publish bool) error {
	handle, err := openGameDepotOverlayChild(int(live.Fd()), sevenDaysConfig, unix.O_PATH)
	if err != nil {
		return err
	}
	defer func() { _ = handle.Close() }()
	info, err := handle.Stat()
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() {
		return fmt.Errorf("%s must be a regular file", sevenDaysConfig)
	}
	file, err := merge.openOwnedFile(handle, info)
	if err != nil {
		return err
	}
	defer func() { _ = file.Close() }()
	current, err := readSevenDaysDepotConfigBytes(file)
	if err != nil {
		return err
	}
	if err := verifyGameDepotOverlayFile(file, info); err != nil {
		return err
	}
	previous, _, err := readSevenDaysDepotConfig(merge.previous)
	if err != nil {
		return err
	}
	next, nextInfo, err := readSevenDaysDepotConfig(merge.staged)
	if err != nil {
		return err
	}
	result, err := mergeSevenDaysDepotConfig(previous, current, next)
	if err != nil || !publish || bytes.Equal(result, next) {
		return err
	}
	return publishInstanceRootFile(merge.staged, sevenDaysConfig, bytes.NewReader(result), nextInfo.Mode().Perm(), nextInfo)
}
