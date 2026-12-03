package main

import (
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"

	"golang.org/x/sys/unix"
)

const (
	gameStorageMaxBlockDevices = 24
	gameStorageMaxBlockDepth   = 12
	gameStorageMaxAttribute    = 4096
)

type gameStorageBlockDevice struct {
	Device    string   `json:"device"`
	Type      string   `json:"type"`
	Parents   []string `json:"parents"`
	RAIDLevel string   `json:"raid_level,omitempty"`
}

func inspectGameStorageBlock(source, deviceNumber string) (string, []gameStorageBlockDevice, string, []string) {
	number := normalizeGameStorageBlockNumber(deviceNumber)
	device, backing, softwareRAID, controllers := inspectGameStorageBlockTopology("/sys", number)
	if device != "" {
		return device, backing, softwareRAID, controllers
	}

	// Btrfs may report an anonymous major:minor for the mount itself. Only
	// fall back to a source that is an actual block node under /dev.
	blockPath, sourceNumber := gameStorageBlockSource(source)
	if blockPath == "" || (number != "" && !strings.HasPrefix(number, "0:") && number != sourceNumber) {
		return "", nil, "unknown", nil
	}
	if number != sourceNumber {
		device, backing, softwareRAID, controllers = inspectGameStorageBlockTopology("/sys", sourceNumber)
		if device != "" {
			return device, backing, softwareRAID, controllers
		}
	}
	return blockPath, nil, "unknown", nil
}

func gameStorageBlockSource(source string) (string, string) {
	if !strings.HasPrefix(source, "/dev/") || !validGameStorageDeviceName(strings.TrimPrefix(source, "/dev/")) {
		return "", ""
	}
	path, err := filepath.EvalSymlinks(source)
	if err != nil || !strings.HasPrefix(path, "/dev/") || !validGameStorageDeviceName(strings.TrimPrefix(path, "/dev/")) {
		return "", ""
	}
	var stat unix.Stat_t
	if unix.Stat(path, &stat) != nil || stat.Mode&unix.S_IFMT != unix.S_IFBLK {
		return "", ""
	}
	return path, fmt.Sprintf("%d:%d", unix.Major(uint64(stat.Rdev)), unix.Minor(uint64(stat.Rdev)))
}

func normalizeGameStorageBlockNumber(value string) string {
	major, minor, ok := strings.Cut(value, ":")
	if !ok {
		return ""
	}
	majorNumber, majorErr := strconv.ParseUint(major, 10, 32)
	minorNumber, minorErr := strconv.ParseUint(minor, 10, 32)
	if majorErr != nil || minorErr != nil {
		return ""
	}
	return fmt.Sprintf("%d:%d", majorNumber, minorNumber)
}

type gameStorageBlockTree struct {
	devicesRoot string
	devices     []gameStorageBlockDevice
	visited     map[string]string
	active      map[string]bool
	controllers []string
	incomplete  bool
	hasMD       bool
}

func inspectGameStorageBlockTopology(sysRoot, number string) (string, []gameStorageBlockDevice, string, []string) {
	if number == "" || normalizeGameStorageBlockNumber(number) != number {
		return "", nil, "unknown", nil
	}
	tree := gameStorageBlockTree{
		devicesRoot: filepath.Join(sysRoot, "devices"),
		visited:     make(map[string]string),
		active:      make(map[string]bool),
	}
	device := tree.addDevice(filepath.Join(sysRoot, "dev", "block", number), 0)
	softwareRAID := "unknown"
	if tree.hasMD {
		softwareRAID = "detected"
	} else if device != "" && !tree.incomplete {
		softwareRAID = "none_detected"
	}
	slices.Sort(tree.controllers)
	return device, tree.devices, softwareRAID, slices.Compact(tree.controllers)
}

func (tree *gameStorageBlockTree) addDevice(path string, depth int) string {
	path, err := filepath.EvalSymlinks(path)
	if err != nil || !strings.HasPrefix(path, tree.devicesRoot+"/") || tree.active[path] {
		tree.incomplete = true
		return ""
	}
	if device, found := tree.visited[path]; found {
		return device
	}
	if depth >= gameStorageMaxBlockDepth || len(tree.devices) >= gameStorageMaxBlockDevices {
		tree.incomplete = true
		return ""
	}
	device := readGameStorageDevice(path)
	if device.Device == "" {
		tree.incomplete = true
		return ""
	}

	tree.active[path] = true
	defer delete(tree.active, path)
	index := len(tree.devices)
	tree.devices = append(tree.devices, device)
	tree.visited[path] = device.Device
	if device.Type == "md" {
		tree.hasMD = true
	}
	tree.recordRAIDController(path)

	parents, complete := gameStorageBlockParents(path, device.Type)
	tree.incomplete = tree.incomplete || !complete
	for _, parent := range parents {
		if name := tree.addDevice(parent, depth+1); name != "" {
			device.Parents = append(device.Parents, name)
		}
	}
	slices.Sort(device.Parents)
	device.Parents = slices.Compact(device.Parents)
	tree.devices[index] = device
	return device.Device
}

func readGameStorageDevice(path string) gameStorageBlockDevice {
	if normalizeGameStorageBlockNumber(readGameStorageBlockAttribute(filepath.Join(path, "dev"))) == "" {
		return gameStorageBlockDevice{}
	}
	name, eventType := "", ""
	for line := range strings.SplitSeq(readGameStorageBlockAttribute(filepath.Join(path, "uevent")), "\n") {
		if value, ok := strings.CutPrefix(line, "DEVNAME="); ok {
			name = value
		}
		if value, ok := strings.CutPrefix(line, "DEVTYPE="); ok {
			eventType = value
		}
	}
	if !validGameStorageDeviceName(name) {
		return gameStorageBlockDevice{}
	}
	device := gameStorageBlockDevice{Device: "/dev/" + name, Type: "disk", Parents: []string{}}
	switch {
	case eventType == "partition":
		device.Type = "partition"
	case gameStorageHasDirectory(filepath.Join(path, "md")):
		device.Type = "md"
		level := readGameStorageBlockAttribute(filepath.Join(path, "md", "level"))
		if slices.Contains([]string{"linear", "raid0", "raid1", "raid4", "raid5", "raid6", "raid10", "multipath", "faulty", "container"}, level) {
			device.RAIDLevel = level
		}
	case gameStorageHasDirectory(filepath.Join(path, "dm")):
		device.Type = "dm"
		uuid := readGameStorageBlockAttribute(filepath.Join(path, "dm", "uuid"))
		if strings.HasPrefix(uuid, "LVM-") {
			device.Type = "lvm"
		} else if strings.HasPrefix(uuid, "CRYPT-") {
			device.Type = "dm_crypt"
		}
	case gameStorageHasDirectory(filepath.Join(path, "loop")):
		device.Type = "loop"
	}
	return device
}

func gameStorageBlockParents(path, kind string) ([]string, bool) {
	if kind == "partition" {
		return []string{filepath.Dir(path)}, true
	}
	if kind == "loop" {
		// Looking up a backing file would widen the diagnostic's file scope.
		return nil, false
	}
	dir, err := os.Open(filepath.Join(path, "slaves"))
	if err != nil {
		return nil, false
	}
	defer func() { _ = dir.Close() }()

	names, err := dir.Readdirnames(gameStorageMaxBlockDevices + 1)
	if err != nil && !errors.Is(err, io.EOF) {
		return nil, false
	}
	complete := len(names) <= gameStorageMaxBlockDevices
	switch kind {
	case "dm", "lvm", "dm_crypt":
		complete = complete && len(names) != 0
	}
	slices.Sort(names)
	for index := range names {
		names[index] = filepath.Join(path, "slaves", names[index])
	}
	return names[:min(len(names), gameStorageMaxBlockDevices)], complete
}

func (tree *gameStorageBlockTree) recordRAIDController(path string) {
	for range 32 {
		if path == tree.devicesRoot || !strings.HasPrefix(path, tree.devicesRoot+"/") {
			return
		}
		if strings.EqualFold(readGameStorageBlockAttribute(filepath.Join(path, "class")), "0x010400") {
			subsystem, err := os.Readlink(filepath.Join(path, "subsystem"))
			driver, driverErr := os.Readlink(filepath.Join(path, "driver"))
			name := filepath.Base(driver)
			if err == nil && filepath.Base(subsystem) == "pci" && driverErr == nil && validGameStorageDeviceName(name) {
				tree.controllers = append(tree.controllers, name)
			}
			return
		}
		path = filepath.Dir(path)
	}
}

func readGameStorageBlockAttribute(path string) string {
	file, err := os.Open(path)
	if err != nil {
		return ""
	}
	defer func() { _ = file.Close() }()
	data, err := io.ReadAll(io.LimitReader(file, gameStorageMaxAttribute+1))
	if err != nil || len(data) > gameStorageMaxAttribute {
		return ""
	}
	return strings.TrimSpace(string(data))
}

func gameStorageHasDirectory(path string) bool {
	info, err := os.Stat(path)
	return err == nil && info.IsDir()
}

func validGameStorageDeviceName(name string) bool {
	if len(name) == 0 || len(name) > 96 || name == "." || !filepath.IsLocal(name) || filepath.Clean(name) != name {
		return false
	}
	for _, char := range name {
		switch {
		case char >= 'a' && char <= 'z', char >= 'A' && char <= 'Z', char >= '0' && char <= '9',
			char == '/', char == '-', char == '_', char == '.', char == '+', char == '!':
		default:
			return false
		}
	}
	return true
}
