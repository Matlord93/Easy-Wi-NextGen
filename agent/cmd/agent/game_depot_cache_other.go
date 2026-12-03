//go:build !linux

package main

import (
	"errors"

	"easywi/agent/internal/jobs"
)

func gameDepotCacheSupported() bool { return false }

func advertiseGameDepotReflink(_ string) bool { return false }

func installFromGameDepotCache(job jobs.Job, _ string, _ string, _, _ int, _ JobLogSender) (gameDepotCacheResult, error) {
	if gameDepotRequiresReflink(job.Payload) {
		return gameDepotCacheResult{}, errors.New("shared gameserver storage requires a compatible Linux agent")
	}
	return gameDepotCacheResult{}, nil
}

func recordInstallGameDepotReceipt(_ jobs.Job, _, _ string, _ gameDepotCacheResult) error {
	return nil
}

func forgetGameDepotReceipt(_, _ string) {}

func handleGameDepotRefresh(job jobs.Job, _ JobLogSender) (jobs.Result, func() error) {
	return failureResult(job.ID, errors.New("shared gameserver build refresh requires Linux"))
}

func applyGameDepotUpdate(job jobs.Job, _ string, prepareRestart func() error, _ JobLogSender) (gameDepotCacheResult, error) {
	if gameDepotRequiresReflink(job.Payload) {
		return gameDepotCacheResult{}, errors.New("shared gameserver updates require a compatible Linux agent")
	}
	if prepareRestart != nil {
		return gameDepotCacheResult{}, prepareRestart()
	}
	return gameDepotCacheResult{}, nil
}

func gameDepotRuntimeStatus(_ jobs.Job, _ string) string { return "" }

func adoptSatisfactorySharedStopPolicy(_ jobs.Job, _, _, _ string) error { return nil }

func recoverGameDepotBeforeStart(_ jobs.Job, _ string) error { return nil }
