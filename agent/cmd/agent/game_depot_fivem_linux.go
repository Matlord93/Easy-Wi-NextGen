//go:build linux

package main

import (
	"archive/tar"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"net/http"
	"os"
	"os/exec"
	"path"
	"path/filepath"
	"regexp"
	"runtime"
	"strings"
	"time"
)

const (
	fiveMDownloadPage      = "https://docs.fivem.net/docs/server-download/?branch=recommended&os=linux&platform=legacy"
	fiveMMaxPageSize       = 4 << 20
	fiveMMaxCompressedSize = 512 << 20
	fiveMMaxExtractedSize  = 1 << 30
	fiveMMaxArchiveEntries = 24_000
)

// Match the exact previously seeded Linux command. Operator scripts and the
// Windows download workflow must retain their own update behavior.
const legacyFiveMArchiveCommand = `cd {{INSTANCE_DIR}} && mkdir -p ./ && curl -sSL https://runtime.fivem.net/artifacts/fivem/build_proot_linux/master/ | grep -oP 'href="[^"]+fx.tar.xz"' | tail -1 | cut -d'"' -f2 | xargs -I {} curl -L -o fx.tar.xz https://runtime.fivem.net/artifacts/fivem/build_proot_linux/master/{} && tar -xf fx.tar.xz && chmod +x run.sh`

func matchesLegacyFiveMArchiveCommand(payload map[string]any, command string) bool {
	return runtime.GOARCH == "amd64" && !gameDepotRequiresReflink(payload) &&
		payloadValue(payload, "game_key", "game_type") == "fivem" && strings.TrimSpace(command) == legacyFiveMArchiveCommand
}

func resolveLegacyFiveMArchiveCommand(payload map[string]any, requested, rendered string) (string, error) {
	if !matchesLegacyFiveMArchiveCommand(payload, requested) {
		return rendered, nil
	}
	build, err := queryFiveMArchive(context.Background())
	if err != nil {
		return "", fmt.Errorf("resolve the recommended FiveM archive: %w", err)
	}
	return buildLegacyFiveMArchiveCommand(build)
}

func buildLegacyFiveMArchiveCommand(build officialGameArchive) (string, error) {
	if !fiveMArchiveURL.MatchString(build.URL) || !depotBuildIDPattern.MatchString(build.ID) {
		return "", errors.New("invalid Cfx artifact")
	}
	// This command still runs as the instance account. Download the entire
	// archive successfully before making any changes to its existing runtime.
	return `( archive=$(mktemp .easywi-fivem.XXXXXXXX) || exit 1
trap 'rm -f -- "$archive"' 0
curl --proto '=https' --fail --silent --show-error --max-time 900 --max-filesize ` + fmt.Sprint(fiveMMaxCompressedSize) + ` --output "$archive" ` + shellEscape(build.URL) + ` &&
tar --extract --xz --no-same-owner --no-same-permissions --file "$archive" &&
chmod u+x -- run.sh )`, nil
}

// Cfx also invokes the launcher from inside FXServer. Quote its path and
// preserve the original arguments so installations with spaces work there.
const fiveMRunner = `#!/bin/sh
set -eu
root=$(dirname -- "$(readlink -f -- "$0")")
runtime="$root/alpine/opt/cfx-server"
exec "$runtime/ld-musl-x86_64.so.1" \
    --library-path "$root/alpine/usr/lib/v8:$root/alpine/lib:$root/alpine/usr/lib" -- \
    "$runtime/FXServer" +set citizen_dir "$runtime/citizen/" "$@"
`

var (
	fiveMDownloadData = regexp.MustCompile(`(?s)<script id="__NEXT_DATA__" type="application/json">(.*?)</script>`)
	fiveMArchiveURL   = regexp.MustCompile(`^https://cfx-downloads\.akamaized\.net/prod/[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}/fx\.tar\.xz$`)
)

type fiveMDownload struct {
	DisplayName string `json:"displayName"`
	DownloadURL string `json:"downloadURL"`
	Subtitle    string `json:"subtitle"`
}

func queryFiveMArchive(ctx context.Context) (officialGameArchive, error) {
	ctx, cancel := context.WithTimeout(ctx, 40*time.Second)
	defer cancel()
	response, err := getFiveMArtifact(ctx, fiveMDownloadPage)
	if err != nil {
		return officialGameArchive{}, err
	}
	defer func() { _ = response.Body.Close() }()
	data, err := io.ReadAll(io.LimitReader(response.Body, fiveMMaxPageSize+1))
	if err != nil {
		return officialGameArchive{}, err
	}
	if len(data) > fiveMMaxPageSize {
		return officialGameArchive{}, errors.New("the Cfx download page exceeded the size limit")
	}
	return parseFiveMArtifactPage(data)
}

func parseFiveMArtifactPage(data []byte) (officialGameArchive, error) {
	matches := fiveMDownloadData.FindAllSubmatch(data, 2)
	if len(matches) != 1 {
		return officialGameArchive{}, errors.New("the Cfx download page did not include one artifact list")
	}
	var release struct {
		Props struct {
			PageProps struct {
				Legacy struct {
					Recommended struct {
						Linux []fiveMDownload `json:"linux"`
					} `json:"recommended"`
				} `json:"legacy"`
			} `json:"pageProps"`
		} `json:"props"`
	}
	if err := json.Unmarshal(matches[0][1], &release); err != nil {
		return officialGameArchive{}, fmt.Errorf("decode Cfx artifact list: %w", err)
	}
	candidates := release.Props.PageProps.Legacy.Recommended.Linux
	if len(candidates) != 1 {
		return officialGameArchive{}, errors.New("the Cfx did not publish one recommended Linux artifact")
	}
	candidate := candidates[0]
	id, ok := strings.CutPrefix(candidate.Subtitle, "build ")
	if !ok || !depotBuildIDPattern.MatchString(id) || candidate.DisplayName != "fx.tar.xz" || !fiveMArchiveURL.MatchString(candidate.DownloadURL) {
		return officialGameArchive{}, errors.New("the Cfx returned an invalid recommended Linux artifact")
	}
	return officialGameArchive{ID: id, URL: candidate.DownloadURL}, nil
}

func getFiveMArtifact(ctx context.Context, address string) (*http.Response, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, address, nil)
	if err != nil {
		return nil, err
	}
	client := http.Client{CheckRedirect: func(*http.Request, []*http.Request) error {
		return http.ErrUseLastResponse
	}}
	response, err := client.Do(req)
	if err != nil {
		return nil, err
	}
	if response.StatusCode != http.StatusOK {
		_ = response.Body.Close()
		return nil, fmt.Errorf("the Cfx artifact request failed with HTTP %d", response.StatusCode)
	}
	return response, nil
}

func installFiveMArchive(ctx context.Context, build officialGameArchive, directory string) error {
	if !fiveMArchiveURL.MatchString(build.URL) || !depotBuildIDPattern.MatchString(build.ID) {
		return errors.New("invalid Cfx artifact")
	}
	ctx, cancel := context.WithTimeout(ctx, 15*time.Minute)
	defer cancel()
	response, err := getFiveMArtifact(ctx, build.URL)
	if err != nil {
		return err
	}
	defer func() { _ = response.Body.Close() }()
	if response.ContentLength > fiveMMaxCompressedSize {
		return errors.New("the Cfx artifact exceeds the download size limit")
	}
	compressed := &io.LimitedReader{R: response.Body, N: fiveMMaxCompressedSize + 1}
	xz := exec.CommandContext(ctx, "xz", "--decompress", "--stdout", "--memlimit-decompress=256MiB")
	xz.Stdin = compressed
	output, err := xz.StdoutPipe()
	if err != nil {
		return err
	}
	defer func() { _ = output.Close() }()
	if err := xz.Start(); err != nil {
		return fmt.Errorf("the Cfx artifact decompression requires xz: %w", err)
	}
	decompressed := &io.LimitedReader{R: output, N: fiveMMaxExtractedSize + 1}
	extractErr := extractFiveMTar(decompressed, directory)
	if extractErr == nil {
		_, extractErr = io.Copy(io.Discard, decompressed)
	}
	if extractErr != nil || decompressed.N == 0 {
		_ = xz.Process.Kill()
		_ = response.Body.Close()
	}
	waitErr := xz.Wait()
	if decompressed.N == 0 || compressed.N == 0 {
		return errors.New("the Cfx artifact exceeded the download or extraction limit")
	}
	if extractErr != nil {
		return fmt.Errorf("extract Cfx artifact: %w", extractErr)
	}
	if waitErr != nil {
		return fmt.Errorf("decompress Cfx artifact: %w", waitErr)
	}
	launcher := filepath.Join(directory, "run.sh")
	info, err := os.Lstat(launcher)
	if err != nil || !info.Mode().IsRegular() {
		return errors.New("the Cfx artifact is missing its launcher")
	}
	return writeFileAtomic(launcher, []byte(fiveMRunner), 0o700)
}

// Keep the runtime and library directories used by Cfx's launcher. The rest of
// the bundled Alpine image provides tools used only in its container variant.
func isFiveMRuntimeEntry(name string) bool {
	if name == "run.sh" {
		return true
	}
	for _, directory := range []string{"alpine/opt/cfx-server", "alpine/lib", "alpine/usr/lib", "alpine/usr/glibc-compat/lib"} {
		if name == directory || strings.HasPrefix(name, directory+"/") {
			return true
		}
	}
	return false
}

func extractFiveMTar(input io.Reader, directory string) error {
	root, err := os.OpenRoot(directory)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()
	reader := tar.NewReader(input)
	aliases := make(map[string]string)
	remainingBytes := int64(fiveMMaxExtractedSize)
	for entries := 0; ; entries++ {
		header, err := reader.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return err
		}
		name := strings.TrimSuffix(strings.TrimPrefix(header.Name, "./"), "/")
		if entries >= fiveMMaxArchiveEntries || !fs.ValidPath(name) || name == "." || strings.ContainsAny(name, "\\\x00\r\n") || strings.Count(name, "/") >= 64 {
			return errors.New("invalid Cfx archive path or entry count")
		}
		if !isFiveMRuntimeEntry(name) {
			continue
		}
		switch header.Typeflag {
		case tar.TypeDir:
			if err := root.MkdirAll(name, 0o700); err != nil {
				return err
			}
		case tar.TypeReg:
			remainingBytes -= header.Size
			if remainingBytes < 0 {
				return errors.New("the Cfx runtime exceeds the extraction size limit")
			}
			if err := writeFiveMRuntimeFile(root, name, reader, header.FileInfo().Mode()); err != nil {
				return err
			}
		case tar.TypeSymlink:
			target, err := fiveMArchiveAliasTarget(name, header.Linkname)
			if err != nil {
				return err
			}
			if _, duplicate := aliases[name]; duplicate {
				return fmt.Errorf("duplicate Cfx archive path %q", name)
			}
			aliases[name] = target
		default:
			return fmt.Errorf("unsupported Cfx runtime entry type at %q", name)
		}
	}
	for name, target := range aliases {
		if err := copyFiveMRuntimeAlias(root, name, target, &remainingBytes); err != nil {
			return err
		}
	}
	return nil
}

// Materialize the Alpine library aliases as regular files. In the vendor
// archive, absolute names refer to the Alpine image, never the hosting node.
func fiveMArchiveAliasTarget(name, target string) (string, error) {
	if target == "" || strings.ContainsAny(target, "\\\x00\r\n") {
		return "", fmt.Errorf("invalid Cfx runtime alias at %q", name)
	}
	resolved := path.Join(path.Dir(name), target)
	if strings.HasPrefix(target, "/") {
		resolved = path.Join("alpine", strings.TrimPrefix(target, "/"))
	}
	if !strings.HasPrefix(resolved, "alpine/") || !isFiveMRuntimeEntry(resolved) {
		return "", fmt.Errorf("the Cfx runtime alias points outside the included runtime at %q", name)
	}
	return resolved, nil
}

func copyFiveMRuntimeAlias(root *os.Root, name, target string, remainingBytes *int64) error {
	file, err := root.Open(target)
	if err != nil {
		return fmt.Errorf("open Cfx runtime alias target %q: %w", target, err)
	}
	defer func() { _ = file.Close() }()
	info, err := file.Stat()
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() {
		return fmt.Errorf("the Cfx runtime alias target %q must be a regular file", target)
	}
	*remainingBytes -= info.Size()
	if *remainingBytes < 0 {
		return errors.New("the Cfx runtime exceeds the extraction size limit")
	}
	return writeFiveMRuntimeFile(root, name, file, info.Mode())
}

func writeFiveMRuntimeFile(root *os.Root, name string, reader io.Reader, sourceMode fs.FileMode) error {
	if err := root.MkdirAll(path.Dir(name), 0o700); err != nil {
		return err
	}
	mode := fs.FileMode(0o600)
	if sourceMode&0o111 != 0 {
		mode |= 0o100
	}
	file, err := root.OpenFile(name, os.O_WRONLY|os.O_CREATE|os.O_EXCL, mode)
	if err != nil {
		return err
	}
	_, copyErr := io.Copy(file, reader)
	return errors.Join(copyErr, file.Close())
}
