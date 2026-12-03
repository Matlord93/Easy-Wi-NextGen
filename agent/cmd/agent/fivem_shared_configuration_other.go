//go:build !linux

package main

func ensureFiveMConfig(_ string, _ map[string]any) error {
	return nil
}
