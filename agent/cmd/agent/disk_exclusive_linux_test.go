//go:build linux

package main

import (
	"path/filepath"
	"testing"
	"unsafe"

	"easywi/agent/internal/jobs"
)

func TestExclusiveDiskFiemapLayout(t *testing.T) {
	if header, extent := unsafe.Offsetof(diskFiemap{}.extent), unsafe.Sizeof(diskFiemapExtent{}); header != 32 || extent != 56 {
		t.Fatalf("unexpected FIEMAP layout: header=%d extent=%d", header, extent)
	}
}

func TestExclusiveDiskUsageCountsOnlyMappedPrivateFileData(t *testing.T) {
	var usage exclusiveDiskUsage
	for _, extent := range []diskFiemapExtent{
		{length: 16 << 20, flags: diskExtentShared},
		{length: 16 << 10},
		{length: 4 << 10, flags: diskExtentInline},
		{length: 8 << 10, flags: diskExtentDelayed | diskExtentUnknown},
	} {
		if err := usage.add(extent); err != nil {
			t.Fatal(err)
		}
	}
	if !usage.shared || usage.bytes != 16<<10 {
		t.Fatalf("unexpected extent usage: %+v", usage)
	}
	if err := usage.add(diskFiemapExtent{length: 4 << 10, flags: diskExtentUnknown}); err == nil {
		t.Fatal("an indeterminate extent must not produce an exclusive measurement")
	}
}

func TestInstanceDiskScanKeepsLogicalValueWhenExclusiveMeasurementIsUnavailable(t *testing.T) {
	base := t.TempDir()
	job := jobs.Job{
		ID: "disk-usage-unavailable",
		Payload: map[string]any{
			"base_dir": filepath.Dir(base), "instance_dir": base, "disk_usage_mode": "reflink",
		},
	}
	result, _ := handleInstanceDiskScan(job)
	if result.Status != "success" || result.Output["used_bytes"] == "" || result.Output["disk_usage_mode"] != "reflink" {
		t.Fatalf("unexpected result with unavailable exclusive bytes: %+v", result)
	}
	if _, measured := result.Output["exclusive_bytes"]; measured {
		t.Fatalf("missing instance identity must not produce an exclusive measurement: %+v", result)
	}
}
