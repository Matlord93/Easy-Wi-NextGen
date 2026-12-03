//go:build linux

package main

import (
	"archive/tar"
	"archive/zip"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"os/exec"
	"path"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"
)

const (
	factorioArchiveDownload  = "https://factorio.com/get-download/"
	factorioArchiveVersions  = "https://factorio.com/api/latest-releases"
	factorioArchiveChecksums = "https://factorio.com/download/sha256sums/"
	terrariaArchiveDownload  = "https://terraria.org/api/download/pc-dedicated-server/terraria-server-"
	terrariaArchiveVersion   = "https://terraria.wiki.gg/api.php?action=expandtemplates&prop=wikitext&text=%7B%7Bv%7D%7D&format=json&formatversion=2"
	maxArchiveDownload       = 256 << 20
	maxArchiveEntry          = 384 << 20
	maxArchiveUnpacked       = 1024 << 20
	maxArchiveEntries        = 25000
)

var (
	factorioVersionPattern = regexp.MustCompile(`^[1-9][0-9]{0,2}\.(0|[1-9][0-9]{0,2})\.(0|[1-9][0-9]{0,2})$`)
	terrariaVersionPattern = regexp.MustCompile(`^[1-9][0-9]{0,2}(\.(0|[1-9][0-9]{0,2})){2,3}$`)
	terrariaArchiveID      = regexp.MustCompile(`^[1-9][0-9]{2,11}$`)
)

func queryOfficialArchive(ctx context.Context, source string) (officialGameArchive, error) {
	switch source {
	case "factorio":
		return queryFactorioArchive(ctx)
	case "terraria":
		data, err := publisherArchiveMetadata(ctx, terrariaArchiveVersion, 16<<10)
		if err != nil {
			return officialGameArchive{}, err
		}
		return parseTerrariaArchive(data)
	default:
		return officialGameArchive{}, errors.New("unknown official gameserver archive")
	}
}

func queryFactorioArchive(ctx context.Context) (officialGameArchive, error) {
	data, err := publisherArchiveMetadata(ctx, factorioArchiveVersions, 16<<10)
	if err != nil {
		return officialGameArchive{}, err
	}
	var versions struct {
		Stable struct {
			Headless string `json:"headless"`
		} `json:"stable"`
	}
	if err := json.Unmarshal(data, &versions); err != nil {
		return officialGameArchive{}, fmt.Errorf("decode Factorio versions: %w", err)
	}
	version := versions.Stable.Headless
	if !factorioVersionPattern.MatchString(version) {
		return officialGameArchive{}, errors.New("invalid stable Factorio headless version")
	}
	checksums, err := publisherArchiveMetadata(ctx, factorioArchiveChecksums, 4<<20)
	if err != nil {
		return officialGameArchive{}, err
	}
	return parseFactorioArchive(version, string(checksums))
}

func parseFactorioArchive(version, checksums string) (officialGameArchive, error) {
	if !factorioVersionPattern.MatchString(version) {
		return officialGameArchive{}, errors.New("invalid stable Factorio headless version")
	}
	name := factorioArchiveFilename(version)
	var checksum string
	for line := range strings.SplitSeq(checksums, "\n") {
		fields := strings.Fields(line)
		if len(fields) != 2 || fields[1] != name {
			continue
		}
		if checksum != "" || !validPublisherSHA256(fields[0]) {
			return officialGameArchive{}, errors.New("invalid published Factorio headless checksum")
		}
		checksum = strings.ToLower(fields[0])
	}
	if checksum == "" {
		return officialGameArchive{}, errors.New("published Factorio headless checksum is missing")
	}
	// Each numeric version component has its own three-digit range. Unlike
	// deleting dots this keeps releases such as 2.11.3 and 2.1.13 distinct.
	parts := strings.Split(version, ".")
	major, _ := strconv.Atoi(parts[0])
	minor, _ := strconv.Atoi(parts[1])
	patch, _ := strconv.Atoi(parts[2])
	return officialGameArchive{
		ID:       strconv.Itoa(major*1000000 + minor*1000 + patch),
		Version:  version,
		URL:      factorioArchiveDownload + version + "/headless/linux64",
		Checksum: checksum,
	}, nil
}

func factorioArchiveFilename(version string) string {
	return "factorio-headless_linux_" + version + ".tar.xz"
}

func parseTerrariaArchive(data []byte) (officialGameArchive, error) {
	var release struct {
		ExpandTemplates struct {
			WikiText string `json:"wikitext"`
		} `json:"expandtemplates"`
	}
	if err := json.Unmarshal(data, &release); err != nil {
		return officialGameArchive{}, fmt.Errorf("decode Terraria version metadata: %w", err)
	}
	version := strings.TrimSpace(release.ExpandTemplates.WikiText)
	if !terrariaVersionPattern.MatchString(version) {
		return officialGameArchive{}, errors.New("invalid stable Terraria version")
	}
	id := strings.ReplaceAll(version, ".", "")
	return officialGameArchive{ID: id, Version: version, URL: terrariaArchiveDownload + id + ".zip"}, nil
}

func publisherArchiveMetadata(ctx context.Context, address string, limit int64) ([]byte, error) {
	client := &http.Client{Timeout: 25 * time.Second, CheckRedirect: rejectPublisherArchiveRedirect}
	response, err := openPublisherArchiveResponse(ctx, client, address)
	if err != nil {
		return nil, err
	}
	defer func() { _ = response.Body.Close() }()
	data, err := io.ReadAll(io.LimitReader(response.Body, limit+1))
	if err != nil {
		return nil, err
	}
	if int64(len(data)) > limit {
		return nil, errors.New("published game metadata is too large")
	}
	return data, nil
}

func rejectPublisherArchiveRedirect(_ *http.Request, _ []*http.Request) error {
	return errors.New("unexpected gameserver publisher redirect")
}

func openPublisherArchiveResponse(ctx context.Context, client *http.Client, address string) (*http.Response, error) {
	request, err := http.NewRequestWithContext(ctx, http.MethodGet, address, nil)
	if err != nil {
		return nil, err
	}
	request.Header.Set("User-Agent", "Easy-Wi gameserver package installer")
	response, err := client.Do(request)
	if err != nil {
		// In particular, do not log Factorio's signed CDN query string.
		var urlErr *url.Error
		if errors.As(err, &urlErr) {
			err = urlErr.Err
		}
		return nil, err
	}
	if response.StatusCode != http.StatusOK {
		_ = response.Body.Close()
		return nil, fmt.Errorf("gameserver publisher returned HTTP %d", response.StatusCode)
	}
	return response, nil
}

func publisherArchiveClient(source string, build officialGameArchive) (*http.Client, error) {
	client := &http.Client{Timeout: 15 * time.Minute, CheckRedirect: rejectPublisherArchiveRedirect}
	switch source {
	case "factorio":
		buildID, err := strconv.Atoi(build.ID)
		if err != nil || buildID < 1000000 || buildID > 999999999 || strconv.Itoa(buildID) != build.ID || !validPublisherSHA256(build.Checksum) {
			return nil, errors.New("invalid pinned Factorio build")
		}
		version := fmt.Sprintf("%d.%d.%d", buildID/1000000, buildID/1000%1000, buildID%1000)
		if build.URL != factorioArchiveDownload+version+"/headless/linux64" {
			return nil, errors.New("unexpected Factorio release URL")
		}
		client.CheckRedirect = func(request *http.Request, via []*http.Request) error {
			target := request.URL
			if len(via) != 1 || target.Scheme != "https" || target.Host != "dl.factorio.com" || target.User != nil ||
				!strings.HasPrefix(target.Path, "/releases/") || path.Base(target.Path) != factorioArchiveFilename(version) {
				return errors.New("unexpected Factorio download redirect")
			}
			request.Header.Del("Referer")
			return nil
		}
	case "terraria":
		if !terrariaArchiveID.MatchString(build.ID) || build.URL != terrariaArchiveDownload+build.ID+".zip" || build.Checksum != "" {
			return nil, errors.New("invalid pinned Terraria build")
		}
	default:
		return nil, errors.New("unknown official gameserver archive")
	}
	return client, nil
}

func validPublisherSHA256(value string) bool {
	if len(value) != 2*sha256.Size {
		return false
	}
	_, err := hex.DecodeString(value)
	return err == nil
}

func installOfficialArchive(ctx context.Context, source string, build officialGameArchive, directory string) error {
	client, err := publisherArchiveClient(source, build)
	if err != nil {
		return err
	}
	download, err := os.CreateTemp(filepath.Dir(directory), ".official-game-download-")
	if err != nil {
		return err
	}
	defer func() {
		_ = download.Close()
		_ = os.Remove(download.Name())
	}()
	if err := downloadPublisherArchive(ctx, client, build, download); err != nil {
		return err
	}
	root, err := os.OpenRoot(directory)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()
	switch source {
	case "factorio":
		if err := unpackFactorioArchive(ctx, download.Name(), root); err != nil {
			return err
		}
		if err := writeFactorioArchiveConfigSeed(root); err != nil {
			return err
		}
		return writePublisherArchiveEntry(root, factorioArchiveLauncher, 0o755, int64(len(factorioArchiveStart)), strings.NewReader(factorioArchiveStart))
	case "terraria":
		if err := unpackTerrariaArchive(download, root, build.ID); err != nil {
			return err
		}
		return writePublisherArchiveEntry(root, terrariaArchiveLauncher, 0o755, int64(len(terrariaArchiveStart)), strings.NewReader(terrariaArchiveStart))
	default:
		return errors.New("unknown official gameserver archive")
	}
}

func downloadPublisherArchive(ctx context.Context, client *http.Client, build officialGameArchive, file *os.File) error {
	response, err := openPublisherArchiveResponse(ctx, client, build.URL)
	if err != nil {
		return err
	}
	defer func() { _ = response.Body.Close() }()
	if response.ContentLength > maxArchiveDownload {
		return errors.New("publisher archive exceeds the download size limit")
	}
	digest := sha256.New()
	n, err := io.Copy(io.MultiWriter(file, digest), io.LimitReader(response.Body, maxArchiveDownload+1))
	if err != nil {
		return err
	}
	if n == 0 || n > maxArchiveDownload {
		return errors.New("invalid publisher archive download size")
	}
	if build.Checksum != "" && !strings.EqualFold(hex.EncodeToString(digest.Sum(nil)), build.Checksum) {
		return errors.New("publisher archive checksum does not match the published release")
	}
	return nil
}

func unpackFactorioArchive(ctx context.Context, archive string, root *os.Root) error {
	cmd := exec.CommandContext(ctx, "xz", "--decompress", "--stdout", "--memlimit-decompress=256MiB", "--", archive)
	output, err := cmd.StdoutPipe()
	if err != nil {
		return err
	}
	if err := cmd.Start(); err != nil {
		return fmt.Errorf("start Factorio archive decoder: %w", err)
	}
	err = extractFactorioTar(tar.NewReader(output), root)
	if err == nil {
		// Read past tar's end markers so xz verifies the final integrity check
		// and compressed stream is complete, with bounded trailing padding.
		const maxPadding = 128 << 10
		var padding int64
		padding, err = io.Copy(io.Discard, io.LimitReader(output, maxPadding+1))
		if padding > maxPadding {
			err = errors.New("the Factorio tar contains excess trailing data")
		}
	}
	if err != nil {
		_ = cmd.Process.Kill()
	}
	waitErr := cmd.Wait()
	if err != nil {
		return err
	}
	if waitErr != nil {
		return fmt.Errorf("decompress Factorio archive: %w", waitErr)
	}
	return nil
}

func extractFactorioTar(reader *tar.Reader, root *os.Root) error {
	var size int64
	for count := 0; count <= maxArchiveEntries; count++ {
		header, err := reader.Next()
		if err == io.EOF {
			return nil
		}
		if err != nil {
			return err
		}
		name, ok := publisherArchivePath(header.Name, "factorio")
		if !ok {
			return errors.New("unsafe path in Factorio archive")
		}
		switch header.Typeflag {
		case tar.TypeDir:
			if name != "" {
				if err := root.MkdirAll(name, 0o755); err != nil {
					return err
				}
			}
		case tar.TypeReg:
			if name == "" || header.Size < 0 || header.Size > maxArchiveEntry || header.Size > maxArchiveUnpacked-size {
				return errors.New("the Factorio archive file exceeds unpacking limits")
			}
			size += header.Size
			if err := writePublisherArchiveEntry(root, name, os.FileMode(header.Mode), header.Size, reader); err != nil {
				return err
			}
		default:
			return errors.New("the Factorio archive contains a link or special file")
		}
	}
	return errors.New("the Factorio archive contains too many entries")
}

func writeFactorioArchiveConfigSeed(root *os.Root) error {
	const vendorPath = "data/server-settings.example.json"
	example, err := root.Open(vendorPath)
	if err != nil {
		return err
	}
	defer func() { _ = example.Close() }()
	const maxConfigSize = 1 << 20
	data, err := io.ReadAll(io.LimitReader(example, maxConfigSize+1))
	if err != nil {
		return err
	}
	if len(data) > maxConfigSize {
		return errors.New("published Factorio settings example is too large")
	}
	config, err := prepareFactorioArchiveConfigSeed(data)
	if err != nil {
		return err
	}
	return writePublisherArchiveEntry(root, factorioArchiveConfigSeed, 0o644, int64(len(config)), bytes.NewReader(config))
}

func prepareFactorioArchiveConfigSeed(data []byte) ([]byte, error) {
	var settings map[string]json.RawMessage
	if err := json.Unmarshal(data, &settings); err != nil {
		return nil, fmt.Errorf("read published Factorio settings example: %w", err)
	}
	var visibility map[string]json.RawMessage
	if err := json.Unmarshal(settings["visibility"], &visibility); err != nil || visibility == nil {
		return nil, errors.New("published Factorio settings example has invalid visibility options")
	}
	visibility["public"] = json.RawMessage("false")
	encodedVisibility, err := json.Marshal(visibility)
	if err != nil {
		return nil, err
	}
	settings["visibility"] = encodedVisibility
	settings["name"] = json.RawMessage(`"Easy-Wi Factorio"`)
	settings["description"] = json.RawMessage(`""`)
	settings["tags"] = json.RawMessage("[]")
	settings["max_players"] = json.RawMessage("0")
	return json.Marshal(settings)
}

func unpackTerrariaArchive(file *os.File, root *os.Root, version string) error {
	info, err := file.Stat()
	if err != nil {
		return err
	}
	archive, err := zip.NewReader(file, info.Size())
	if err != nil {
		return err
	}
	if len(archive.File) > maxArchiveEntries {
		return errors.New("the Terraria archive contains too many entries")
	}
	var size uint64
	for _, entry := range archive.File {
		name, ok := publisherArchivePath(entry.Name, version)
		if !ok {
			return errors.New("unsafe path in Terraria archive")
		}
		name, linux := strings.CutPrefix(name, "Linux/")
		if !linux {
			continue
		}
		mode := entry.Mode()
		if mode.IsDir() {
			if err := root.MkdirAll(name, 0o755); err != nil {
				return err
			}
			continue
		}
		if !mode.IsRegular() || entry.UncompressedSize64 > maxArchiveEntry || entry.UncompressedSize64 > maxArchiveUnpacked-size {
			return errors.New("the Terraria archive contains an invalid Linux file")
		}
		size += entry.UncompressedSize64
		if err := writeTerrariaArchiveEntry(root, entry, name, mode); err != nil {
			return err
		}
	}
	return nil
}

func writeTerrariaArchiveEntry(root *os.Root, entry *zip.File, name string, mode os.FileMode) error {
	contents, err := entry.Open()
	if err != nil {
		return err
	}
	defer func() { _ = contents.Close() }()
	if name == terrariaArchiveExecutable {
		mode |= 0o100
	}
	return writePublisherArchiveEntry(root, name, mode, int64(entry.UncompressedSize64), contents)
}

func publisherArchivePath(name, prefix string) (string, bool) {
	name = strings.TrimSuffix(name, "/")
	if len(name) > 1024 || strings.ContainsAny(name, "\\\x00") || strings.Count(name, "/") > 40 ||
		!filepath.IsLocal(name) || path.Clean(name) != name {
		return "", false
	}
	if name == prefix {
		return "", true
	}
	return strings.CutPrefix(name, prefix+"/")
}

func writePublisherArchiveEntry(root *os.Root, name string, mode os.FileMode, size int64, source io.Reader) error {
	if err := root.MkdirAll(filepath.Dir(name), 0o755); err != nil {
		return err
	}
	target, err := root.OpenFile(name, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o644|mode.Perm()&0o111)
	if err != nil {
		return err
	}
	n, err := io.Copy(target, io.LimitReader(source, size+1))
	closeErr := target.Close()
	if err != nil {
		return err
	}
	if n != size {
		return errors.New("publisher archive entry size does not match its header")
	}
	return closeErr
}
