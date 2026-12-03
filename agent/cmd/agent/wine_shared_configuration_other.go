//go:build !linux

package main

func ensureEnshroudedWineConfig(_ string, _ map[string]any) error {
	return nil
}

func ensureVRisingWineConfig(_ string, _ map[string]any) error {
	return nil
}
