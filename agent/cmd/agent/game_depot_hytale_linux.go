//go:build linux

package main

import (
	"archive/zip"
	"bytes"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"strings"
)

const (
	hytaleZipDirectoryLimit = 64 << 20
	hytaleZipEntryLimit     = 500_000
	hytaleManifestLimit     = 64 << 10
)

// Accept the vendor's immutable server files only. In particular, a directory
// from an authenticated bootstrap or a previously run server may contain both
// halves of the encrypted credential store and must never become a shared build.
func verifyHytaleSharedDepot(root *os.Root) error {
	fsys := root.FS()
	allowed := map[string]bool{
		"Assets.zip":               false,
		"Server":                   true,
		"Server/HytaleServer.jar":  false,
		"Server/HytaleServer.aot":  false,
		"Server/Licenses":          true,
		officialArchiveBuildMarker: false,
	}
	if err := fs.WalkDir(fsys, ".", func(path string, entry fs.DirEntry, err error) error {
		if err != nil || path == "." {
			return err
		}
		directory, known := allowed[path]
		if !known && strings.HasPrefix(path, "Server/Licenses/") {
			name := strings.ToLower(entry.Name())
			known, directory = name != "auth.enc" && name != "auth.key" && !privateDepotImportName(name), entry.IsDir()
		}
		if !known || directory != entry.IsDir() || !directory && !entry.Type().IsRegular() {
			return fmt.Errorf("only clean publisher files are allowed in the Hytale shared depot (unexpected path %q)", path)
		}
		return nil
	}); err != nil {
		return err
	}
	for _, path := range hytaleSharedDepotProfile().RequiredFiles {
		if err := verifyHytaleZipHeader(root, path); err != nil {
			return err
		}
	}
	return nil
}

func verifyHytaleZipHeader(root *os.Root, path string) error {
	file, err := root.Open(path)
	if err != nil {
		return err
	}
	defer func() { _ = file.Close() }()

	var magic [4]byte
	if _, err := io.ReadFull(file, magic[:]); err != nil || magic != [4]byte{'P', 'K', 3, 4} {
		return fmt.Errorf("the Hytale runtime archive %q must be a non-empty ZIP", path)
	}
	return nil
}

// Verify the archive metadata only on import. Heartbeats and activation check
// the sealed cache layout without opening the full asset catalogue again.
func verifyHytaleDepotImport(root *os.Root) error {
	if err := verifyHytaleSharedDepot(root); err != nil {
		return err
	}
	for _, path := range hytaleSharedDepotProfile().RequiredFiles {
		if err := inspectHytaleArchive(root, path); err != nil {
			return fmt.Errorf("invalid Hytale archive %q: %w", path, err)
		}
	}
	return nil
}

func inspectHytaleArchive(root *os.Root, path string) error {
	file, err := root.Open(path)
	if err != nil {
		return err
	}
	defer func() { _ = file.Close() }()

	info, err := file.Stat()
	if err != nil {
		return err
	}
	// Bound the declared ZIP directory before archive/zip uses the record
	// count to allocate a File list. Bound its actual reads independently.
	if err := checkHytaleZipMetadata(file, info.Size()); err != nil {
		return err
	}
	metadata := &hytaleZipMetadataReader{ReaderAt: file, remaining: hytaleZipDirectoryLimit + (256 << 10)}
	archive, err := zip.NewReader(metadata, info.Size())
	if err != nil {
		return err
	}
	if len(archive.File) == 0 || len(archive.File) > hytaleZipEntryLimit {
		return errors.New("the ZIP must contain a bounded, non-empty directory")
	}
	if path == "Server/HytaleServer.jar" {
		return checkHytaleJarManifest(archive)
	}
	return nil
}

type hytaleZipMetadataReader struct {
	io.ReaderAt
	remaining int
}

func (r *hytaleZipMetadataReader) ReadAt(buf []byte, offset int64) (int, error) {
	if len(buf) > r.remaining {
		return 0, errors.New("the ZIP metadata exceeds the import limit")
	}
	n, err := r.ReaderAt.ReadAt(buf, offset)
	r.remaining -= n
	return n, err
}

func checkHytaleZipMetadata(file io.ReaderAt, size int64) error {
	const directoryEndSize = 22
	tail := make([]byte, min(size, directoryEndSize+65535))
	if _, err := file.ReadAt(tail, size-int64(len(tail))); err != nil {
		return err
	}
	for index := len(tail) - directoryEndSize; index >= 0; index-- {
		end := tail[index:]
		if !bytes.HasPrefix(end, []byte("PK\x05\x06")) {
			continue
		}
		if int(binary.LittleEndian.Uint16(end[20:])) != len(end)-directoryEndSize {
			return errors.New("invalid ZIP comment length")
		}
		if binary.LittleEndian.Uint32(end[4:]) != 0 || binary.LittleEndian.Uint16(end[8:]) != binary.LittleEndian.Uint16(end[10:]) {
			return errors.New("multi-disk ZIP archives are unsupported")
		}
		entries := uint64(binary.LittleEndian.Uint16(end[10:]))
		length := uint64(binary.LittleEndian.Uint32(end[12:]))
		if entries == 65535 || length == 65535 || binary.LittleEndian.Uint32(end[16:]) == 0xffffffff {
			zip64Entries, zip64Length, err := hytaleZip64Directory(file, size-int64(len(tail))+int64(index))
			switch {
			case err == nil:
				entries, length = zip64Entries, zip64Length
			case errors.Is(err, os.ErrNotExist) && binary.LittleEndian.Uint32(end[16:]) != 0xffffffff:
			default:
				return err
			}
		}
		if entries == 0 || entries > hytaleZipEntryLimit || length > hytaleZipDirectoryLimit {
			return errors.New("the ZIP directory is empty or exceeds the import limits")
		}
		return nil
	}
	return errors.New("missing ZIP directory ending")
}

func hytaleZip64Directory(file io.ReaderAt, directoryEnd int64) (entries, size uint64, err error) {
	const locatorSize = 20
	var locator [locatorSize]byte
	var footer [56]byte
	if directoryEnd < locatorSize {
		return 0, 0, os.ErrNotExist
	}
	if _, err := file.ReadAt(locator[:], directoryEnd-locatorSize); err != nil {
		return 0, 0, err
	}
	if !bytes.HasPrefix(locator[:], []byte("PK\x06\x07")) {
		return 0, 0, os.ErrNotExist
	}
	footerOffset := binary.LittleEndian.Uint64(locator[8:])
	if binary.LittleEndian.Uint32(locator[4:]) != 0 ||
		binary.LittleEndian.Uint32(locator[16:]) != 1 || footerOffset > uint64(directoryEnd-locatorSize) {
		return 0, 0, errors.New("invalid ZIP64 directory locator")
	}
	if _, err := file.ReadAt(footer[:], int64(footerOffset)); err != nil {
		return 0, 0, err
	}
	entries = binary.LittleEndian.Uint64(footer[32:])
	size = binary.LittleEndian.Uint64(footer[40:])
	if !bytes.HasPrefix(footer[:], []byte("PK\x06\x06")) || binary.LittleEndian.Uint64(footer[16:]) != 0 ||
		binary.LittleEndian.Uint64(footer[24:]) != entries {
		return 0, 0, errors.New("invalid ZIP64 directory ending")
	}
	return entries, size, nil
}

func checkHytaleJarManifest(archive *zip.Reader) error {
	manifest, err := archive.Open("META-INF/MANIFEST.MF")
	if err != nil {
		return err
	}
	defer func() { _ = manifest.Close() }()
	data, err := io.ReadAll(io.LimitReader(manifest, hytaleManifestLimit+1))
	if err != nil {
		return err
	}
	if len(data) > hytaleManifestLimit {
		return errors.New("the JAR manifest exceeds the import limit")
	}
	for line := range strings.SplitSeq(string(data), "\n") {
		if strings.TrimSpace(line) == "" {
			break
		}
		name, found := strings.CutPrefix(line, "Main-Class:")
		if found && strings.TrimSpace(name) != "" {
			return nil
		}
	}
	return errors.New("missing Main-Class in the JAR manifest")
}
