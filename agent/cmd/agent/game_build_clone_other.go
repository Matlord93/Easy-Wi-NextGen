//go:build !linux

package main

import (
	"os"
	"runtime"
)

func isPrivateGameBuildDestination(info os.FileInfo) bool {
	// Windows reports synthetic Unix mode bits. The caller must provide a
	// private parent through the instance directory's NTFS permissions.
	if runtime.GOOS == "windows" {
		return true
	}
	return info.Mode().Perm()&0o022 == 0
}

func tryGameBuildReflink(_, _ *os.File) (bool, error) {
	return false, nil
}
