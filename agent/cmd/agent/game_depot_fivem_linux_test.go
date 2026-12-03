//go:build linux

package main

import (
	"archive/tar"
	"bytes"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

const fiveMTestURL = "https://cfx-downloads.akamaized.net/prod/01a23105-a67f-78e3-9b08-b9484342f464/fx.tar.xz"

func TestGameDepotFiveMParsesOnlyTheOfficialRecommendedLinuxArtifact(t *testing.T) {
	tests := []struct {
		name string
		url  string
		id   string
		ok   bool
	}{
		{"recommended release", fiveMTestURL, "38435", true},
		{"other origin", "https://example.test/fx.tar.xz", "38435", false},
		{"alternate path", "https://cfx-downloads.akamaized.net/prod/other/fx.tar.xz", "38435", false},
		{"invalid build", fiveMTestURL, "38435-beta", false},
	}
	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			page := fmt.Sprintf(`<script id="__NEXT_DATA__" type="application/json">
{"props":{"pageProps":{"legacy":{"recommended":{
"linux":[{"displayName":"fx.tar.xz","downloadURL":%q,"subtitle":"build %s"}],
"windows":[{"displayName":"server.7z","downloadURL":"https://example.test/server.7z","subtitle":"build 39500"}]
},"latest":{"linux":[{"displayName":"fx.tar.xz","downloadURL":%q,"subtitle":"build 38900"}]}}}}}
</script>`, tt.url, tt.id, fiveMTestURL)
			build, err := parseFiveMArtifactPage([]byte(page))
			if (err == nil) != tt.ok {
				t.Fatalf("unexpected artifact result %+v, %v", build, err)
			}
			if tt.ok && (build.URL != tt.url || build.ID != tt.id) {
				t.Fatalf("wrong artifact: %+v", build)
			}
		})
	}
}

func TestLegacyFiveMSeparateDownloadKeepsCustomCommandsAndTheCurrentRuntimeOnFailure(t *testing.T) {
	fiveM := map[string]any{"game_key": "fivem"}
	for _, command := range []string{"./custom-fivem-install", legacyFiveMArchiveCommand + " && ./custom-step"} {
		result, err := resolveLegacyFiveMArchiveCommand(fiveM, command, "rendered custom command")
		if err != nil || result != "rendered custom command" {
			t.Fatalf("operator command changed: %q, %v", result, err)
		}
	}
	shared := map[string]any{"game_key": "fivem", "game_depot_cache": map[string]any{"require_reflink": true}}
	if result, err := resolveLegacyFiveMArchiveCommand(shared, legacyFiveMArchiveCommand, "shared command"); err != nil || result != "shared command" {
		t.Fatalf("shared command changed: %q, %v", result, err)
	}
	if _, err := buildLegacyFiveMArchiveCommand(officialGameArchive{ID: "38435", URL: "https://example.test/fx.tar.xz"}); err == nil {
		t.Fatal("accepted an unofficial archive")
	}
	installer, err := buildLegacyFiveMArchiveCommand(officialGameArchive{ID: "38435", URL: fiveMTestURL})
	if err != nil || !strings.Contains(installer, fiveMTestURL) {
		t.Fatalf("missing validated download: %q, %v", installer, err)
	}
	bin := t.TempDir()
	for command, script := range map[string]string{
		"curl": "#!/bin/sh\nset -eu\nwhile [ \"$1\" != --output ]; do shift; done\nprintf x > \"$2\"\nexit 23\n",
		"tar":  "#!/bin/sh\nprintf 'should not execute' > run.sh\n",
	} {
		if err := os.WriteFile(filepath.Join(bin, command), []byte(script), 0o700); err != nil {
			t.Fatal(err)
		}
	}
	dir := filepath.Join(t.TempDir(), "Customer's FiveM installation")
	writeCS2BuildFixture(t, dir, "run.sh", "customer runtime")
	command := exec.CommandContext(t.Context(), "/bin/sh", "-c", buildSniperInstallShellCommand(dir, installer, "", ""))
	command.Env = append(os.Environ(), "PATH="+bin+":"+os.Getenv("PATH"))
	if output, err := command.CombinedOutput(); err == nil {
		t.Fatalf("failed download reported success: %s", output)
	}
	if data, err := os.ReadFile(filepath.Join(dir, "run.sh")); err != nil || string(data) != "customer runtime" {
		t.Fatalf("failed download replaced the existing runtime: %q, %v", data, err)
	}
	if temporary, err := filepath.Glob(filepath.Join(dir, ".easywi-fivem.*")); err != nil || len(temporary) != 0 {
		t.Fatalf("failed download left temporary files: %v, %v", temporary, err)
	}
}

func TestGameDepotFiveMExtractsLibraryAliasesAsLocalRegularFiles(t *testing.T) {
	files := []fiveMTestArchiveEntry{
		{path: "run.sh", content: "#!/bin/bash\n", mode: 0o777},
		{path: "alpine/opt/cfx-server/FXServer", content: "binary", mode: 0o755},
		{path: "alpine/usr/glibc-compat/lib/ld.so", content: "loader", mode: 0o755},
		{path: "alpine/lib/absolute.so", link: "/usr/glibc-compat/lib/ld.so"},
		{path: "alpine/usr/lib/relative.so", link: "../../lib/libssl.so.1.1"},
		{path: "alpine/lib/libssl.so.1.1", content: "ssl", mode: 0o644},
		{path: "alpine/bin/busybox", content: "busybox", mode: 0o755},
		{path: "alpine/bin/ls", link: "/bin/busybox"},
	}
	dir := t.TempDir()
	if err := extractFiveMTar(fiveMTestTar(t, files), dir); err != nil {
		t.Fatal(err)
	}
	for name, want := range map[string]string{
		"run.sh": "#!/bin/bash\n", "alpine/lib/absolute.so": "loader", "alpine/usr/lib/relative.so": "ssl",
	} {
		file := filepath.Join(dir, name)
		info, err := os.Lstat(file)
		if err != nil || !info.Mode().IsRegular() || info.Mode().Perm()&0o077 != 0 {
			t.Fatalf("%s is not a private regular file: %v, %v", name, info, err)
		}
		got, err := os.ReadFile(file)
		if err != nil || string(got) != want {
			t.Fatalf("%s has unexpected contents: %q, %v", name, got, err)
		}
	}
	if _, err := os.Lstat(filepath.Join(dir, "alpine", "bin")); !os.IsNotExist(err) {
		t.Fatalf("unrelated Alpine commands were unpacked: %v", err)
	}
}

func TestGameDepotFiveMRejectsEscapingArchiveEntries(t *testing.T) {
	for _, entry := range []fiveMTestArchiveEntry{
		{path: "../../server.cfg", content: "escape"},
		{path: "alpine/lib/outside.so", link: "/etc/passwd"},
		{path: "alpine/lib/outside.so", link: "../../../../etc/passwd"},
		{path: "alpine/lib/missing.so", link: "missing-target.so"},
	} {
		if err := extractFiveMTar(fiveMTestTar(t, []fiveMTestArchiveEntry{entry}), t.TempDir()); err == nil {
			t.Errorf("accepted archive entry %+v", entry)
		}
	}
}

func TestGameDepotFiveMInitialConfigIsPrivateAndRefreshPreservesLicense(t *testing.T) {
	dir := t.TempDir()
	payload := map[string]any{
		"game_key":              "fivem",
		"five_m_managed_config": "true",
		"env_vars": []any{
			map[string]any{"key": "MAX_PLAYERS", "value": "32"},
		},
		"port_reservations": []any{
			map[string]any{"role": "game_udp", "port": 30123},
			map[string]any{"role": "game_tcp", "port": 30123},
		},
	}
	if err := ensureFiveMConfig(dir, payload); err != nil {
		t.Fatal(err)
	}
	config := filepath.Join(dir, fiveMConfigName)
	info, err := os.Stat(config)
	if err != nil || info.Mode().Perm() != 0o600 {
		t.Fatalf("private config not created: %v, %v", info, err)
	}
	initial, err := os.ReadFile(config)
	if err != nil {
		t.Fatal(err)
	}
	const endpoints = "endpoint_add_tcp \"0.0.0.0:30123\"\nendpoint_add_udp \"0.0.0.0:30123\"\n"
	for _, line := range []string{endpoints, "sv_maxclients 32\n", "set sv_licenseKey \"\"\n"} {
		if !strings.Contains(string(initial), line) {
			t.Errorf("initial configuration missing %q", line)
		}
	}

	const instanceConfig = "set sv_licenseKey \"test-license\"\nensure example-resource\n"
	if err := os.WriteFile(config, []byte("endpoint_add_udp \"0.0.0.0:9999\"\n"+instanceConfig), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := ensureFiveMConfig(dir, payload); err != nil {
		t.Fatal(err)
	}
	current, err := os.ReadFile(config)
	if err != nil || string(current) != endpoints+instanceConfig {
		t.Fatalf("reserved ports or instance config changed: %q, %v", current, err)
	}
}

type fiveMTestArchiveEntry struct {
	path, content, link string
	mode                int64
}

func fiveMTestTar(t *testing.T, entries []fiveMTestArchiveEntry) *bytes.Buffer {
	t.Helper()
	buffer := &bytes.Buffer{}
	writer := tar.NewWriter(buffer)
	for _, entry := range entries {
		header := &tar.Header{Name: entry.path, Mode: entry.mode, Size: int64(len(entry.content)), Typeflag: tar.TypeReg}
		if entry.link != "" {
			header.Typeflag, header.Linkname = tar.TypeSymlink, entry.link
		}
		if err := writer.WriteHeader(header); err != nil {
			t.Fatal(err)
		}
		if _, err := writer.Write([]byte(entry.content)); err != nil {
			t.Fatal(err)
		}
	}
	if err := writer.Close(); err != nil {
		t.Fatal(err)
	}
	return buffer
}
