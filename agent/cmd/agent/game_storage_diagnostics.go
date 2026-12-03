package main

import (
	"path/filepath"
	"slices"
	"strings"
	"unicode"
)

func gameStorageDiagnosticDirectories(configured []string) []string {
	paths := make([]string, 0, len(configured)+1)
	for _, path := range append([]string{defaultInstanceBaseDir()}, configured...) {
		normalized, ok := normalizeStorageDiagnosticsPath(path)
		if ok && !slices.Contains(paths, normalized) {
			paths = append(paths, normalized)
		}
	}
	return paths
}

func normalizeStorageDiagnosticsPath(path string) (string, bool) {
	if len(path) > 4096 || !filepath.IsAbs(path) || strings.IndexFunc(path, unicode.IsControl) != -1 {
		return "", false
	}
	for component := range strings.SplitSeq(path, string(filepath.Separator)) {
		if component == "." || component == ".." {
			return "", false
		}
	}
	return filepath.Clean(path), true
}
