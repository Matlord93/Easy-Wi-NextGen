//go:build !linux

package main

import (
	"os"

	"easywi/agent/internal/jobs"
)

func recordInstanceExclusiveDiskUsage(_ jobs.Job, _ string, _ os.FileInfo, _ map[string]string) {
}
