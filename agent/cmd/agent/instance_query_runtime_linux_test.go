//go:build linux

package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"easywi/agent/internal/jobs"
)

func TestGameserverRuntimeFromUnit(t *testing.T) {
	for _, test := range []struct {
		name   string
		unit   string
		status string
	}{
		{"not installed", "LoadState=not-found\nActiveState=inactive\n", ""},
		{"stopped", "LoadState=loaded\nActiveState=inactive\nSubState=dead\n", "offline"},
		{"failed", "LoadState=loaded\nActiveState=failed\nSubState=failed\n", "crashed"},
		{"auto-restart", "LoadState=loaded\nActiveState=activating\nSubState=auto-restart\n", "starting"},
		{"active unit without process", "LoadState=loaded\nActiveState=active\nMainPID=0\n", ""},
		{"running", "LoadState=loaded\nActiveState=active\nMainPID=123\n", "running"},
	} {
		t.Run(test.name, func(t *testing.T) {
			if status := gameserverRuntimeFromUnit(test.unit, "", ""); status != test.status {
				t.Fatalf("got runtime status %q, want %q", status, test.status)
			}
		})
	}
}

func TestSourceLANConfigurationRequiresCurrentUnitAndLaunch(t *testing.T) {
	instanceDir := t.TempDir()
	configPath := filepath.Join(instanceDir, "server.cfg")
	if err := os.WriteFile(configPath, []byte("sv_lan 1\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	launch := func(started time.Time) string {
		return "LoadState=loaded\nActiveState=active\nMainPID=123\nWorkingDirectory=" + instanceDir +
			"\nExecMainStartTimestamp=" + started.UTC().Format("Mon 2006-01-02 15:04:05.000000 MST") + "\n"
	}
	if status := gameserverRuntimeFromUnit(launch(time.Now().Add(time.Second)), instanceDir, "server.cfg"); status != "lan" {
		t.Fatalf("launch after setting sv_lan gave %q, want lan", status)
	}
	if status := gameserverRuntimeFromUnit(launch(time.Now().Add(-time.Second)), instanceDir, "server.cfg"); status != "running" {
		t.Fatalf("config edited after launch gave %q, want running", status)
	}
	backdated := time.Now().Add(-5 * time.Second)
	if err := os.Chtimes(configPath, backdated, backdated); err != nil {
		t.Fatal(err)
	}
	if status := gameserverRuntimeFromUnit(launch(time.Now().Add(-time.Second)), instanceDir, "server.cfg"); status != "running" {
		t.Fatalf("config changed after launch with old mtime gave %q, want running", status)
	}
	if status := gameserverRuntimeFromUnit(launch(time.Now().Add(time.Second)), filepath.Dir(instanceDir), filepath.Base(instanceDir)+"/server.cfg"); status != "running" {
		t.Fatalf("mismatched working directory gave %q, want running", status)
	}
	outDir := t.TempDir()
	outCfg := filepath.Join(outDir, "server.cfg")
	if err := os.WriteFile(outCfg, []byte("sv_lan 1\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.Mkdir(filepath.Join(instanceDir, "cfg"), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(outCfg, filepath.Join(instanceDir, "cfg", "server.cfg")); err != nil {
		t.Fatal(err)
	}
	if status := gameserverRuntimeFromUnit(launch(time.Now().Add(time.Second)), instanceDir, "cfg/server.cfg"); status != "running" {
		t.Fatalf("outside config symlink gave %q, want running", status)
	}
}

func TestParseSourceLANConfiguration(t *testing.T) {
	for _, test := range []struct {
		name    string
		config  string
		enabled bool
	}{
		{"enabled", "\uFEFFsv_lan 0\nSV_LAN \"1\" // setting\r\n", true},
		{"disabled", "sv_lan 1; sv_lan 0", false},
		{"comment", "// sv_lan 1", false},
		{"different command", `say "message; sv_lan 1; example"`, false},
		{"URL", `hostname "http://example.test"; sv_lan 1`, true},
		{"unknown override", "sv_lan 1\nexec custom.cfg", false},
		{"explicit override", "exec custom.cfg\nsv_lan 1", true},
	} {
		t.Run(test.name, func(t *testing.T) {
			if enabled := sourceLANEnabled(test.config); enabled != test.enabled {
				t.Fatalf("got LAN enabled %t, want %t", enabled, test.enabled)
			}
		})
	}
}

func TestInstanceStatusProbeSkipsNetworkForUnavailableUnitsAndSupportsRuntimeOnly(t *testing.T) {
	commandsDir := t.TempDir()
	const systemctl = `#!/bin/sh
for last do :; done
[ "$last" = gs-42.service ] || exit 1
echo "probe" >> "$EASYWI_TEST_RUNTIME_PROBES"
printf 'LoadState=loaded\nActiveState=%s\nMainPID=123\n' "$EASYWI_TEST_RUNTIME_STATE"
`
	if err := os.WriteFile(filepath.Join(commandsDir, "systemctl"), []byte(systemctl), 0o700); err != nil {
		t.Fatal(err)
	}
	probes := filepath.Join(commandsDir, "probes")
	t.Setenv("PATH", commandsDir)
	t.Setenv("EASYWI_TEST_RUNTIME_PROBES", probes)
	t.Setenv("EASYWI_TEST_RUNTIME_STATE", "failed")

	job := jobs.Job{ID: "query", Payload: map[string]any{
		"instance_id": 42, "query_type": "a2s", "host": "127.0.0.1", "query_port": "99999", "network_mode": "host",
	}}
	result, _ := handleInstanceQueryCheck(job)
	if result.Output["status"] != "offline" || result.Output["runtime_status"] != "" || result.Output["message"] == "" {
		t.Fatalf("legacy query gave %v", result.Output)
	}
	job.Payload["runtime_status_check"] = true
	result, _ = handleInstanceQueryCheck(job)
	if result.Output["status"] != "offline" || result.Output["runtime_status"] != "crashed" || result.Output["message"] != "" {
		t.Fatalf("network query with runtime status gave %v", result.Output)
	}
	t.Setenv("EASYWI_TEST_RUNTIME_STATE", "inactive")
	result, _ = handleInstanceQueryCheck(job)
	if result.Output["status"] != "offline" || result.Output["runtime_status"] != "offline" || result.Output["message"] != "" {
		t.Fatalf("network query with inactive unit gave %v", result.Output)
	}
	t.Setenv("EASYWI_TEST_RUNTIME_STATE", "activating")
	result, _ = handleInstanceQueryCheck(job)
	if result.Output["status"] != "starting" || result.Output["runtime_status"] != "starting" || result.Output["message"] != "" {
		t.Fatalf("network query with starting unit gave %v", result.Output)
	}
	t.Setenv("EASYWI_TEST_RUNTIME_STATE", "active")
	result, _ = handleInstanceQueryCheck(job)
	if result.Output["status"] != "offline" || result.Output["runtime_status"] != "running" || result.Output["message"] == "" {
		t.Fatalf("network query with running unit gave %v", result.Output)
	}
	t.Setenv("EASYWI_TEST_RUNTIME_STATE", "failed")
	job.Payload = map[string]any{"instance_id": "42", "query_type": "none", "runtime_status_check": true}
	result, _ = handleInstanceQueryCheck(job)
	if result.Status != "success" || result.Output["status"] != "unknown" || result.Output["runtime_status"] != "crashed" {
		t.Fatalf("runtime-only query gave %v", result)
	}
	count, err := os.ReadFile(probes)
	if err != nil || strings.Count(string(count), "probe\n") != 5 {
		t.Fatalf("got %q runtime probes, want five, error: %v", count, err)
	}
}
