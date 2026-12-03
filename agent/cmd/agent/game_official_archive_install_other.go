//go:build !linux

package main

import (
	"errors"

	"easywi/agent/internal/jobs"
)

var errStandaloneArchivePlatform = errors.New("standalone publisher archives require a Linux agent")

func installedStandaloneOfficialArchive(_, _ string) (officialGameArchive, error) {
	return officialGameArchive{}, errStandaloneArchivePlatform
}

func stageStandaloneOfficialArchive(_ jobs.Job, _, _ string, _, _ int, _ JobLogSender) (officialGameArchive, string, error) {
	return officialGameArchive{}, "", errStandaloneArchivePlatform
}

func activateStandaloneOfficialArchive(_, _, _, _ string, _, _ int) (func(bool), error) {
	return nil, errStandaloneArchivePlatform
}
