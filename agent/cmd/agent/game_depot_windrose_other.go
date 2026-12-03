//go:build !linux

package main

import "errors"

func windroseSharedDepotRuntimeAvailable() bool {
	return false
}

func ensureWindroseSharedConfig(_ string, payload map[string]any) error {
	if usesWindroseSharedConfig(payload) {
		return errors.New("the native Windrose shared depot requires Linux")
	}
	if usesWindroseWineConfig(payload) {
		return errors.New("the Windrose Wine server requires Linux")
	}
	return nil
}

func applyWindroseSharedRuntimeConfig(instanceDir string, payload map[string]any, _ []configOverrideFile) error {
	return ensureWindroseSharedConfig(instanceDir, payload)
}
