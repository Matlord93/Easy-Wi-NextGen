//go:build !linux

package main

func probeGameserverRuntime(_ map[string]any) string {
	return ""
}
