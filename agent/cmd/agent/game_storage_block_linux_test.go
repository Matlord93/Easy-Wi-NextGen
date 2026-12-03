package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"reflect"
	"slices"
	"strings"
	"testing"
)

func TestGameStorageBlockTopologyFollowsSelectedLVMRAIDAndPartition(t *testing.T) {
	root := t.TempDir()
	pci := filepath.Join(root, "devices", "pci0000:00", "0000:00:01.0")
	disk := filepath.Join(pci, "host0", "target0:0:0", "0:0:0:0", "block", "sda")
	partition := filepath.Join(disk, "sda3")
	md := filepath.Join(root, "devices", "virtual", "block", "md127")
	lvm := filepath.Join(root, "devices", "virtual", "block", "dm-0")
	fixtureGameStorageBlockDevice(t, root, disk, "sda", "disk", "8:0")
	fixtureGameStorageBlockDevice(t, root, partition, "sda3", "partition", "8:3")
	fixtureGameStorageBlockDevice(t, root, md, "md127", "disk", "9:127")
	fixtureGameStorageBlockDevice(t, root, lvm, "dm-0", "disk", "253:0")
	writeGameStorageBlockFixture(t, filepath.Join(md, "md", "level"), "raid1\n")
	writeGameStorageBlockFixture(t, filepath.Join(lvm, "dm", "uuid"), "LVM-secret-disk-id\n")
	linkGameStorageBlockFixture(t, partition, filepath.Join(md, "slaves", "sda3"))
	linkGameStorageBlockFixture(t, md, filepath.Join(lvm, "slaves", "md127"))
	fixtureGameStorageRAIDController(t, pci, "megaraid_sas")

	unrelatedPCI := filepath.Join(root, "devices", "pci0000:00", "0000:00:02.0")
	fixtureGameStorageBlockDevice(t, root, filepath.Join(unrelatedPCI, "block", "sdb"), "sdb", "disk", "8:16")
	fixtureGameStorageRAIDController(t, unrelatedPCI, "hpsa")

	source, devices, softwareRAID, controllers := inspectGameStorageBlockTopology(root, "253:0")
	if source != "/dev/dm-0" || softwareRAID != "detected" || !slices.Equal(controllers, []string{"megaraid_sas"}) {
		t.Fatalf("unexpected selected source, md or PCI evidence: %q, %q, %v", source, softwareRAID, controllers)
	}
	expected := []gameStorageBlockDevice{
		{Device: "/dev/dm-0", Type: "lvm", Parents: []string{"/dev/md127"}},
		{Device: "/dev/md127", Type: "md", Parents: []string{"/dev/sda3"}, RAIDLevel: "raid1"},
		{Device: "/dev/sda3", Type: "partition", Parents: []string{"/dev/sda"}},
		{Device: "/dev/sda", Type: "disk", Parents: []string{}},
	}
	if !reflect.DeepEqual(devices, expected) {
		t.Fatalf("backing chain = %#v, want %#v", devices, expected)
	}
	encoded, err := json.Marshal(devices)
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(encoded), "secret") || strings.Contains(string(encoded), "sdb") {
		t.Fatalf("block report included unrelated or sensitive data: %s", encoded)
	}
}

func TestGameStorageBlockTopologyReportsMissingAndCyclicEvidence(t *testing.T) {
	root := t.TempDir()
	dm := filepath.Join(root, "devices", "virtual", "block", "dm-1")
	fixtureGameStorageBlockDevice(t, root, dm, "dm-1", "disk", "253:1")
	writeGameStorageBlockFixture(t, filepath.Join(dm, "dm", "uuid"), "CRYPT-LUKS2-private\n")
	linkGameStorageBlockFixture(t, dm, filepath.Join(dm, "slaves", "dm-1"))
	linkGameStorageBlockFixture(t, t.TempDir(), filepath.Join(dm, "slaves", "outside"))

	source, devices, softwareRAID, controllers := inspectGameStorageBlockTopology(root, "253:1")
	if source != "/dev/dm-1" || len(devices) != 1 || devices[0].Type != "dm_crypt" ||
		len(devices[0].Parents) != 0 || softwareRAID != "unknown" || len(controllers) != 0 {
		t.Fatalf("cyclic and out-of-scope evidence were accepted: %q, %#v, %q, %v", source, devices, softwareRAID, controllers)
	}
	if source, devices, softwareRAID, controllers := inspectGameStorageBlockTopology(root, "../1:2"); source != "" ||
		len(devices) != 0 || softwareRAID != "unknown" || len(controllers) != 0 {
		t.Fatal("invalid device number should produce an unknown result")
	}
}

func TestGameStorageBlockTopologyDoesNotInferHardwareRAIDFromDriver(t *testing.T) {
	root := t.TempDir()
	pci := filepath.Join(root, "devices", "pci0000:00", "0000:00:01.0")
	disk := filepath.Join(pci, "block", "vda")
	fixtureGameStorageBlockDevice(t, root, disk, "vda", "disk", "252:0")
	fixtureGameStorageRAIDController(t, pci, "megaraid_sas")
	writeGameStorageBlockFixture(t, filepath.Join(pci, "class"), "0x010000\n")

	source, backing, softwareRAID, controllers := inspectGameStorageBlockTopology(root, "252:0")
	if source != "/dev/vda" || len(backing) != 1 || softwareRAID != "none_detected" || len(controllers) != 0 {
		t.Fatalf("driver name alone was interpreted as hardware RAID: %q, %v, %q, %v", source, backing, softwareRAID, controllers)
	}
	for _, invalid := range []string{"user:password@hostname:/path", "/dev/null", "/dev/../etc/passwd"} {
		if path, number := gameStorageBlockSource(invalid); path != "" || number != "" {
			t.Fatalf("unrelated source was accepted: %q, %q", path, number)
		}
	}
}

func fixtureGameStorageBlockDevice(t *testing.T, root, path, name, kind, number string) {
	t.Helper()
	writeGameStorageBlockFixture(t, filepath.Join(path, "dev"), number+"\n")
	writeGameStorageBlockFixture(t, filepath.Join(path, "uevent"), "DEVNAME="+name+"\nDEVTYPE="+kind+"\n")
	if err := os.MkdirAll(filepath.Join(path, "slaves"), 0700); err != nil {
		t.Fatal(err)
	}
	linkGameStorageBlockFixture(t, path, filepath.Join(root, "dev", "block", number))
}

func fixtureGameStorageRAIDController(t *testing.T, path, driver string) {
	t.Helper()
	writeGameStorageBlockFixture(t, filepath.Join(path, "class"), "0x010400\n")
	linkGameStorageBlockFixture(t, "../../../bus/pci", filepath.Join(path, "subsystem"))
	linkGameStorageBlockFixture(t, "../../../bus/pci/drivers/"+driver, filepath.Join(path, "driver"))
}

func writeGameStorageBlockFixture(t *testing.T, path, contents string) {
	t.Helper()
	if err := os.MkdirAll(filepath.Dir(path), 0700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte(contents), 0600); err != nil {
		t.Fatal(err)
	}
}

func linkGameStorageBlockFixture(t *testing.T, target, path string) {
	t.Helper()
	if err := os.MkdirAll(filepath.Dir(path), 0700); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(target, path); err != nil {
		t.Fatal(err)
	}
}
