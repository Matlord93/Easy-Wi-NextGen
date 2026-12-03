//go:build !linux

package main

func resolveLegacyFiveMArchiveCommand(_ map[string]any, _ string, rendered string) (string, error) {
	return rendered, nil
}
