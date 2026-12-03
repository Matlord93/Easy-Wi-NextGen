//go:build !linux

package main

import "errors"

func ensureBohemiaSharedConfig(_ string, payload map[string]any) error {
	if payloadValue(payload, "bohemia_shared_config") == "true" {
		return errors.New("shared Bohemia gameservers need a Linux agent")
	}
	return nil
}
