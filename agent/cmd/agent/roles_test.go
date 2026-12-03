package main

import (
	"path/filepath"
	"slices"
	"testing"
)

func TestClassifyGameDepotDirectoriesReportsNestedProbeRejections(t *testing.T) {
	pool := filepath.Join(t.TempDir(), "pool")
	ordinary := filepath.Join(pool, "ordinary")
	nested := filepath.Join(ordinary, "reflink")
	separator := string(filepath.Separator)
	paths := []string{pool, ordinary, "relative", ordinary + separator, nested, pool + separator + "."}
	var probed []string
	verified, rejected := classifyGameDepotDirectories(paths, func(path string) bool {
		probed = append(probed, path)
		return path != ordinary
	})
	if !slices.Equal(probed, []string{pool, ordinary, nested}) {
		t.Fatalf("probed %v", probed)
	}
	if !slices.Equal(verified, []string{pool, nested}) || !slices.Equal(rejected, []string{ordinary}) {
		t.Fatalf("verified %v, rejected %v", verified, rejected)
	}
}
