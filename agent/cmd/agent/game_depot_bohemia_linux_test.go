//go:build linux

package main

import (
	"bytes"
	"debug/elf"
	"encoding/binary"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const stockDayZImportConfig = `hostname = "Example";
password = ""; // Player password.
passwordAdmin = /* administrator password */ "";
maxPlayers = 60;
class Missions { class DayZ { template = "dayzOffline.chernarusplus"; }; };
`

func TestBohemiaPublisherImportRequiresNativeExecutableAndFreshDayZConfiguration(t *testing.T) {
	tests := []struct {
		name, path, content, wantError string
	}{
		{name: "stock"},
		{name: "shell wrapper", path: "DayZServer", content: "#!/bin/sh\n", wantError: "native Linux amd64 executable"},
		{name: "player password", path: "serverDZ.cfg", content: `PASSWORD = "instance-secret";`, wantError: "passwords"},
		{name: "administrator password", path: "serverDZ.cfg", content: `passwordAdmin = "instance-secret";`, wantError: "passwords"},
		{name: "preprocessor include", path: "serverDZ.cfg", content: `#include "private.cfg"`, wantError: "preprocessor"},
		{name: "commented example", path: "serverDZ.cfg", content: stockDayZImportConfig + `// passwordAdmin = "sample";`},
		{name: "private mission state", path: "mpmissions/dayzOffline.chernarusplus/storage_1/players.db", wantError: "mission storage"},
		{name: "active BattlEye settings", path: "battleye/BEServer_x64_active_cafe.cfg", wantError: "BattlEye configuration"},
	}
	recipe := gameDepotRecipe{Source: "dayz", Platforms: []string{"linux"}, RequireReflink: true}
	for _, test := range tests {
		t.Run(test.name, func(t *testing.T) {
			source := fixtureRegisteredDayZ(t, recipe, "123")
			if test.path != "" {
				writeCS2BuildFixture(t, source, test.path, test.content)
			}
			root, err := os.OpenRoot(source)
			if err != nil {
				t.Fatal(err)
			}
			defer func() { _ = root.Close() }()
			err = verifyBohemiaSharedDepot(root, "dayz")
			if test.wantError == "" {
				if err != nil {
					t.Fatal(err)
				}
				return
			}
			if err == nil || !strings.Contains(err.Error(), test.wantError) || strings.Contains(err.Error(), "instance-secret") {
				t.Fatalf("expected %q without credentials in the error, got %v", test.wantError, err)
			}
		})
	}
}

func TestBohemiaPublisherImportRejectsWrongArchitecture(t *testing.T) {
	source := t.TempDir()
	if err := os.Mkdir(filepath.Join(source, "battleye"), 0o700); err != nil {
		t.Fatal(err)
	}
	executable := filepath.Join(source, "arma3server_x64")
	root, err := os.OpenRoot(source)
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = root.Close() }()
	writeBohemiaTestELF(t, executable, elf.EM_AARCH64)
	if err := verifyBohemiaSharedDepot(root, "arma3"); err == nil || !strings.Contains(err.Error(), "native Linux amd64 executable") {
		t.Fatalf("expected to reject the wrong CPU architecture, got %v", err)
	}
	writeBohemiaTestELF(t, executable, elf.EM_X86_64)
	if err := verifyBohemiaSharedDepot(root, "arma3"); err != nil {
		t.Fatal(err)
	}
}

// The import tests read this ELF header and never execute its segment.
func writeBohemiaTestELF(t *testing.T, path string, machine elf.Machine) {
	t.Helper()
	header := elf.Header64{
		Ident:   [elf.EI_NIDENT]byte{0x7f, 'E', 'L', 'F', byte(elf.ELFCLASS64), byte(elf.ELFDATA2LSB), byte(elf.EV_CURRENT)},
		Type:    uint16(elf.ET_EXEC),
		Machine: uint16(machine),
		Version: uint32(elf.EV_CURRENT),
		Entry:   0x400000,
		Phnum:   1,
	}
	header.Ehsize = uint16(binary.Size(header))
	header.Phoff = uint64(header.Ehsize)
	header.Phentsize = uint16(binary.Size(elf.Prog64{}))
	size := uint64(header.Ehsize) + uint64(header.Phentsize)
	segment := elf.Prog64{Type: uint32(elf.PT_LOAD), Flags: uint32(elf.PF_R | elf.PF_X), Vaddr: header.Entry, Filesz: size, Memsz: size}
	var data bytes.Buffer
	if err := binary.Write(&data, binary.LittleEndian, header); err != nil {
		t.Fatal(err)
	}
	if err := binary.Write(&data, binary.LittleEndian, segment); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, data.Bytes(), 0o700); err != nil {
		t.Fatal(err)
	}
}
