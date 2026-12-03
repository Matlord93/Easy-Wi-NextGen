package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const steamTestPublicBranch = `"depots" { "branches" { "beta" { "buildid" "111" } "public" { "buildid" "7234512" } } }`

func TestSteamPublicDepotBuildUsesExactAppAndBranch(t *testing.T) {
	const output = `Connecting anonymously to Steam Public...OK
Waiting for client config...OK
AppID : 731, change number : 100/0
"731"
{
    "nested" { "730" { "depots" { "branches" { "public" { "buildid" "9" } } } } }
}
AppID : 730, change number : 101/0
Steam> "730"
{
    // Ignore "buildid" and structure inside comments or strings.
    "common" { "description" "escaped \"quote\" and \\ slash { }" "buildid" "1" }
    ` + steamTestPublicBranch + `
}
Unloading Steam API...OK`
	actual, err := steamPublicDepotBuild("\x1b[32m"+strings.ReplaceAll(output, "\n", "\r\n")+"\x1b[0m", "730")
	if err != nil || actual != "7234512" {
		t.Fatalf("expected the public build for Steam app 730, got %q (%v)", actual, err)
	}
}

func TestSteamPublicDepotBuildRejectsUnusableMetadata(t *testing.T) {
	tests := map[string]string{
		"other app":      `"731" { ` + steamTestPublicBranch + ` }`,
		"missing public": `"730" { "depots" { "branches" { "beta" { "buildid" "1" } } } }`,
		"wrong nesting":  `"730" { "somewhere" { ` + steamTestPublicBranch + ` } }`,
		"truncated":      `"730" { ` + steamTestPublicBranch,
		"ambiguous app":  `"730" { ` + steamTestPublicBranch + ` }` + "\n" + `"730" { ` + steamTestPublicBranch + ` }`,
		"duplicate field": `"730" { "depots" { "branches" { "public" {
            "buildid" "123" "buildid" "456"
        } } } }`,
		"invalid ID":  `"730" { "depots" { "branches" { "public" { "buildid" "build123" } } } }`,
		"deep object": `"730" { ` + strings.Repeat(`"nested" {`, steamKVMaxDepth+1),
	}
	for name, output := range tests {
		t.Run(name, func(t *testing.T) {
			if build, err := steamPublicDepotBuild(output, "730"); err == nil || build != "" {
				t.Fatalf("expected an unusable Steam response, got %q (%v)", build, err)
			}
		})
	}
	if _, err := steamPublicDepotBuild(strings.Repeat("a", steamAppInfoLimit+1), "730"); err == nil {
		t.Fatal("oversized response accepted")
	}
}

func TestSteamInstalledDepotBuildValidatesManifest(t *testing.T) {
	root := t.TempDir()
	dir := filepath.Join(root, "steamapps")
	if err := os.Mkdir(dir, 0o750); err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(dir, "appmanifest_730.acf")
	const manifest = `"AppState"
{
    "appid" "730"
    "name" "Server \"test\""
    "buildid" "7234512"
    "InstalledDepots" { "730" { "manifest" "123" "buildid" "9" } }
}
`
	if err := os.WriteFile(path, []byte("\xef\xbb\xbf"+manifest), 0o600); err != nil {
		t.Fatal(err)
	}
	if build, err := steamInstalledDepotBuild(root, "730"); err != nil || build != "7234512" {
		t.Fatalf("expected installed build ID, got %q (%v)", build, err)
	}
	for name, text := range map[string]string{
		"wrong manifest app": strings.Replace(manifest, `"appid" "730"`, `"appid" "731"`, 1),
		"missing build ID":   strings.Replace(manifest, `"buildid" "7234512"`, "", 1),
		"zero build ID":      strings.Replace(manifest, "7234512", "0", 1),
		"another root":       manifest + `"AppState" {}`,
		"oversized manifest": strings.Repeat("a", steamManifestLimit+1),
	} {
		t.Run(name, func(t *testing.T) {
			if err := os.WriteFile(path, []byte(text), 0o600); err != nil {
				t.Fatal(err)
			}
			if build, err := steamInstalledDepotBuild(root, "730"); err == nil || build != "" {
				t.Fatalf("expected an invalid Steam manifest, got %q (%v)", build, err)
			}
		})
	}
	if _, err := steamInstalledDepotBuild(root, "../730"); err == nil {
		t.Fatal("invalid app ID accepted")
	}
}
