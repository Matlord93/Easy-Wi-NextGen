package main

import (
	"path/filepath"
	"reflect"
	"slices"
	"testing"
	"unsafe"
)

func TestGameStorageBtrfsInfoMatchesTheKernelABI(t *testing.T) {
	var info gameStorageBtrfsFSInfo
	if unsafe.Sizeof(info) != 1024 || unsafe.Offsetof(info.numDevices) != 8 || unsafe.Offsetof(info.fsid) != 16 {
		t.Fatal("BTRFS_IOC_FS_INFO needs a 1,024-byte buffer with device count and FSID at UAPI offsets")
	}
}

func TestGameStorageBtrfsUsesOnlyTheSelectedFilesystem(t *testing.T) {
	sysRoot := t.TempDir()
	fsid := [16]byte{0x00, 0x11, 0x22, 0x33, 0x44, 0x55, 0x66, 0x77, 0x88, 0x99, 0xaa, 0xbb, 0xcc, 0xdd, 0xee, 0xff}
	filesystems := filepath.Join(sysRoot, "fs", "btrfs")
	selected := filepath.Join(filesystems, "00112233-4455-6677-8899-aabbccddeeff")
	unrelated := filepath.Join(filesystems, "ffffffff-ffff-ffff-ffff-ffffffffffff")
	for _, member := range []struct {
		name, number string
	}{
		{name: "vdb", number: "252:16"},
		{name: "vda", number: "252:0"},
	} {
		device := filepath.Join(sysRoot, "devices", "virtual", "block", member.name)
		fixtureGameStorageBlockDevice(t, sysRoot, device, member.name, "disk", member.number)
		linkGameStorageBlockFixture(t, "../../../../devices/virtual/block/"+member.name, filepath.Join(selected, "devices", member.name))
	}
	writeGameStorageBlockFixture(t, filepath.Join(selected, "allocation", "data", "raid1", "total_bytes"), "1048576\n")
	writeGameStorageBlockFixture(t, filepath.Join(selected, "allocation", "data", "raid0", "total_bytes"), "0\n")
	writeGameStorageBlockFixture(t, filepath.Join(selected, "allocation", "data", "raid7", "total_bytes"), "100\n")
	writeGameStorageBlockFixture(t, filepath.Join(selected, "allocation", "metadata", "raid1", "total_bytes"), "1024\n")
	writeGameStorageBlockFixture(t, filepath.Join(selected, "allocation", "system", "dup", "total_bytes"), "1024\n")
	writeGameStorageBlockFixture(t, filepath.Join(selected, "allocation", "mixed", "single", "total_bytes"), "10\n")
	writeGameStorageBlockFixture(t, filepath.Join(unrelated, "allocation", "data", "raid6", "total_bytes"), "3000\n")
	linkGameStorageBlockFixture(t, filepath.Join(unrelated, "allocation", "data", "raid6"), filepath.Join(selected, "allocation", "data", "raid6"))

	info := inspectGameStorageBtrfsSysfs(sysRoot, fsid, 2)
	if info.Membership != "complete" || !slices.Equal(info.Devices, []string{"/dev/vda", "/dev/vdb"}) ||
		!slices.Equal(info.DeviceNumbers, []string{"252:0", "252:16"}) {
		t.Fatalf("unexpected selected members: %+v", info)
	}
	profiles := map[string][]string{
		"data": {"raid1"}, "metadata": {"raid1"}, "mixed": {"single"}, "system": {"dup"},
	}
	if !reflect.DeepEqual(info.Profiles, profiles) {
		t.Fatalf("unexpected active profiles: %v, want %v", info.Profiles, profiles)
	}
}

func TestGameStorageBtrfsReportsPartialAndMissingInventory(t *testing.T) {
	sysRoot := t.TempDir()
	fsid := [16]byte{0x12, 0x34}
	selected := filepath.Join(sysRoot, "fs", "btrfs", "12340000-0000-0000-0000-000000000000")
	device := filepath.Join(sysRoot, "devices", "virtual", "block", "sda")
	fixtureGameStorageBlockDevice(t, sysRoot, device, "sda", "disk", "8:0")
	linkGameStorageBlockFixture(t, device, filepath.Join(selected, "devices", "sda"))
	linkGameStorageBlockFixture(t, t.TempDir(), filepath.Join(selected, "devices", "out-of-scope"))

	info := inspectGameStorageBtrfsSysfs(sysRoot, fsid, 2)
	if info.Membership != "partial" || !slices.Equal(info.Devices, []string{"/dev/sda"}) {
		t.Fatalf("an incomplete inventory must only report the member it could prove: %+v", info)
	}
	if missing := inspectGameStorageBtrfsSysfs(sysRoot, [16]byte{0x56, 0x78}, 2); missing.Membership != "unknown" ||
		len(missing.Devices) != 0 || len(missing.Profiles) != 0 {
		t.Fatalf("unavailable filesystem evidence should remain unknown: %+v", missing)
	}
}
