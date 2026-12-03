//go:build !linux

package main

import (
	"errors"

	"easywi/agent/internal/jobs"
)

func handleGameStorageDiagnostics(job jobs.Job, _ []string) (jobs.Result, func() error) {
	return failureResult(job.ID, errors.New("gameserver storage diagnostics require a Linux agent"))
}
