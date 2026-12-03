//go:build linux

package main

import (
	"debug/elf"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"strings"

	"golang.org/x/sys/unix"
)

func verifyBohemiaSharedDepot(root *os.Root, source string) error {
	profile, supported := licensedBohemiaDepotProfile(source)
	if !supported {
		return errors.New("unknown Bohemia publisher depot")
	}
	dir, err := root.Open(".")
	if err != nil {
		return err
	}
	defer func() { _ = dir.Close() }()
	for _, path := range profile.Executables {
		if err := verifyBohemiaDepotExecutable(dir, path); err != nil {
			return err
		}
	}
	battleye, err := fs.ReadDir(root.FS(), "battleye")
	if err != nil {
		return err
	}
	for _, entry := range battleye {
		name := strings.ToLower(entry.Name())
		if strings.HasPrefix(name, "beserver") && strings.HasSuffix(name, ".cfg") {
			return errors.New("import a fresh Bohemia distribution without BattlEye configuration")
		}
	}
	if source != "dayz" {
		return nil
	}

	owner, err := dir.Stat()
	if err != nil {
		return err
	}
	config, _, err := readBohemiaSharedConfig(dir, owner, "serverDZ.cfg")
	if err != nil {
		return err
	}
	if err := verifyDayZDepotCredentials(config); err != nil {
		return err
	}
	saves, err := fs.Glob(root.FS(), "mpmissions/*/storage_*")
	if err != nil {
		return err
	}
	if len(saves) != 0 {
		return errors.New("import a fresh DayZ distribution without mission storage")
	}
	return nil
}

func verifyBohemiaDepotExecutable(dir *os.File, name string) error {
	handle, err := openGameDepotOverlayChild(int(dir.Fd()), name, unix.O_PATH)
	if err != nil {
		return err
	}
	defer func() { _ = handle.Close() }()
	info, err := handle.Stat()
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() || info.Mode().Perm()&0o100 == 0 {
		return fmt.Errorf("the publisher binary %q must be an executable regular file", name)
	}
	file, err := (gameDepotOverlay{uid: os.Geteuid()}).openOwnedFile(handle, info)
	if err != nil {
		return err
	}
	defer func() { _ = file.Close() }()
	header, err := elf.NewFile(file)
	if err != nil || header.Class != elf.ELFCLASS64 || header.Data != elf.ELFDATA2LSB || header.Machine != elf.EM_X86_64 ||
		(header.OSABI != elf.ELFOSABI_NONE && header.OSABI != elf.ELFOSABI_LINUX) ||
		(header.Type != elf.ET_EXEC && header.Type != elf.ET_DYN) {
		return fmt.Errorf("the publisher binary %q must be a native Linux amd64 executable", name)
	}
	for _, segment := range header.Progs {
		if segment.Type == elf.PT_LOAD && segment.Flags&elf.PF_X != 0 &&
			header.Entry >= segment.Vaddr && header.Entry-segment.Vaddr < segment.Filesz &&
			segment.Off <= uint64(info.Size()) && segment.Filesz <= uint64(info.Size())-segment.Off {
			return verifyGameDepotOverlayFile(file, info)
		}
	}
	return fmt.Errorf("the publisher binary %q is missing a loadable executable entry point", name)
}

func verifyDayZDepotCredentials(config string) error {
	tokens := bohemiaConfigTokens(config)
	for index, span := range tokens {
		key := bohemiaTokenValue(config, span)
		if key == "#" {
			return errors.New("import serverDZ.cfg without preprocessor directives")
		}
		if !strings.EqualFold(key, "password") && !strings.EqualFold(key, "passwordAdmin") {
			continue
		}
		if index+3 >= len(tokens) || bohemiaTokenValue(config, tokens[index+1]) != "=" ||
			bohemiaTokenValue(config, tokens[index+2]) != `""` || bohemiaTokenValue(config, tokens[index+3]) != ";" {
			return errors.New("import serverDZ.cfg without player or administrator passwords")
		}
	}
	return nil
}
