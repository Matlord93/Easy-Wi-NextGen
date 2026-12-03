//go:build linux

package main

import (
	"context"
	"encoding/base64"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"easywi/agent/internal/jobs"
	"golang.org/x/sys/unix"
)

func TestGameDepotSharedUpdateProfiles(t *testing.T) {
	tests := []struct {
		appID     string
		directory string
		platforms []string
	}{
		{"730", "game/csgo", []string{"linux"}},
		{"740", "csgo", []string{"linux"}},
		{"4020", "garrysmod", []string{"linux"}},
		{"232250", "tf", []string{"linux"}},
		{"232330", "cstrike", []string{"linux"}},
		{"232370", "hl2mp", []string{"linux"}},
		{"222860", "left4dead2", []string{"windows", "linux"}},
		{"222840", "left4dead", []string{"linux"}},
		{"232290", "dod", []string{"linux"}},
		{"258550", "RustDedicated_Data", []string{"linux"}},
		{"2394010", "Pal", []string{"linux"}},
		{"1690800", "FactoryGame", []string{"linux"}},
		{"896660", "valheim_server_Data", []string{"linux"}},
		{"380870", "jre64", []string{"linux"}},
		{"376030", "ShooterGame", []string{"linux"}},
		{"294420", "7DaysToDieServer_Data", []string{"linux"}},
		{"403240", "SquadGame", []string{"linux"}},
		{"443030", "ConanSandbox", []string{"linux"}},
	}
	for _, tt := range tests {
		t.Run(tt.directory, func(t *testing.T) {
			platforms := make([]any, len(tt.platforms))
			for i, platform := range tt.platforms {
				platforms[i] = platform
			}
			recipe, ok := readGameDepotRecipe(gameDepotTestPayload(tt.appID, platforms, true))
			if !ok {
				t.Fatal("canonical shared game depot recipe was rejected")
			}
			profile, supported := recipe.sharedUpdateProfile()
			if !supported || profile.GameDirectory != tt.directory || profile.CS2 != (tt.appID == "730") {
				t.Fatalf("unexpected profile: %+v", profile)
			}
		})
	}
	for _, platforms := range [][]any{{"linux"}, {"linux", "windows"}, {"windows", true}, nil} {
		if _, ok := readGameDepotRecipe(gameDepotTestPayload("222860", platforms, true)); ok {
			t.Fatalf("accepted invalid shared depot order for Left 4 Dead 2: %v", platforms)
		}
	}
	if _, ok := readGameDepotRecipe(gameDepotTestPayload("223350", []any{"linux"}, true)); ok {
		t.Fatal("unsupported game was eligible for shared updates")
	}
}

func TestGameDepotRecipesRequireExplicitSharedStorage(t *testing.T) {
	for _, tt := range []struct {
		name        string
		mode        string
		rawRequired bool
		required    bool
		eligible    bool
	}{
		{name: "old optional recipe", rawRequired: false},
		{name: "legacy explicit Shared", rawRequired: true, required: true, eligible: true},
		{name: "normal Auto", mode: "auto"},
		{name: "Auto with stale Shared recipe", mode: "auto", rawRequired: true},
		{name: "Dedicated with stale Shared recipe", mode: "dedicated", rawRequired: true},
		{name: "Shared with required recipe", mode: "shared", rawRequired: true, required: true, eligible: true},
		{name: "Shared with invalid optional recipe", mode: "shared", required: true},
	} {
		t.Run(tt.name, func(t *testing.T) {
			payload := gameDepotTestPayload("730", []any{"linux"}, tt.rawRequired)
			if tt.mode != "" {
				payload["gameserver_storage_mode"] = tt.mode
			}
			recipe, eligible := readGameDepotRecipe(payload)
			if required := gameDepotRequiresReflink(payload); required != tt.required || eligible != tt.eligible {
				t.Fatalf("required=%t eligible=%t, want required=%t eligible=%t", required, eligible, tt.required, tt.eligible)
			}
			if eligible && !recipe.RequireReflink {
				t.Fatal("eligible recipe did not require a complete Reflink installation")
			}
		})
	}
}

func TestGameDepotRefreshInspectsOnlyASettledReceipt(t *testing.T) {
	pool := t.TempDir()
	instance := filepath.Join(pool, "instance")
	if err := os.Mkdir(instance, 0o700); err != nil {
		t.Fatal(err)
	}
	job := jobs.Job{Type: "sniper.depot.refresh", Payload: gameDepotTestPayload("730", []any{"linux"}, true)}
	if err := recordInstallGameDepotReceipt(job, pool, instance, gameDepotCacheResult{buildID: "123", mode: "reflink"}); err != nil {
		t.Fatal(err)
	}
	cache, err := findGameDepotPool(pool)
	if err != nil {
		t.Fatal(err)
	}
	path, receipt, err := readGameDepotInstallation(cache, pool, instance)
	if err != nil {
		t.Fatal(err)
	}
	checks := 0
	inspect := func(current gameDepotInstallation) error {
		if current.Build != "123" {
			t.Errorf("unexpected current build %q", current.Build)
		}
		checks++
		return nil
	}
	if err := inspectGameDepotRefreshInstance("instance:depot-receipt-test", cache, pool, instance, receipt.Recipe, inspect); err != nil {
		t.Fatal(err)
	}
	receipt.Pending = &gameDepotSwap{Stage: ".swap-interrupted"}
	if err := writeGameDepotReceipt(path, receipt); err != nil {
		t.Fatal(err)
	}
	if err := inspectGameDepotRefreshInstance("instance:depot-receipt-test", cache, pool, instance, receipt.Recipe, inspect); err == nil || !strings.Contains(err.Error(), "interrupted") {
		t.Fatalf("refresh must wait for recovery of an interrupted swap: %v", err)
	}
	if checks != 1 {
		t.Fatalf("expected one inspection of the live build, got %d", checks)
	}
}

func TestGameDepotChecksNativeRuntimeFiles(t *testing.T) {
	tests := []struct {
		app         string
		directory   string
		executables []string
		files       []string
	}{
		{"896660", "valheim_server_Data", []string{"valheim_server.x86_64"}, []string{"UnityPlayer.so", "docker/steamclient.so"}},
		{"380870", "jre64", []string{"start-server.sh", "ProjectZomboid64", "jre64/bin/java"}, []string{"ProjectZomboid64.json", "jre64/lib/server/libjvm.so"}},
		{"376030", "ShooterGame", []string{"ShooterGame/Binaries/Linux/ShooterGameServer"},
			[]string{"ShooterGame/Binaries/Linux/libsteam_api.so", "ShooterGame/Binaries/Linux/libEOSSDK-Linux-Shipping.so", "ShooterGame/Binaries/Linux/steamclient.so"}},
	}
	for _, tt := range tests {
		t.Run(tt.app, func(t *testing.T) {
			dir := t.TempDir()
			recipe := gameDepotRecipe{AppID: tt.app, Platforms: []string{"linux"}, RequireReflink: true}
			if err := os.Mkdir(filepath.Join(dir, tt.directory), 0o700); err != nil {
				t.Fatal(err)
			}
			writeCS2BuildFixture(t, dir, "steamapps/appmanifest_"+tt.app+".acf", `"AppState" { "appid" "`+tt.app+`" "buildid" "123456" }`)
			for _, name := range tt.executables {
				writeCS2BuildFixture(t, dir, name, "synthetic native executable")
				if err := os.Chmod(filepath.Join(dir, name), 0o700); err != nil {
					t.Fatal(err)
				}
			}
			for _, name := range tt.files {
				if err := verifyGameDepot(dir, recipe, "123456"); err == nil {
					t.Fatalf("expected to reject a depot missing %s", name)
				}
				writeCS2BuildFixture(t, dir, name, "synthetic runtime data")
			}
			if err := verifyGameDepot(dir, recipe, "123456"); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestGameDepotSevenDaysRequiresSandboxConfigOnlyInSharedMode(t *testing.T) {
	dir := t.TempDir()
	const build = "123456"
	recipe := gameDepotRecipe{AppID: "294420", Platforms: []string{"linux"}, RequireReflink: true}
	if err := os.Mkdir(filepath.Join(dir, "7DaysToDieServer_Data"), 0o700); err != nil {
		t.Fatal(err)
	}
	writeCS2BuildFixture(t, dir, "steamapps/appmanifest_294420.acf", `"AppState" { "appid" "294420" "buildid" "123456" }`)
	for _, path := range []string{"startserver.sh", "7DaysToDieServer.x86_64"} {
		writeCS2BuildFixture(t, dir, path, "#!/bin/sh\n")
		if err := os.Chmod(filepath.Join(dir, path), 0o700); err != nil {
			t.Fatal(err)
		}
	}
	writeCS2BuildFixture(t, dir, "UnityPlayer.so", "synthetic runtime data")
	writeCS2BuildFixture(t, dir, sevenDaysConfig, `<ServerSettings><property name="GameDifficulty" value="2"/></ServerSettings>`)
	if err := verifyGameDepot(dir, recipe, build); err == nil || !strings.Contains(err.Error(), "SandboxCode") {
		t.Fatalf("shared depot must reject the old config schema: %v", err)
	}
	recipe.RequireReflink = false
	if err := verifyGameDepot(dir, recipe, build); err != nil {
		t.Fatalf("ordinary caching still supports the old config schema: %v", err)
	}
	recipe.RequireReflink = true
	writeCS2BuildFixture(t, dir, sevenDaysConfig, `<ServerSettings><property name="SandboxCode" value=""/></ServerSettings>`)
	if err := verifyGameDepot(dir, recipe, build); err != nil {
		t.Fatal(err)
	}
}

func TestGameDepotWorldUpdatesLeaveRunningServersOnInstalledBuild(t *testing.T) {
	const oldBuild, newBuild = "123456", "234567"
	for _, app := range []string{"376030", "294420", "2394010"} {
		t.Run(app, func(t *testing.T) {
			pool := t.TempDir()
			instance := filepath.Join(pool, buildInstanceUsername("1", "7"), "server")
			writeCS2BuildFixture(t, instance, "save.marker", "live world")
			payload := gameDepotTestPayload(app, []any{"linux"}, true)
			payload["base_dir"] = pool
			payload["install_path"] = instance
			payload["customer_id"] = "1"
			payload["instance_id"] = "7"
			payload["game_depot_native_restart"] = app
			job := jobs.Job{Type: "instance.restart", Payload: payload}
			if err := recordInstallGameDepotReceipt(job, pool, instance, gameDepotCacheResult{buildID: oldBuild, mode: "reflink"}); err != nil {
				t.Fatal(err)
			}
			cache, err := findGameDepotPool(pool)
			if err != nil {
				t.Fatal(err)
			}
			recipe, _ := readGameDepotRecipe(payload)
			profile, _ := recipe.sharedUpdateProfile()
			recipeDir := gameDepotRecipeDirectory(cache, recipe)
			directory := filepath.Join(recipeDir, newBuild)
			if err := os.MkdirAll(filepath.Join(directory, profile.GameDirectory), 0o700); err != nil {
				t.Fatal(err)
			}
			if err := writeGameDepotIndex(filepath.Join(recipeDir, "public.json"), gameDepotIndex{BuildID: newBuild}); err != nil {
				t.Fatal(err)
			}
			writeCS2BuildFixture(t, directory, "steamapps/appmanifest_"+app+".acf", `"AppState" { "appid" "`+app+`" "buildid" "`+newBuild+`" }`)
			for _, name := range profile.Executables {
				writeCS2BuildFixture(t, directory, name, "#!/bin/sh\n")
				if err := os.Chmod(filepath.Join(directory, name), 0o700); err != nil {
					t.Fatal(err)
				}
			}
			for _, name := range profile.RequiredFiles {
				content := "synthetic runtime data"
				if name == sevenDaysConfig {
					content = `<ServerSettings><property name="SandboxCode" value=""/></ServerSettings>`
				}
				writeCS2BuildFixture(t, directory, name, content)
			}

			previousRunner := commandOutputRunner
			t.Cleanup(func() { commandOutputRunner = previousRunner })
			commandOutputRunner = func(name string, args ...string) (string, error) {
				if name != "systemctl" || len(args) < 1 || args[0] != "show" {
					t.Fatalf("unexpected command during stopped-only update: %s %v", name, args)
				}
				return "LoadState=loaded\nActiveState=active\nWorkingDirectory=" + instance + "\n", nil
			}
			prepare := func() error { return nil }
			if _, err := applyGameDepotUpdate(job, "gs-7", prepare, nil); !errors.Is(err, errGameDepotRequiresStopped) {
				t.Fatalf("expected the active server to block the update: %v", err)
			}
			payload["reason"] = "scheduled_restart"
			if result, err := applyGameDepotUpdate(job, "gs-7", prepare, nil); err != nil || result.buildID != "" {
				t.Fatalf("the scheduled restart must keep the installed build: %+v, %v", result, err)
			}
			if _, receipt, err := readGameDepotInstallation(cache, pool, instance); err != nil || receipt.Build != oldBuild || receipt.Pending != nil {
				t.Fatalf("the running installation must keep its receipt: %+v, %v", receipt, err)
			}
			if data, err := os.ReadFile(filepath.Join(instance, "save.marker")); err != nil || string(data) != "live world" {
				t.Fatalf("the game data must remain in place: %q, %v", data, err)
			}
		})
	}
}

func TestGameDepotStopSignalsMatchSharedRecipes(t *testing.T) {
	const service = "[Service]\nRestart=on-failure\n"
	for _, tt := range []struct {
		app    string
		shared bool
		grace  bool
	}{
		{"896660", true, true},
		{"896660", false, false},
		{"1690800", true, true},
		{"1690800", false, false},
		{"2394010", true, false},
		{"380870", true, false},
		{"730", true, false},
	} {
		job := jobs.Job{Payload: gameDepotTestPayload(tt.app, []any{"linux"}, tt.shared)}
		unit := withDepotGameStopSignal(service, job)
		if got := strings.Contains(unit, "KillMode=mixed\nKillSignal=SIGINT\nTimeoutStopSec=130s"); got != tt.grace {
			t.Fatalf("unexpected stop configuration for app %s, shared %t: %s", tt.app, tt.shared, unit)
		}
		if got := strings.Contains(unit, "SuccessExitStatus=130\n"); got != (tt.shared && tt.app == "1690800") {
			t.Fatalf("unexpected exit status policy for app %s, shared %t: %s", tt.app, tt.shared, unit)
		}
	}
}

func TestGameDepotStopRequiresCleanShutdownForWorldsWithGracefulSignal(t *testing.T) {
	previousRunner := commandOutputRunner
	t.Cleanup(func() { commandOutputRunner = previousRunner })
	for _, tt := range []struct {
		app         string
		checkResult bool
	}{
		{"896660", true},
		{"1690800", true},
		{"730", false},
	} {
		recipe := gameDepotRecipe{AppID: tt.app, Platforms: []string{"linux"}, RequireReflink: true}
		for _, result := range []string{"success", "timeout", "signal", "exit-code", ""} {
			checked := false
			commandOutputRunner = func(name string, args ...string) (string, error) {
				if name != "systemctl" {
					t.Fatalf("unexpected command: %s %v", name, args)
				}
				if slices.Equal(args, []string{"stop", "--", "gs-7"}) {
					return "", nil
				}
				if !slices.Equal(args, []string{"show", "--property=Result", "--value", "--", "gs-7"}) {
					t.Fatalf("unexpected shutdown check: %v", args)
				}
				checked = true
				return result + "\n", nil
			}
			err := stopGameDepotService("gs-7", recipe)
			if checked != tt.checkResult || (err != nil) != (tt.checkResult && result != "success") {
				t.Fatalf("unexpected clean shutdown result for %s with %q: checked=%t, err=%v", tt.app, result, checked, err)
			}
		}
	}
}

func TestSatisfactorySharedUpdateRequiresEffectiveManagedStopPolicy(t *testing.T) {
	previousRunner := commandOutputRunner
	t.Cleanup(func() { commandOutputRunner = previousRunner })
	for _, tt := range []struct {
		properties string
		managed    bool
	}{
		{"KillMode=mixed\nKillSignal=2\nSuccessExitStatus=130\n", true},
		{"KillMode=control-group\nKillSignal=15\n", false},
		{"KillMode=mixed\nKillSignal=2\n", false},
		{"KillMode=mixed\nKillSignal=2\nSuccessExitStatus=1 130\n", false},
	} {
		commandOutputRunner = func(name string, args ...string) (string, error) {
			if name != "systemctl" || !slices.Equal(args, []string{"show", "--no-pager", "--property=KillMode,KillSignal,SuccessExitStatus", "--", "gs-7"}) {
				t.Fatalf("unexpected command checking the running service: %s %v", name, args)
			}
			return tt.properties, nil
		}
		err := verifySatisfactorySharedStopPolicy("gs-7")
		if tt.managed && err != nil || !tt.managed && (err == nil || !strings.Contains(err.Error(), "start it from the panel")) {
			t.Errorf("unexpected stop policy result for %q: %v", tt.properties, err)
		}
	}
}

func TestAdoptSatisfactorySharedStopPolicyChangesOnlyTheStoppedManagedUnit(t *testing.T) {
	tests := []struct {
		name        string
		app         string
		activeState string
		pid         string
		thirdParty  bool
		operator    bool
		dropIn      bool
		reloadError bool
		wantChange  bool
	}{
		{name: "stopped", app: "1690800", activeState: "inactive", pid: "0", wantChange: true},
		{name: "running", app: "1690800", activeState: "active", pid: "124"},
		{name: "stopping", app: "1690800", activeState: "deactivating", pid: "124"},
		{name: "loaded from another directory", app: "1690800", activeState: "inactive", pid: "0", thirdParty: true},
		{name: "explicit operator policy", app: "1690800", activeState: "inactive", pid: "0", operator: true},
		{name: "effective operator drop-in policy", app: "1690800", activeState: "inactive", pid: "0", dropIn: true},
		{name: "other installed depot", app: "730", activeState: "inactive", pid: "0"},
		{name: "reload failed", app: "1690800", activeState: "inactive", pid: "0", reloadError: true},
	}
	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			pool := t.TempDir()
			user := buildInstanceUsername("1", "7")
			instance := filepath.Join(pool, user, "server")
			writeCS2BuildFixture(t, instance, "save.marker", "private world")
			payload := gameDepotTestPayload(tt.app, []any{"linux"}, true)
			payload["base_dir"] = pool
			payload["install_path"] = instance
			payload["customer_id"] = "1"
			payload["instance_id"] = "7"
			if err := recordInstallGameDepotReceipt(jobs.Job{Payload: payload}, pool, instance, gameDepotCacheResult{buildID: "123456", mode: "reflink"}); err != nil {
				t.Fatal(err)
			}
			payload["steam_app_id"] = "1690800"
			payload["game_key"] = "satisfactory"
			payload["satisfactory_shared_stop_policy"] = "true"

			unitDir := t.TempDir()
			unitPath := filepath.Join(unitDir, "gs-7.service")
			startScript := "/bin/bash " + systemdExecArgument(filepath.Join(pool, user, "_easywi", "start.sh"))
			original := systemdUnitTemplate("gs-7", user, instance, instance, startScript, "", 100, 4096)
			if tt.operator {
				original = strings.Replace(original, "\nRestart=on-failure\n", "\nSuccessExitStatus=42\nRestart=on-failure\n", 1)
			}
			if err := os.WriteFile(unitPath, []byte(original), 0o640); err != nil {
				t.Fatal(err)
			}
			fragment := unitPath
			if tt.thirdParty {
				fragment = "/usr/lib/systemd/system/gs-7.service"
			}
			previousRunner := commandOutputRunner
			t.Cleanup(func() { commandOutputRunner = previousRunner })
			reloads := 0
			commandOutputRunner = func(name string, args ...string) (string, error) {
				if name != "systemctl" || len(args) == 0 {
					t.Fatalf("unexpected command: %s %v", name, args)
				}
				if args[0] == "daemon-reload" {
					reloads++
					if tt.reloadError {
						return "", errors.New("reload failed")
					}
					return "", nil
				}
				if args[0] != "show" {
					t.Fatalf("unexpected service operation %v", args)
				}
				policy := "\nKillMode=control-group\nKillSignal=15\n"
				if tt.dropIn {
					policy = "\nKillMode=process\nKillSignal=2\nSuccessExitStatus=42\n"
				}
				return "LoadState=loaded\nFragmentPath=" + fragment + "\nWorkingDirectory=" + instance +
					"\nActiveState=" + tt.activeState + "\nMainPID=" + tt.pid + policy, nil
			}
			job := jobs.Job{Payload: payload}
			err := adoptSatisfactorySharedStopPolicy(job, "gs-7", startScript, unitDir)
			if (err != nil) != tt.reloadError {
				t.Fatalf("unexpected adoption error: %v", err)
			}
			expected := original
			if tt.wantChange {
				expected = strings.Replace(original, "\nRestart=on-failure\n", "\n"+satisfactoryStopDirectives+"Restart=on-failure\n", 1)
				if err := adoptSatisfactorySharedStopPolicy(job, "gs-7", startScript, unitDir); err != nil {
					t.Fatalf("adoption must be idempotent: %v", err)
				}
			}
			data, err := os.ReadFile(unitPath)
			if err != nil || string(data) != expected {
				t.Fatalf("unexpected unit content: %q, err=%v", data, err)
			}
			expectedReloads := 0
			if tt.wantChange || tt.reloadError {
				expectedReloads = 1
			}
			if reloads != expectedReloads {
				t.Fatalf("unexpected systemd reload count: %d", reloads)
			}
		})
	}
}

func TestGameDepotNativeBuildNeedsItsLinuxWrapperAndBinary(t *testing.T) {
	tests := []struct {
		appID  string
		script string
		binary string
		game   string
	}{
		{"2394010", "PalServer.sh", "Pal/Binaries/Linux/PalServer-Linux-Shipping", "Pal"},
		{"1690800", "FactoryServer.sh", "Engine/Binaries/Linux/FactoryServer-Linux-Shipping", "FactoryGame"},
	}
	for _, tt := range tests {
		t.Run(tt.game, func(t *testing.T) {
			dir := t.TempDir()
			recipe := gameDepotRecipe{AppID: tt.appID, Platforms: []string{"linux"}, RequireReflink: true}
			const build = "123456"
			if err := os.Mkdir(filepath.Join(dir, tt.game), 0o700); err != nil {
				t.Fatal(err)
			}
			writeCS2BuildFixture(t, dir, "steamapps/appmanifest_"+tt.appID+".acf", `"AppState" { "appid" "`+tt.appID+`" "buildid" "123456" }`)
			writeCS2BuildFixture(t, dir, tt.script, "#!/bin/sh\n")
			if err := os.Chmod(filepath.Join(dir, tt.script), 0o700); err != nil {
				t.Fatal(err)
			}
			if err := verifyGameDepot(dir, recipe, build); err == nil {
				t.Fatal("a native build was accepted with only its shell wrapper")
			}
			writeCS2BuildFixture(t, dir, tt.binary, "native test binary")
			if err := os.Chmod(filepath.Join(dir, tt.binary), 0o700); err != nil {
				t.Fatal(err)
			}
			if err := verifyGameDepot(dir, recipe, build); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestGameDepotNativeRestartRequiresCurrentAppBeforeOpeningPreparedBuild(t *testing.T) {
	pool := t.TempDir()
	instance := filepath.Join(pool, buildInstanceUsername("1", "7"), "server")
	payload := gameDepotTestPayload("1690800", []any{"linux"}, true)
	payload["base_dir"] = pool
	payload["install_path"] = instance
	payload["customer_id"] = "1"
	payload["instance_id"] = "7"
	writeCS2BuildFixture(t, instance, "save.marker", "installed build")
	job := jobs.Job{Type: "instance.restart", Payload: payload}
	if err := recordInstallGameDepotReceipt(job, pool, instance, gameDepotCacheResult{buildID: "123456", mode: "reflink"}); err != nil {
		t.Fatal(err)
	}
	cache, err := findGameDepotPool(pool)
	if err != nil {
		t.Fatal(err)
	}
	recipe, _ := readGameDepotRecipe(payload)
	recipeDir := gameDepotRecipeDirectory(cache, recipe)
	if err := ensureGameDepotDirectory(recipeDir, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := writeGameDepotIndex(filepath.Join(recipeDir, "public.json"), gameDepotIndex{BuildID: "234567"}); err != nil {
		t.Fatal(err)
	}
	for _, tt := range []struct {
		app         any
		reason      string
		verifyBuild bool
	}{
		{app: nil},
		{app: true},
		{app: 1690800},
		{app: "2394010"},
		{app: "1690800", reason: "scheduled_restart"},
		{app: "1690800", verifyBuild: true},
	} {
		payload["game_depot_native_restart"] = tt.app
		payload["reason"] = tt.reason
		prepared := false
		result, err := applyGameDepotUpdate(job, "gs-7", func() error {
			prepared = true
			return nil
		}, nil)
		if !prepared || result.buildID != "" {
			t.Fatalf("restart preparation failed with app %v and reason %q: %+v", tt.app, tt.reason, result)
		}
		if tt.verifyBuild {
			if err == nil || !strings.Contains(err.Error(), "did not match public build 234567") {
				t.Fatalf("expected validation of the requested prepared build: %v", err)
			}
		} else if err != nil {
			t.Fatalf("ordinary restart with app %v and reason %q accessed an unapproved build: %v", tt.app, tt.reason, err)
		}
	}
}

func TestGameDepotCannotReplaceAServiceStillStopping(t *testing.T) {
	dir := t.TempDir()
	previousRunner := commandOutputRunner
	t.Cleanup(func() { commandOutputRunner = previousRunner })
	commandOutputRunner = func(name string, args ...string) (string, error) {
		return "LoadState=loaded\nWorkingDirectory=" + dir + "\nActiveState=deactivating\n", nil
	}
	if _, err := checkGameSwitchService("gs-7", dir); err == nil {
		t.Fatal("a deactivating gameserver was treated as safe for a directory exchange")
	}
}

func TestGameDepotSource1VerifiesLinuxLauncherAndRecordsTheExactRecipe(t *testing.T) {
	pool := t.TempDir()
	instance := filepath.Join(pool, "instance")
	payload := gameDepotTestPayload("222860", []any{"windows", "linux"}, true)
	recipe, ok := readGameDepotRecipe(payload)
	if !ok {
		t.Fatal("expected a Left 4 Dead 2 recipe")
	}
	const build = "123456"
	writeCS2BuildFixture(t, instance, "left4dead2/cfg/server.cfg", "hostname example")
	writeCS2BuildFixture(t, instance, "steamapps/appmanifest_222860.acf", `"AppState" { "appid" "222860" "buildid" "123456" }`)
	writeCS2BuildFixture(t, instance, "srcds_run", "#!/bin/sh\n")
	if err := verifyGameDepot(instance, recipe, build); err == nil {
		t.Fatal("a nonexecutable launcher passed native depot validation")
	}
	if err := os.Chmod(filepath.Join(instance, "srcds_run"), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := verifyGameDepot(instance, recipe, build); err != nil {
		t.Fatal(err)
	}
	if err := verifyGameDepot(instance, recipe, "123457"); err == nil {
		t.Fatal("a mismatched Steam manifest passed native depot validation")
	}
	job := jobs.Job{Payload: payload}
	if err := recordInstallGameDepotReceipt(job, pool, instance, gameDepotCacheResult{buildID: build, mode: "copy"}); err == nil {
		t.Fatal("an ordinary copy was accepted as a shared installation")
	}
	if err := recordInstallGameDepotReceipt(job, pool, instance, gameDepotCacheResult{buildID: build, mode: "reflink"}); err != nil {
		t.Fatal(err)
	}
	cache, err := findGameDepotPool(pool)
	if err != nil {
		t.Fatal(err)
	}
	_, receipt, err := readGameDepotInstallation(cache, pool, instance)
	if err != nil || !receipt.Recipe.matches(recipe) || receipt.Build != build {
		t.Fatalf("expected receipt for the exact Source 1 recipe: %+v (%v)", receipt, err)
	}
}

func gameDepotTestPayload(appID string, platforms []any, shared bool) map[string]any {
	return map[string]any{
		"steam_app_id": appID,
		"game_depot_cache": map[string]any{
			"steam_app_id":    appID,
			"platforms":       platforms,
			"require_reflink": shared,
		},
	}
}

func TestGameDepotMaterializesCompleteIndependentCS2Trees(t *testing.T) {
	pool := t.TempDir()
	cache, err := openGameDepotPool(pool)
	if err != nil {
		t.Fatal(err)
	}
	recipe := gameDepotRecipe{AppID: "730", Platforms: []string{"linux"}}
	recipeDir := gameDepotRecipeDirectory(cache, recipe)
	if err := ensureGameDepotDirectory(recipeDir, 0o700); err != nil {
		t.Fatal(err)
	}
	base := filepath.Join(recipeDir, "123456")
	writeCS2BuildFixture(t, base, "game/cs2.sh", "#!/bin/sh\n")
	writeCS2BuildFixture(t, base, "game/bin/linuxsteamrt64/cs2", "native server")
	writeCS2BuildFixture(t, base, "game/csgo/cfg/server.cfg", "hostname default\n")
	writeCS2BuildFixture(t, base, "steamapps/appmanifest_730.acf", `"AppState" { "appid" "730" "buildid" "123456" }`)
	for _, name := range []string{"game/cs2.sh", "game/bin/linuxsteamrt64/cs2"} {
		if err := os.Chmod(filepath.Join(base, name), 0o700); err != nil {
			t.Fatal(err)
		}
	}
	if err := writeGameDepotIndex(filepath.Join(recipeDir, "public.json"), gameDepotIndex{BuildID: "123456", CheckedAt: time.Now().UTC()}); err != nil {
		t.Fatal(err)
	}
	build, err := resolveGameDepotBuild(t.Context(), cache, recipe, time.Time{}, "", nil)
	if err != nil || !build.reused || build.tree != base {
		t.Fatalf("expected the previously verified build to be reused, build=%+v err=%v", build, err)
	}
	first := filepath.Join(pool, "first instance")
	second := filepath.Join(pool, "second instance")
	for _, instance := range []string{first, second} {
		if err := os.Mkdir(instance, 0o700); err != nil {
			t.Fatal(err)
		}
		if _, err := materializeGameDepot(t.Context(), pool, cache, build.tree, instance, os.Geteuid(), os.Getegid(), false); err != nil {
			t.Fatal(err)
		}
		if err := verifyGameDepot(instance, recipe, "123456"); err != nil {
			t.Fatal(err)
		}
	}
	cfg := "game/csgo/cfg/server.cfg"
	original, err := os.Stat(filepath.Join(base, cfg))
	if err != nil {
		t.Fatal(err)
	}
	instance, err := os.Lstat(filepath.Join(first, cfg))
	if err != nil {
		t.Fatal(err)
	}
	if !instance.Mode().IsRegular() || os.SameFile(original, instance) {
		t.Fatal("the instance must have its own regular configuration file")
	}
	if err := os.WriteFile(filepath.Join(first, cfg), []byte("hostname first\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	for _, unchanged := range []string{base, second} {
		data, err := os.ReadFile(filepath.Join(unchanged, cfg))
		if err != nil || string(data) != "hostname default\n" {
			t.Fatalf("changed another CS2 tree: %s (%v)", data, err)
		}
	}
	if _, err := materializeGameDepot(t.Context(), pool, cache, build.tree, first, os.Geteuid(), os.Getegid(), false); !errors.Is(err, unix.ENOTEMPTY) && !errors.Is(err, unix.EEXIST) {
		t.Fatalf("an existing customer tree must not be overwritten: %v", err)
	}
}

func TestGameDepotExchangeKeepsOldInstanceAvailableForRollback(t *testing.T) {
	pool := t.TempDir()
	cache, err := openGameDepotPool(pool)
	if err != nil {
		t.Fatal(err)
	}
	instance := filepath.Join(pool, "account", "server")
	stage := filepath.Join(cache, "builds", ".swap-test")
	writeCS2BuildFixture(t, instance, "old.marker", "old")
	writeCS2BuildFixture(t, stage, "new.marker", "new")
	previousID, err := gameDepotDirectoryID(instance)
	if err != nil {
		t.Fatal(err)
	}
	stageID, err := gameDepotDirectoryID(stage)
	if err != nil {
		t.Fatal(err)
	}
	if err := exchangeGameDepotDirectories(pool, instance, stage, previousID, stageID); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(stage, "old.marker")); err != nil {
		t.Fatal(err)
	}
	if err := exchangeGameDepotDirectories(pool, instance, stage, stageID, previousID); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(instance, "old.marker")); err != nil {
		t.Fatal(err)
	}
}

func TestGameDepotRuntimeIgnoresStaleReceiptsOnlyForIndependentModes(t *testing.T) {
	pool := t.TempDir()
	instance := filepath.Join(pool, buildInstanceUsername("1", "7"), "server")
	writeCS2BuildFixture(t, instance, "save.marker", "private save")
	cache, err := openGameDepotPool(pool)
	if err != nil {
		t.Fatal(err)
	}
	path := gameDepotReceiptPath(cache, pool, instance)
	const stale = "invalid receipt"
	writeCS2BuildFixture(t, filepath.Dir(path), filepath.Base(path), stale)

	for _, tt := range []struct {
		mode        string
		independent bool
	}{
		{mode: "auto", independent: true},
		{mode: "dedicated", independent: true},
		{mode: "shared"},
		{},
	} {
		job := jobs.Job{Payload: map[string]any{
			"base_dir": pool, "install_path": instance, "customer_id": "1", "instance_id": "7",
			"gameserver_storage_mode": tt.mode,
		}}
		if err := recoverGameDepotBeforeStart(job, "gs-7"); (err == nil) != tt.independent {
			t.Fatalf("unexpected start recovery in %q mode: %v", tt.mode, err)
		}
		prepared := false
		result, err := applyGameDepotUpdate(job, "gs-7", func() error {
			prepared = true
			return nil
		}, nil)
		if (err == nil) != tt.independent || prepared != tt.independent || result.buildID != "" {
			t.Fatalf("unexpected restart in %q mode: %+v, prepared=%t, err=%v", tt.mode, result, prepared, err)
		}
	}
	if data, err := os.ReadFile(path); err != nil || string(data) != stale {
		t.Fatalf("the stored receipt was modified by the runtime checks: %q, err=%v", data, err)
	}
}

func TestGameDepotRestartRecoversInterruptedSwapBeforeApplyingRuntimeOverrides(t *testing.T) {
	pool := t.TempDir()
	instance := filepath.Join(pool, buildInstanceUsername("1", "7"), "server")
	payload := gameDepotTestPayload("232330", []any{"linux"}, true)
	payload["base_dir"] = pool
	payload["install_path"] = instance
	payload["customer_id"] = "1"
	payload["instance_id"] = "7"
	job := jobs.Job{Type: "instance.restart", Payload: payload}
	const cfg = "cstrike/cfg/server.cfg"
	writeCS2BuildFixture(t, instance, cfg, "original configuration")
	writeCS2BuildFixture(t, instance, "old.marker", "old")
	if err := recordInstallGameDepotReceipt(job, pool, instance, gameDepotCacheResult{buildID: "123456", mode: "reflink"}); err != nil {
		t.Fatal(err)
	}
	cache, err := findGameDepotPool(pool)
	if err != nil {
		t.Fatal(err)
	}
	path, receipt, err := readGameDepotInstallation(cache, pool, instance)
	if err != nil {
		t.Fatal(err)
	}
	stage := filepath.Join(cache, "builds", ".swap-interrupted")
	writeCS2BuildFixture(t, stage, cfg, "uncommitted configuration")
	stageID, err := gameDepotDirectoryID(stage)
	if err != nil {
		t.Fatal(err)
	}
	receipt.Pending = &gameDepotSwap{Stage: filepath.Base(stage), Root: stageID}
	if err := writeGameDepotReceipt(path, receipt); err != nil {
		t.Fatal(err)
	}
	if err := exchangeGameDepotDirectories(pool, instance, stage, receipt.Root, stageID); err != nil {
		t.Fatal(err)
	}

	previousRunner := commandOutputRunner
	t.Cleanup(func() { commandOutputRunner = previousRunner })
	commandOutputRunner = func(name string, args ...string) (string, error) {
		if name != "systemctl" || !slices.Equal(args, []string{"show", "--no-pager", "--property=LoadState,WorkingDirectory,ActiveState", "--", "gs-7"}) {
			t.Fatalf("unexpected command during recovery: %s %v", name, args)
		}
		return "LoadState=loaded\nWorkingDirectory=" + instance + "\nActiveState=inactive\n", nil
	}
	const newConfig = "new startup configuration"
	prepared := 0
	result, err := applyGameDepotUpdate(job, "gs-7", func() error {
		prepared++
		return os.WriteFile(filepath.Join(instance, cfg), []byte(newConfig), 0o600)
	}, nil)
	if err != nil || result.buildID != "" || prepared != 1 {
		t.Fatalf("expected the recovered build to use normal restart after one preparation: %+v, prepared=%d, err=%v", result, prepared, err)
	}
	if data, err := os.ReadFile(filepath.Join(instance, cfg)); err != nil || string(data) != newConfig {
		t.Fatalf("restart overrides must survive the rollback: %q, err=%v", data, err)
	}
	if _, err := os.Stat(filepath.Join(instance, "old.marker")); err != nil {
		t.Fatalf("recover the original gameserver files: %v", err)
	}
	if _, recovered, err := readGameDepotInstallation(cache, pool, instance); err != nil || recovered.Build != receipt.Build || recovered.Pending != nil {
		t.Fatalf("expected a clean receipt for the recovered build: %+v, err=%v", recovered, err)
	}
	if data, err := os.ReadFile(filepath.Join(stage, cfg)); err != nil || string(data) != "uncommitted configuration" {
		t.Fatalf("expected candidate files retained for recovery: %q, err=%v", data, err)
	}
}

func TestGameDepotStartPreservesCandidateAndAppliesOverridesToRecoveredBuild(t *testing.T) {
	pool := t.TempDir()
	instance := filepath.Join(pool, buildInstanceUsername("1", "7"), "server")
	payload := gameDepotTestPayload("896660", []any{"linux"}, true)
	payload["base_dir"] = pool
	payload["install_path"] = instance
	payload["customer_id"] = "1"
	payload["instance_id"] = "7"
	payload["config_files"] = []any{map[string]any{
		"path": "test.cfg", "content_base64": base64.StdEncoding.EncodeToString([]byte("next configuration")),
	}}
	job := jobs.Job{Type: "instance.start", Payload: payload}
	writeCS2BuildFixture(t, instance, "test.cfg", "original configuration")
	writeCS2BuildFixture(t, instance, "old.marker", "old")
	if err := recordInstallGameDepotReceipt(job, pool, instance, gameDepotCacheResult{buildID: "123456", mode: "reflink"}); err != nil {
		t.Fatal(err)
	}
	cache, err := findGameDepotPool(pool)
	if err != nil {
		t.Fatal(err)
	}
	path, receipt, err := readGameDepotInstallation(cache, pool, instance)
	if err != nil {
		t.Fatal(err)
	}
	stage := filepath.Join(cache, "builds", ".swap-interrupted")
	writeCS2BuildFixture(t, stage, "test.cfg", "candidate configuration")
	writeCS2BuildFixture(t, stage, "new.save", "candidate's newer save")
	stageID, err := gameDepotDirectoryID(stage)
	if err != nil {
		t.Fatal(err)
	}
	receipt.Pending = &gameDepotSwap{Stage: filepath.Base(stage), Root: stageID, Running: true}
	if err := writeGameDepotReceipt(path, receipt); err != nil {
		t.Fatal(err)
	}
	if err := exchangeGameDepotDirectories(pool, instance, stage, receipt.Root, stageID); err != nil {
		t.Fatal(err)
	}

	bin := t.TempDir()
	for name, script := range map[string]string{
		"systemctl":  "case \"$1\" in is-active) echo active;; is-failed) echo active;; show) echo 42;; *) exit 1;; esac\n",
		"ps":         "echo test-gameserver\n",
		"journalctl": "exit 0\n",
	} {
		if err := os.WriteFile(filepath.Join(bin, name), []byte("#!/bin/sh\n"+script), 0o700); err != nil {
			t.Fatal(err)
		}
	}
	t.Setenv("PATH", bin+":"+os.Getenv("PATH"))
	previousRunner := commandOutputRunner
	t.Cleanup(func() { commandOutputRunner = previousRunner })
	active := true
	starts := 0
	commandOutputRunner = func(name string, args ...string) (string, error) {
		if name != "systemctl" {
			t.Fatalf("unexpected command: %s %v", name, args)
		}
		switch {
		case slices.Equal(args, []string{"show", "--no-pager", "--property=LoadState,WorkingDirectory,ActiveState", "--", "gs-7"}):
			state := "inactive"
			if active {
				state = "active"
			}
			return "LoadState=loaded\nWorkingDirectory=" + instance + "\nActiveState=" + state + "\n", nil
		case slices.Equal(args, []string{"start", "gs-7"}):
			starts++
			if data, err := os.ReadFile(filepath.Join(instance, "test.cfg")); err != nil || string(data) != "next configuration" {
				t.Fatalf("started before the runtime override was installed: %q, err=%v", data, err)
			}
			return "", nil
		case slices.Equal(args, []string{"reset-failed", "gs-7"}):
			return "", nil
		default:
			t.Fatalf("unexpected command during startup: %s %v", name, args)
			return "", nil
		}
	}

	blocked, _ := handleInstanceStart(job, nil)
	if blocked.Status != "failed" || !strings.Contains(blocked.Output["message"], "save and stop") || starts != 0 {
		t.Fatalf("expected the running candidate to be left alone: %+v, starts=%d", blocked, starts)
	}
	if data, err := os.ReadFile(filepath.Join(instance, "test.cfg")); err != nil || string(data) != "candidate configuration" {
		t.Fatalf("rewrote the running candidate: %q, err=%v", data, err)
	}
	active = false
	result, _ := handleInstanceStart(job, nil)
	if result.Status != "success" || starts != 1 {
		t.Fatalf("expected exactly one start after recovery: %+v, starts=%d", result, starts)
	}
	if _, err := os.Stat(filepath.Join(instance, "old.marker")); err != nil {
		t.Fatalf("expected the previous build in the live directory: %v", err)
	}
	if data, err := os.ReadFile(filepath.Join(stage, "new.save")); err != nil || string(data) != "candidate's newer save" {
		t.Fatalf("expected to retain the staged save: %q, err=%v", data, err)
	}
	if _, recovered, err := readGameDepotInstallation(cache, pool, instance); err != nil || recovered.Build != receipt.Build || recovered.Pending != nil {
		t.Fatalf("expected recovered receipt for the original build: %+v, err=%v", recovered, err)
	}
	if err := os.Rename(instance, instance+"-detached"); err != nil {
		t.Fatal(err)
	}
	missing, _ := handleInstanceStart(job, nil)
	if missing.Status != "failed" || !strings.Contains(missing.Output["message"], "verify the shared gameserver installation") || starts != 1 {
		t.Fatalf("an existing receipt must protect a missing live directory: %+v, starts=%d", missing, starts)
	}
}

func TestGameDepotLockDoesNotExpireWhileDownloaderHoldsIt(t *testing.T) {
	lock := filepath.Join(t.TempDir(), "depot.lock")
	unlock, err := lockGameDepot(t.Context(), lock)
	if err != nil {
		t.Fatal(err)
	}
	defer unlock()
	ctx, cancel := context.WithTimeout(t.Context(), 30*time.Millisecond)
	defer cancel()
	if release, err := lockGameDepot(ctx, lock); !errors.Is(err, context.DeadlineExceeded) {
		if release != nil {
			release()
		}
		t.Fatalf("second downloader acquired the same build: %v", err)
	}
}

func TestGameDepotCommandKeepsBothLeft4Dead2DepotsInOrder(t *testing.T) {
	commands := buildGameDepotSteamCommands(gameDepotRecipe{AppID: "222860", Platforms: []string{"windows", "linux"}}, "/game builds/foo")
	command := strings.Join(commands, " ")
	windows := strings.Index(command, "+@sSteamCmdForcePlatformType windows")
	linux := strings.Index(command, "+@sSteamCmdForcePlatformType linux")
	if len(commands) != 2 || windows < 0 || linux <= windows || strings.Count(command, "+app_update 222860 validate") != 2 || strings.Count(command, "+login anonymous") != 2 {
		t.Fatalf("expected ordered anonymous two-depot installation, got %q", command)
	}
}
