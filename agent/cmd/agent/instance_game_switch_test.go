//go:build linux

package main

import (
	"bufio"
	"crypto/sha256"
	"errors"
	"maps"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"

	"easywi/agent/internal/jobs"
)

func TestGameSwitchResolvesProfilesAndRejectsOtherPaths(t *testing.T) {
	payload, original, profile := gameSwitchTestPayload(t)
	plan, err := resolveGameSwitchPlan(payload)
	if err != nil || plan.source != original || plan.target != profile || plan.service != "gs-7" {
		t.Fatalf("unexpected profile switch plan %+v: %v", plan, err)
	}
	if err := os.MkdirAll(profile, 0o750); err != nil {
		t.Fatal(err)
	}
	back := maps.Clone(payload)
	back["source_install_path"] = profile
	back["source_template_id"] = "2"
	initialProfile := filepath.Join(original, gameserverProfilesDirectory, "1")
	back["install_path"] = initialProfile
	back["template_id"] = 1
	if plan, err := resolveGameSwitchPlan(back); err != nil || plan.source != profile || plan.target != initialProfile {
		t.Fatalf("unexpected return switch plan %+v: %v", plan, err)
	}

	for _, test := range []struct{ key, value string }{
		{"source_install_path", filepath.Join(original, "other")},
		{"source_template_id", "2"},
		{"install_path", filepath.Join(filepath.Dir(profile), "3")},
		{"install_path", filepath.Join(original, "games", "2")},
		{"install_path", original},
		{"game_switch_root", filepath.Dir(original)},
		{"game_switch_original_template_id", "0"},
		{"service_name", "gs-8"},
		{"customer_id", "6"},
		{"install_path", profile + "/"},
	} {
		bad := maps.Clone(payload)
		bad[test.key] = test.value
		if _, err := resolveGameSwitchPlan(bad); err == nil {
			t.Fatalf("allowed unsafe %s %q", test.key, test.value)
		}
	}
	if err := os.Rename(filepath.Dir(profile), filepath.Join(original, ".moved-games")); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(filepath.Join(original, ".moved-games"), filepath.Dir(profile)); err != nil {
		t.Fatal(err)
	}
	if _, err := resolveGameSwitchPlan(payload); err == nil {
		t.Fatal("allowed a symbolic link in the managed profile path")
	}
}

func TestGameSwitchBlocksPowerWhilePreparingAndPreservesOldDataOnFailure(t *testing.T) {
	payload, original, profile := gameSwitchTestPayload(t)
	worldPath := filepath.Join(original, "world")
	if err := os.WriteFile(worldPath, []byte("original world"), 0o600); err != nil {
		t.Fatal(err)
	}
	job := jobs.Job{ID: "game-switch", Type: gameSwitchJobType, Payload: payload}
	if err := os.MkdirAll(profile, 0o750); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(profile, "stale download"), []byte("obsolete"), 0o600); err != nil {
		t.Fatal(err)
	}
	for _, jobType := range []string{gameSwitchJobType, "sniper.install", "sniper.update", "sniper.rollback"} {
		candidate := jobs.Job{Type: jobType, Payload: payload}
		if instance, mode, stream := resolveJobScheduling(candidate); instance != "instance:7" || mode != jobLockWrite || stream {
			t.Fatalf("expected exclusive gameserver lock for %s, got %q %d %t", jobType, instance, mode, stream)
		}
	}
	if instance, mode, stream := resolveJobScheduling(jobs.Job{Type: "instance.logs.tail", Payload: payload}); instance != "instance:7" || mode != jobLockRead || !stream {
		t.Fatalf("expected log stream to keep read lock and stream limit, got %q %d %t", instance, mode, stream)
	}
	previousRunner := commandOutputRunner
	t.Cleanup(func() { commandOutputRunner = previousRunner })
	var calls []string
	commandOutputRunner = func(name string, args ...string) (string, error) {
		calls = append(calls, name+" "+args[0])
		return "LoadState=loaded\nWorkingDirectory=" + original + "\nActiveState=active\n", nil
	}
	unconfirmed := job
	unconfirmed.Payload = maps.Clone(job.Payload)
	delete(unconfirmed.Payload, "delete_previous_game")
	if result, _ := handleInstanceGameSwitch(unconfirmed, nil); result.Output["error_code"] != "GAME_SWITCH_CONFIRMATION_REQUIRED" || len(calls) != 0 {
		t.Fatalf("unconfirmed switch touched the service: %+v, %v", result, calls)
	}
	if _, err := os.Stat(filepath.Join(profile, "stale download")); err != nil {
		t.Fatalf("unconfirmed switch touched the target: %v", err)
	}
	result, _ := handleInstanceGameSwitch(job, nil) // Missing install parameters fail before activation.
	if result.Status != "failed" || !reflect.DeepEqual(calls, []string{"systemctl show", "systemctl show"}) {
		t.Fatalf("unexpected calls or result: %v %+v", calls, result)
	}
	if content, err := os.ReadFile(worldPath); err != nil || string(content) != "original world" {
		t.Fatalf("original world changed: %q, %v", content, err)
	}
	if _, err := os.Stat(profile); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("target directory unexpectedly created: %v", err)
	}
	if _, err := os.Stat(filepath.Dir(profile)); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("empty staging directory should not block normal reinstall: %v", err)
	}
}

func TestGameSwitchUnitKeepsTargetStoppedOrRestoresPreviousUnit(t *testing.T) {
	for _, failReload := range []bool{false, true} {
		name := "leaves target stopped"
		if failReload {
			name = "restores and restarts the former game"
		}
		t.Run(name, func(t *testing.T) {
			unit := filepath.Join(t.TempDir(), "gs-7.service")
			if err := os.WriteFile(unit, []byte("old unit"), 0o640); err != nil {
				t.Fatal(err)
			}
			payload, source, target := gameSwitchTestPayload(t)
			plan, err := resolveGameSwitchPlan(payload)
			if err != nil {
				t.Fatal(err)
			}
			if err := os.MkdirAll(target, 0o750); err != nil {
				t.Fatal(err)
			}
			oldWorld := filepath.Join(source, "old world")
			newGame := filepath.Join(target, "installed game")
			foreign := filepath.Join(t.TempDir(), "external file")
			for _, path := range []string{oldWorld, newGame, foreign} {
				if err := os.WriteFile(path, []byte("example data"), 0o600); err != nil {
					t.Fatal(err)
				}
			}
			if err := os.Symlink(foreign, filepath.Join(source, "old link")); err != nil {
				t.Fatal(err)
			}
			result := map[string]string{"install_path": target, "template_id": "2", "version": "1.2.3"}
			previousRunner := commandOutputRunner
			t.Cleanup(func() { commandOutputRunner = previousRunner })
			var calls []string
			reloads := 0
			commandOutputRunner = func(name string, args ...string) (string, error) {
				if name != "systemctl" {
					t.Fatalf("unexpected command %q", name)
				}
				calls = append(calls, args[0])
				switch args[0] {
				case "show":
					if reloads == 1 && !failReload {
						return "LoadState=loaded\nWorkingDirectory=" + target + "\nActiveState=inactive\n", nil
					}
					return "LoadState=loaded\nWorkingDirectory=" + source + "\nActiveState=active\n", nil
				case "stop":
					if _, err := os.Stat(unit + gameSwitchReceiptSuffix); err != nil {
						t.Fatalf("unit was stopped before recording the prepared switch: %v", err)
					}
				case "daemon-reload":
					reloads++
					expected := "new unit"
					if reloads == 2 {
						expected = "old unit"
					}
					if data, err := os.ReadFile(unit); err != nil || string(data) != expected {
						t.Fatalf("unit at reload %d = %q, want %q: %v", reloads, data, expected, err)
					}
					if failReload && reloads == 1 {
						return "", errors.New("new unit rejected")
					}
				}
				return "", nil
			}
			err = activateGameSwitchUnit(unit, "gs-7", source, target, []byte("new unit"), result)
			expected := []string{"show", "stop", "daemon-reload"}
			if failReload {
				expected = append(expected, "daemon-reload", "start")
			} else {
				expected = append(expected, "show")
			}
			if (err != nil) != failReload || !reflect.DeepEqual(calls, expected) {
				t.Fatalf("unexpected activation outcome %v and systemctl calls %v, want %v", err, calls, expected)
			}
			if _, err := os.Stat(oldWorld); err != nil {
				t.Fatalf("old world was removed before recording activation: %v", err)
			}
			recovered, recoveryErr := recoverGameSwitchResult(unit, plan)
			if recoveryErr != nil {
				t.Fatal(recoveryErr)
			}
			if failReload && recovered != nil || !failReload && (recovered["cleanup_state"] != "complete" || recovered["version"] != result["version"]) {
				t.Fatalf("unexpected saved switch result: %+v", recovered)
			}
			for _, path := range []string{newGame, foreign} {
				if _, err := os.Stat(path); err != nil {
					t.Fatalf("cleanup removed protected data at %s: %v", path, err)
				}
			}
			if _, err := os.Stat(oldWorld); (failReload && err != nil) || (!failReload && !errors.Is(err, os.ErrNotExist)) {
				t.Fatalf("old world deletion did not match verified activation: %v", err)
			}
			if !failReload {
				if err := os.WriteFile(oldWorld, []byte("created after completed switch"), 0o600); err != nil {
					t.Fatal(err)
				}
				if result, err := recoverGameSwitchResult(unit, plan); err != nil || result["cleanup_state"] != "complete" {
					t.Fatalf("completed result could not be recovered: %+v, %v", result, err)
				}
				if _, err := os.Stat(oldWorld); err != nil {
					t.Fatalf("recovering a completed switch deleted later files: %v", err)
				}
				if err := os.WriteFile(unit, []byte("another unit"), 0o640); err != nil {
					t.Fatal(err)
				}
				if result, err := recoverGameSwitchResult(unit, plan); err != nil || result != nil {
					t.Fatalf("a changed unit accepted an old receipt: %+v, %v", result, err)
				}
			}
		})
	}
}

func TestGameSwitchResumesPreparedUnitAfterInterruptedReload(t *testing.T) {
	payload, source, target := gameSwitchTestPayload(t)
	plan, err := resolveGameSwitchPlan(payload)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(target, 0o750); err != nil {
		t.Fatal(err)
	}
	oldWorld := filepath.Join(source, "old world")
	newWorld := filepath.Join(target, "fresh game")
	for _, path := range []string{oldWorld, newWorld} {
		if err := os.WriteFile(path, []byte("game data"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	unitPath := filepath.Join(t.TempDir(), "gs-7.service")
	newUnit := []byte("target unit written before daemon-reload")
	if err := os.WriteFile(unitPath, newUnit, 0o640); err != nil {
		t.Fatal(err)
	}
	if err := writeGameSwitchReceipt(unitPath, gameSwitchReceipt{
		Source: source, UnitHash: sha256.Sum256(newUnit), PreviousUnit: []byte("source unit"), PreviousUnitMode: 0o640,
		Output: map[string]string{"install_path": target, "template_id": "2", "build_id": "1234"},
	}); err != nil {
		t.Fatal(err)
	}
	previousRunner := commandOutputRunner
	t.Cleanup(func() { commandOutputRunner = previousRunner })
	activeDirectory := source
	var calls []string
	commandOutputRunner = func(name string, args ...string) (string, error) {
		calls = append(calls, args[0])
		switch args[0] {
		case "show":
			return "LoadState=loaded\nWorkingDirectory=" + activeDirectory + "\nActiveState=inactive\n", nil
		case "daemon-reload":
			activeDirectory = target
		}
		return "", nil
	}
	output, err := recoverGameSwitchResult(unitPath, plan)
	if err != nil || output["cleanup_state"] != "complete" || output["build_id"] != "1234" {
		t.Fatalf("could not resume prepared unit: %+v, %v", output, err)
	}
	if !reflect.DeepEqual(calls, []string{"show", "show", "stop", "daemon-reload", "show"}) {
		t.Fatalf("unexpected resume commands %v", calls)
	}
	if _, err := os.Stat(oldWorld); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("resumed switch did not remove old data: %v", err)
	}
	if _, err := os.Stat(newWorld); err != nil {
		t.Fatalf("resumed switch removed fresh data: %v", err)
	}
}

func TestGameSwitchCleanupRejectsMountedOldEntries(t *testing.T) {
	const mounts = `1 0 8:1 / / rw - ext4 /dev/sda1 rw
2 1 8:2 / /srv/game\040volume/world/mounted rw - ext4 /dev/sda2 rw`
	if err := verifyGameSwitchMountpoints(bufio.NewScanner(strings.NewReader(mounts)), "/srv/game volume/.easywi-games", []string{"/srv/game volume/world"}); err == nil {
		t.Fatal("allowed deleting across a mounted filesystem")
	}
	if err := verifyGameSwitchMountpoints(bufio.NewScanner(strings.NewReader(mounts)), "/srv/game volume/.easywi-games", []string{"/srv/game volume/world-old"}); err != nil {
		t.Fatalf("rejected an unrelated mount: %v", err)
	}
	if err := verifyGameSwitchMountpoints(bufio.NewScanner(strings.NewReader(mounts)), "/srv/game volume/world/mounted", []string{"/srv/game volume/world/mounted/2"}); err == nil {
		t.Fatal("allowed deleting when the entire profile directory is mounted")
	}
}

func TestGameSwitchCleanupRemovesInactiveProfilesAndAllowsReceiptRetry(t *testing.T) {
	payload, original, previous := gameSwitchTestPayload(t)
	next := filepath.Join(original, gameserverProfilesDirectory, "1")
	for _, profile := range []string{previous, next} {
		if err := os.MkdirAll(profile, 0o750); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(profile, "world"), []byte("profile-specific world"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	payload["source_template_id"] = "2"
	payload["source_install_path"] = previous
	payload["template_id"] = "1"
	payload["install_path"] = next
	plan, err := resolveGameSwitchPlan(payload)
	if err != nil {
		t.Fatal(err)
	}
	if err := deleteOldGameSwitchData(plan); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(previous); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("old profile remains: %v", err)
	}
	if _, err := os.Stat(filepath.Join(next, "world")); err != nil {
		t.Fatalf("active destination lost its files: %v", err)
	}
	if _, err := resolveGameSwitchPlan(payload); err != nil {
		t.Fatalf("after missing old profile, receipt validation must still be possible: %v", err)
	}
}

func TestGameSwitchRuntimeWritesOnlyTheActiveProfileLauncher(t *testing.T) {
	payload, original, profile := gameSwitchTestPayload(t)
	if err := os.MkdirAll(profile, 0o750); err != nil {
		t.Fatal(err)
	}
	home := filepath.Dir(original)
	if _, err := writeStartScriptInGameDir(home, original, "exit 17"); err != nil {
		t.Fatal(err)
	}
	payload["start_params"] = "exit 23"
	updates, err := applyInstanceRuntimeOverrides(payload)
	if err != nil || !strings.Contains(updates["start_script_path"], profile) {
		t.Fatalf("runtime override did not use profile launcher: %+v, %v", updates, err)
	}
	for _, path := range []struct{ root, expected string }{{home, "exit 17"}, {profile, "exit 23"}} {
		content, err := os.ReadFile(filepath.Join(path.root, "_easywi", "start.sh"))
		if err != nil || !strings.Contains(string(content), path.expected) {
			t.Fatalf("wrong launcher contents in %s: %q, %v", path.root, content, err)
		}
	}
}

func TestGameserverReinstallRefusesToRemoveSavedGameProfiles(t *testing.T) {
	payload, original, profile := gameSwitchTestPayload(t)
	if err := os.MkdirAll(profile, 0o750); err != nil {
		t.Fatal(err)
	}
	worldPath := filepath.Join(profile, "world")
	if err := os.WriteFile(worldPath, []byte("saved world"), 0o600); err != nil {
		t.Fatal(err)
	}
	payload["install_path"] = original
	payload["cpu_limit"] = "100"
	payload["ram_limit"] = "512"
	payload["disk_limit"] = "2048"
	payload["start_params"] = "exit 0"
	previousRunner := commandOutputRunner
	t.Cleanup(func() { commandOutputRunner = previousRunner })
	commandOutputRunner = func(name string, args ...string) (string, error) {
		t.Fatalf("reinstall touched a live service: %s %v", name, args)
		return "", nil
	}
	result, _ := handleInstanceReinstall(jobs.Job{ID: "reinstall", Payload: payload}, nil)
	if result.Status != "failed" || result.Output["error_code"] != "GAME_PROFILES_PRESENT" {
		t.Fatalf("unexpected reinstall result: %+v", result)
	}
	if data, err := os.ReadFile(worldPath); err != nil || string(data) != "saved world" {
		t.Fatalf("saved world changed: %q, %v", data, err)
	}
}

func gameSwitchTestPayload(t *testing.T) (map[string]any, string, string) {
	t.Helper()
	base := t.TempDir()
	original := filepath.Join(base, "gs57", "original game")
	if err := os.MkdirAll(original, 0o750); err != nil {
		t.Fatal(err)
	}
	profile := filepath.Join(original, gameserverProfilesDirectory, "2")
	return map[string]any{
		"base_dir": base, "customer_id": "5", "instance_id": "7", "template_id": "2",
		"game_switch_original_template_id": "1", "game_switch_root": original, "source_template_id": "1", "source_install_path": original, "install_path": profile,
		"delete_previous_game": true,
	}, original, profile
}
