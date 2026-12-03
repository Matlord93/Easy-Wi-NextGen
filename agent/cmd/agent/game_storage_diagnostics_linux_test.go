//go:build linux

package main

import (
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"easywi/agent/internal/jobs"
)

func TestGameStorageDiagnosticDirectoriesExposeOnlyNormalizedConfiguredPaths(t *testing.T) {
	t.Setenv("EASYWI_INSTANCE_BASE_DIR", "/srv/games")
	got := gameStorageDiagnosticDirectories([]string{
		"/srv/games/", "/srv//dedicated", "/srv/../etc", "relative", "/srv/\nsecret",
	})
	if !slices.Equal(got, []string{"/srv/games", "/srv/dedicated"}) {
		t.Fatalf("configured directories: %v", got)
	}
}

func TestGameStorageMountUsesTheSelectedMountID(t *testing.T) {
	const mounts = `26 21 8:1 / / rw - ext4 /dev/vda1 rw
27 26 0:33 / /srv rw - btrfs /dev/vdb rw
28 27 8:17 / /srv/ordinary\040pool rw - ext4 /dev/vdc1 rw
29 28 0:33 /reflink /srv/ordinary\040pool/bind rw - btrfs /dev/vdb rw
30 28 0:33 /another /srv/ordinary\040pool/bind rw - btrfs /dev/vdb rw
`
	path := "/srv/ordinary pool/bind/instance"
	identified, ok := findGameStorageMount(strings.NewReader(mounts), path, "29", true, "0:33")
	if !ok || identified.point != "/srv/ordinary pool/bind" || identified.source != "/dev/vdb" || identified.filesystem != "btrfs" {
		t.Fatalf("found the wrong selected mount: %+v, %t", identified, ok)
	}
	if _, ok := findGameStorageMount(strings.NewReader(mounts), path, "", false, "0:33"); ok {
		t.Fatal("stacked mountpoints require a known mount ID")
	}
	fallback, ok := findGameStorageMount(strings.NewReader(mounts), "/srv/ordinary pool/pending", "", false, "8:17")
	if !ok || fallback.filesystem != "ext4" || fallback.source != "/dev/vdc1" {
		t.Fatalf("device and path fallback selected %+v, %t", fallback, ok)
	}
	if _, ok := findGameStorageMount(strings.NewReader(mounts), "/srv-not-a-child", "27", true, "0:33"); ok {
		t.Fatal("a nearby mountpoint is not an ancestor of the selected path")
	}
}

func TestGameStorageDiagnosticsPreservesExistingFiles(t *testing.T) {
	pool := t.TempDir()
	data := filepath.Join(pool, "customer.dat")
	if err := os.WriteFile(data, []byte("keep"), 0o600); err != nil {
		t.Fatal(err)
	}
	job := jobs.Job{
		ID: "storage-test", Type: "gameserver.storage.diagnostics",
		Payload: map[string]any{"path": pool},
	}
	result, after := handleJob(job, nil, []string{pool})
	if after != nil || result.Status != "success" || result.Output["path"] != pool ||
		result.Output["filesystem"] == "" || result.Output["kernel"] == "" || result.Output["mount_point"] == "" {
		t.Fatalf("unexpected diagnostics result: %+v", result)
	}
	if result.Output["probe_reason"] == "path_traversal_untrusted" {
		if result.Output["reflink"] != probeNotTested || result.Output["atomic_exchange"] != probeNotTested {
			t.Fatalf("the storage tests ran through an unsafe ancestor: %+v", result)
		}
	} else {
		if result.Output["reflink"] == probeNotTested || result.Output["atomic_exchange"] == probeNotTested {
			t.Fatalf("storage tests did not run: %+v", result)
		}
		if (result.Output["probe_reason"] == "ok") != probeSharedGameDepot(pool) {
			t.Fatalf("diagnostic diverges from production eligibility: %v", result.Output)
		}
	}
	if contents, err := os.ReadFile(data); err != nil || string(contents) != "keep" {
		t.Fatalf("existing file changed: %q, %v", contents, err)
	}
	if files, err := os.ReadDir(pool); err != nil || len(files) != 1 {
		t.Fatalf("diagnostic left scratch entries: %v, %v", files, err)
	}
}

func TestGameStorageDiagnosticsRejectsPathsOutsideLocalConfiguration(t *testing.T) {
	pool := t.TempDir()
	child := filepath.Join(pool, "subdirectory")
	if err := os.Mkdir(child, 0o700); err != nil {
		t.Fatal(err)
	}
	job := jobs.Job{ID: "child", Payload: map[string]any{"path": child}}
	result, _ := handleGameStorageDiagnostics(job, []string{pool})
	if result.Status != "failed" || result.Output["error_code"] != "path_not_configured" {
		t.Fatalf("unconfigured diagnostic should fail: %+v", result)
	}
	if err := os.Chmod(child, 0o777); err != nil {
		t.Fatal(err)
	}
	result, _ = handleGameStorageDiagnostics(job, []string{child})
	if result.Status != "success" || result.Output["probe_reason"] != "path_traversal_untrusted" ||
		result.Output["reflink"] != probeNotTested || result.Output["atomic_exchange"] != probeNotTested {
		t.Fatalf("unsafe configured pool must remain untouched: %+v", result)
	}
	files, err := os.ReadDir(child)
	if err != nil || len(files) != 0 {
		t.Fatalf("unsafe configured pool changed: %v, %v", files, err)
	}
}

func TestGameStorageProbeWillNotTraverseConfiguredSymlink(t *testing.T) {
	path := filepath.Join(t.TempDir(), "alias")
	if err := os.Symlink("/", path); err != nil {
		t.Fatal(err)
	}
	job := jobs.Job{ID: "alias", Payload: map[string]any{"path": path}}
	result, _ := handleGameStorageDiagnostics(job, []string{path})
	if result.Status != "success" || result.Output["resolved_path"] != "/" || result.Output["mount_point"] == "" ||
		result.Output["probe_reason"] != "path_traversal_untrusted" || result.Output["reflink"] != probeNotTested {
		t.Fatalf("the alias should show its mount without running the probe: %+v", result)
	}
}
