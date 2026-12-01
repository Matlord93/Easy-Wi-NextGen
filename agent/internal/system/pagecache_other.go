//go:build !linux

package system

import (
	"os"
	"time"
)

func releaseFileFromPageCache(file *os.File) {
	_ = file
}

// ReleaseInstalledFilesFromPageCache uses Linux file-cache advice when available.
func ReleaseInstalledFilesFromPageCache(_, _ string, _ time.Time) {}
