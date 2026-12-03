//go:build linux

package main

import (
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"log"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"time"

	"easywi/agent/internal/jobs"
	"golang.org/x/sys/unix"
)

type depotDirectoryID struct {
	Device uint64 `json:"device"`
	Inode  uint64 `json:"inode"`
}

type gameDepotInstallation struct {
	Recipe  gameDepotRecipe  `json:"recipe"`
	Build   string           `json:"build"`
	Root    depotDirectoryID `json:"root"`
	Pending *gameDepotSwap   `json:"pending,omitempty"`
}

type gameDepotSwap struct {
	Stage   string           `json:"stage"`
	Root    depotDirectoryID `json:"root"`
	Running bool             `json:"running"`
}

type gameDepotRecoveryOptions struct {
	interrupted    bool
	resumePrevious bool
}

var errGameDepotRequiresStopped = errors.New("save and stop the server before applying the update")

func gameDepotUsesInstallationReceipt(payload map[string]any) bool {
	mode := gameserverStorageMode(payload)
	return mode == "" || mode == "shared"
}

func gameDepotInstancePaths(job jobs.Job) (string, string, string, error) {
	id, customer := payloadValue(job.Payload, "instance_id"), payloadValue(job.Payload, "customer_id")
	if id == "" || customer == "" {
		return "", "", "", errors.New("missing gameserver identity for cached build")
	}
	base := payloadValue(job.Payload, "base_dir")
	if base == "" {
		base = defaultInstanceBaseDir()
	}
	user := buildInstanceUsername(customer, id)
	home, instanceDir, err := resolveGameserverDirectories(base, payloadValue(job.Payload, "install_path", "instance_dir"), user)
	return filepath.Dir(home), instanceDir, user, err
}

// Adopt the stop policy for a previously installed service only after the
// Panel has prepared the direct engine start script and the old child is gone.
func adoptSatisfactorySharedStopPolicy(job jobs.Job, serviceName, startScript, unitDir string) error {
	if !gameDepotUsesInstallationReceipt(job.Payload) || payloadValue(job.Payload, "satisfactory_shared_stop_policy") != "true" || startScript == "" ||
		payloadValue(job.Payload, "game_key") != "satisfactory" || payloadValue(job.Payload, "steam_app_id") != "1690800" {
		return nil
	}
	id, err := strconv.Atoi(payloadValue(job.Payload, "instance_id"))
	if err != nil || id < 1 || serviceName != "gs-"+strconv.Itoa(id) {
		return nil
	}
	pool, instanceDir, user, err := gameDepotInstancePaths(job)
	if err != nil {
		return nil
	}
	cache, err := findGameDepotPool(pool)
	if err != nil {
		return nil
	}
	_, receipt, err := readGameDepotInstallation(cache, pool, instanceDir)
	if err != nil || receipt.Pending != nil || receipt.Recipe.AppID != "1690800" {
		return nil
	}

	unitName := serviceName + ".service"
	unitPath := filepath.Join(unitDir, unitName)
	current, info, err := readGameSwitchFile(unitPath, 1<<20)
	if err != nil {
		return nil
	}
	owner, _ := fileOwnerIDs(info)
	unit := string(current)
	execStart, _ := buildSystemdExecStart(serviceName, startScript)
	if owner != os.Geteuid() || info.Mode().Perm()&0o022 != 0 ||
		!strings.HasPrefix(unit, "[Unit]\nDescription=Easy-Wi Instance "+serviceName+"\n") ||
		!strings.Contains(unit, "\nUser="+user+"\n") || !strings.Contains(unit, "\nExecStart="+execStart+"\n") ||
		strings.Contains(unit, "\nKillSignal=") || strings.Contains(unit, "\nKillMode=") ||
		strings.Contains(unit, "\nTimeoutStopSec=") || strings.Contains(unit, "\nSuccessExitStatus=") {
		return nil
	}
	updated := strings.Replace(unit, "\nRestart=on-failure\n", "\n"+satisfactoryStopDirectives+"Restart=on-failure\n", 1)
	if updated == unit {
		return nil
	}
	properties, err := readGameDepotServiceProperties(serviceName, "FragmentPath,LoadState,WorkingDirectory,ActiveState,MainPID,KillMode,KillSignal,SuccessExitStatus")
	if err != nil || properties["FragmentPath"] != unitPath || properties["LoadState"] != "loaded" ||
		properties["WorkingDirectory"] != instanceDir || properties["ActiveState"] != "inactive" ||
		properties["MainPID"] != "0" || properties["KillMode"] != "control-group" ||
		properties["KillSignal"] != "15" || properties["SuccessExitStatus"] != "" {
		return nil
	}
	if err := publishInstanceFile(unitDir, unitName, strings.NewReader(updated), info.Mode().Perm()); err != nil {
		return err
	}
	if err := runCommand("systemctl", "daemon-reload"); err != nil {
		return errors.Join(err, publishInstanceFile(unitDir, unitName, strings.NewReader(unit), info.Mode().Perm()))
	}
	return nil
}

func readGameDepotServiceProperties(serviceName, propertyNames string) (map[string]string, error) {
	output, err := commandOutputRunner("systemctl", "show", "--no-pager", "--property="+propertyNames, "--", serviceName)
	if err != nil {
		return nil, err
	}
	properties := make(map[string]string)
	for line := range strings.SplitSeq(output, "\n") {
		if name, value, found := strings.Cut(line, "="); found {
			properties[name] = value
		}
	}
	return properties, nil
}

func handleGameDepotRefresh(job jobs.Job, logSender JobLogSender) (jobs.Result, func() error) {
	recipe, ok := readGameDepotRecipe(job.Payload)
	if !ok || !gameDepotCacheSupported() || !recipe.RequireReflink {
		return failureResult(job.ID, errors.New("unsupported shared gameserver build refresh"))
	}
	pool, instanceDir, user, err := gameDepotInstancePaths(job)
	if err != nil {
		return failureResult(job.ID, err)
	}
	if !probeSharedGameDepot(pool) {
		return failureResult(job.ID, errors.New("shared gameserver storage is unavailable on this pool"))
	}
	cache, err := openGameDepotPool(pool)
	if err != nil {
		return failureResult(job.ID, err)
	}
	instanceLock := "instance:" + payloadValue(job.Payload, "instance_id")
	if err := inspectGameDepotRefreshInstance(instanceLock, cache, pool, instanceDir, recipe, nil); err != nil {
		return failureResult(job.ID, err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 4*time.Hour)
	defer cancel()
	build, err := resolveGameDepotBuild(ctx, cache, recipe, job.CreatedAt, job.ID, logSender)
	if err != nil {
		return failureResult(job.ID, err)
	}
	// Recheck the live receipt after the potentially long download. Holding
	// the read lock only for the inspection leaves power actions available.
	if err := inspectGameDepotRefreshInstance(instanceLock, cache, pool, instanceDir, recipe, func(receipt gameDepotInstallation) error {
		if build.id == receipt.Build {
			return nil
		}
		return verifyGameDepotUpdateRuntime(cache, instanceDir, user, build.tree, receipt)
	}); err != nil {
		return failureResult(job.ID, err)
	}
	return jobs.Result{JobID: job.ID, Status: "success", Output: map[string]string{
		"build_id": build.id, "message": "gameserver build is ready",
	}, Completed: time.Now().UTC()}, nil
}

func inspectGameDepotRefreshInstance(instanceLock, cache, pool, instanceDir string, recipe gameDepotRecipe, inspect func(gameDepotInstallation) error) error {
	var result error
	scheduledInstanceLocks.WithReadLock(instanceLock, func() {
		_, receipt, err := readGameDepotInstallation(cache, pool, instanceDir)
		if err != nil || !receipt.Recipe.matches(recipe) {
			result = errors.New("instance does not have a recorded shared build")
			return
		}
		if receipt.Pending != nil {
			result = errors.New("instance has an interrupted shared build exchange")
			return
		}
		if inspect != nil {
			result = inspect(receipt)
		}
	})
	return result
}

func gameDepotReceiptPath(cache, pool, instanceDir string) string {
	// Use the path below the actual configured pool, so an operator's alias to
	// the same volume does not create multiple receipts for one instance.
	relative, _ := filepath.Rel(pool, instanceDir)
	key := sha256.Sum256([]byte(relative))
	return filepath.Join(cache, "instances", fmt.Sprintf("%x.json", key))
}

func gameDepotDirectoryID(path string) (depotDirectoryID, error) {
	info, err := os.Lstat(path)
	if err != nil {
		return depotDirectoryID{}, err
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !info.IsDir() || !ok {
		return depotDirectoryID{}, errors.New("game depot instance is not a directory")
	}
	return depotDirectoryID{Device: uint64(stat.Dev), Inode: stat.Ino}, nil
}

func recordInstallGameDepotReceipt(job jobs.Job, pool, instanceDir string, result gameDepotCacheResult) error {
	recipe, ok := readGameDepotRecipe(job.Payload)
	if !ok || result.buildID == "" || !recipe.RequireReflink {
		return nil
	}
	if result.mode != "reflink" {
		return errors.New("shared gameserver storage requires a reflinked installation")
	}
	cache, err := openGameDepotPool(pool)
	if err != nil {
		return err
	}
	path := gameDepotReceiptPath(cache, pool, instanceDir)
	if err := ensureGameDepotDirectory(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	root, err := gameDepotDirectoryID(instanceDir)
	if err != nil {
		return err
	}
	return writeGameDepotReceipt(path, gameDepotInstallation{Recipe: recipe, Build: result.buildID, Root: root})
}

func forgetGameDepotReceipt(pool, instanceDir string) {
	cache, err := findGameDepotPool(pool)
	if err == nil && verifyGameDepotDirectory(filepath.Join(cache, "instances"), 0o700) == nil {
		_ = os.Remove(gameDepotReceiptPath(cache, pool, instanceDir))
	}
}

func readGameDepotInstallation(cache, pool, instanceDir string) (string, gameDepotInstallation, error) {
	path := gameDepotReceiptPath(cache, pool, instanceDir)
	var receipt gameDepotInstallation
	data, _, err := readGameSwitchFile(path, 8192)
	if err != nil {
		return path, receipt, err
	}
	if json.Unmarshal(data, &receipt) != nil || !depotBuildIDPattern.MatchString(receipt.Build) {
		return path, receipt, errors.New("invalid shared gameserver build receipt")
	}
	if _, supported := receipt.Recipe.sharedUpdateProfile(); !supported {
		return path, receipt, errors.New("invalid shared gameserver build receipt")
	}
	root, err := gameDepotDirectoryID(instanceDir)
	if err != nil {
		return path, receipt, err
	}
	if root != receipt.Root && (receipt.Pending == nil || root != receipt.Pending.Root) {
		return path, receipt, errors.New("installed gameserver directory no longer matches the shared build receipt")
	}
	return path, receipt, nil
}

func writeGameDepotReceipt(path string, receipt gameDepotInstallation) error {
	data, err := json.Marshal(receipt)
	if err != nil {
		return err
	}
	return writeDurableGameDepotFile(path, data)
}

func writeDurableGameDepotFile(path string, data []byte) error {
	tmp, err := os.CreateTemp(filepath.Dir(path), "."+filepath.Base(path)+"-")
	if err != nil {
		return err
	}
	defer func() { _ = os.Remove(tmp.Name()) }()
	_, writeErr := tmp.Write(data)
	if err := errors.Join(writeErr, tmp.Sync(), tmp.Close()); err != nil {
		return err
	}
	if err := os.Rename(tmp.Name(), path); err != nil {
		return err
	}
	directory, err := os.Open(filepath.Dir(path))
	if err != nil {
		return err
	}
	return errors.Join(directory.Sync(), directory.Close())
}

func recoverGameDepotBeforeStart(job jobs.Job, serviceName string) error {
	if !gameDepotUsesInstallationReceipt(job.Payload) {
		return nil
	}
	pool, instanceDir, _, err := gameDepotInstancePaths(job)
	if err != nil {
		return nil
	}
	cache, err := findGameDepotPool(pool)
	if err != nil {
		return nil
	}
	path, receipt, err := readGameDepotInstallation(cache, pool, instanceDir)
	if errors.Is(err, os.ErrNotExist) && receipt.Build == "" {
		return nil
	}
	if err != nil {
		return fmt.Errorf("verify the shared gameserver installation before starting: %w", err)
	}
	if receipt.Pending == nil {
		return nil
	}
	id, err := strconv.Atoi(payloadValue(job.Payload, "instance_id"))
	if err != nil || id < 1 || serviceName != "gs-"+strconv.Itoa(id) {
		return errors.New("the interrupted shared gameserver update requires its assigned instance service")
	}
	return recoverGameDepotSwap(path, &receipt, cache, pool, instanceDir, serviceName, gameDepotRecoveryOptions{interrupted: true})
}

// A restart applies its runtime settings after recovering any interrupted
// exchange and uses only an already prepared build. An explicit update can
// refresh the public Steam build when no exact build was queued.
func applyGameDepotUpdate(job jobs.Job, serviceName string, prepareRestart func() error, logSender JobLogSender) (gameDepotCacheResult, error) {
	restart := prepareRestart != nil
	if restart && !gameDepotUsesInstallationReceipt(job.Payload) {
		return gameDepotCacheResult{}, prepareRestart()
	}
	if !restart && !gameDepotCacheSupported() {
		if gameDepotRequiresReflink(job.Payload) {
			return gameDepotCacheResult{}, errors.New("shared gameserver updates require a compatible agent")
		}
		return gameDepotCacheResult{}, nil
	}
	recipe, requested := readGameDepotRecipe(job.Payload)
	if !restart && (!requested || !recipe.RequireReflink) {
		if gameDepotRequiresReflink(job.Payload) {
			return gameDepotCacheResult{}, errors.New("unsupported shared gameserver update recipe")
		}
		return gameDepotCacheResult{}, nil
	}
	pool, instanceDir, user, err := gameDepotInstancePaths(job)
	if err != nil {
		if restart {
			return gameDepotCacheResult{}, prepareRestart()
		}
		return gameDepotCacheResult{}, err
	}
	cache, err := findGameDepotPool(pool)
	if err != nil {
		if restart {
			return gameDepotCacheResult{}, prepareRestart()
		}
		return gameDepotCacheResult{}, err
	}
	path, receipt, err := readGameDepotInstallation(cache, pool, instanceDir)
	if err != nil {
		if restart && errors.Is(err, os.ErrNotExist) && receipt.Build == "" {
			return gameDepotCacheResult{}, prepareRestart()
		}
		return gameDepotCacheResult{}, err
	}
	if !restart && !receipt.Recipe.matches(recipe) {
		return gameDepotCacheResult{}, errors.New("prepared update does not match the installed shared gameserver recipe")
	}
	if receipt.Pending != nil {
		if err := recoverGameDepotSwap(path, &receipt, cache, pool, instanceDir, serviceName, gameDepotRecoveryOptions{interrupted: true, resumePrevious: true}); err != nil {
			return gameDepotCacheResult{}, err
		}
	}
	if restart {
		if err := prepareRestart(); err != nil {
			return gameDepotCacheResult{}, err
		}
		profile, _ := receipt.Recipe.sharedUpdateProfile()
		if identity, _ := job.Payload["game_depot_native_restart"].(string); profile.MutablePaths != nil && identity != receipt.Recipe.identity() {
			return gameDepotCacheResult{}, nil
		}
		if profile.DeferRunningAutoApply && payloadValue(job.Payload, "reason") == "scheduled_restart" {
			return gameDepotCacheResult{}, nil
		}
	}

	ctx, cancel := context.WithTimeout(context.Background(), 4*time.Hour)
	defer cancel()
	recipeDir := gameDepotRecipeDirectory(cache, receipt.Recipe)
	expected := payloadValue(job.Payload, "game_depot_expected_build_id")
	if !restart && expected != "" {
		previous := payloadValue(job.Payload, "game_depot_expected_installed_build_id")
		if previous != "" && receipt.Build != previous {
			// A later restart or manual update already moved the instance. The
			// scheduled job must never undo that change.
			return gameDepotCacheResult{buildID: receipt.Build, mode: "reflink", reused: true}, nil
		}
	}
	if restart {
		var available gameDepotIndex
		data, err := os.ReadFile(filepath.Join(recipeDir, "public.json"))
		if err != nil || json.Unmarshal(data, &available) != nil || !depotBuildIDPattern.MatchString(available.BuildID) || available.BuildID == receipt.Build {
			return gameDepotCacheResult{}, nil
		}
		expected = available.BuildID
	}
	var build gameDepotBuild
	if expected != "" {
		if !depotBuildIDPattern.MatchString(expected) {
			return gameDepotCacheResult{}, errors.New("invalid expected shared gameserver build")
		}
		build = gameDepotBuild{id: expected, tree: filepath.Join(recipeDir, expected), reused: true}
		err = verifyGameDepot(build.tree, receipt.Recipe, build.id)
	} else {
		build, err = resolveGameDepotBuild(ctx, cache, receipt.Recipe, job.CreatedAt, job.ID, logSender)
	}
	if err != nil {
		return gameDepotCacheResult{}, err
	}
	if build.id != receipt.Build {
		profile, _ := receipt.Recipe.sharedUpdateProfile()
		if profile.RequireStopped {
			running, err := checkGameSwitchService(serviceName, instanceDir)
			if err != nil {
				return gameDepotCacheResult{}, err
			}
			if running {
				return gameDepotCacheResult{}, errGameDepotRequiresStopped
			}
		}
		if err := verifyGameDepotUpdateRuntime(cache, instanceDir, user, build.tree, receipt); err != nil {
			if restart && errors.Is(err, errGameDepotRuntimeModified) {
				logGameDepot(job.ID, logSender, fmt.Sprintf("Restarting the installed build. The local runtime has changes: %v", err))
				return gameDepotCacheResult{}, nil
			}
			return gameDepotCacheResult{}, err
		}
		start := func() error {
			if err := runCommand("systemctl", "start", "--", serviceName); err != nil {
				return err
			}
			return checkGameserverStartup(serviceName, job.ID, logSender)
		}
		if err := switchGameDepotBuild(ctx, cache, pool, instanceDir, serviceName, user, path, &receipt, build, restart, job.Payload, start); err != nil {
			return gameDepotCacheResult{}, err
		}
	}
	return gameDepotCacheResult{buildID: build.id, mode: "reflink", reused: build.reused}, nil
}

func verifyGameDepotUpdateRuntime(cache, instanceDir, user, next string, receipt gameDepotInstallation) error {
	profile, _ := receipt.Recipe.sharedUpdateProfile()
	if len(profile.UnmodifiedPaths) == 0 {
		return nil
	}
	uid, gid, err := lookupIDs(user, user)
	if err != nil {
		return err
	}
	previous := filepath.Join(gameDepotRecipeDirectory(cache, receipt.Recipe), receipt.Build)
	if err := verifyUnmodifiedGameDepotRuntime(instanceDir, previous, uid, gid, profile); err != nil {
		return err
	}
	if profile.MergeSevenDaysConfig {
		return verifySevenDaysDepotConfigTransition(instanceDir, previous, next, uid, gid)
	}
	return nil
}

func switchGameDepotBuild(ctx context.Context, cache, pool, instanceDir, serviceName, user, path string, receipt *gameDepotInstallation, build gameDepotBuild, restart bool, payload map[string]any, start func() error) error {
	profile, supported := receipt.Recipe.sharedUpdateProfile()
	if !supported {
		return errors.New("unsupported shared gameserver update recipe")
	}
	previous := filepath.Join(gameDepotRecipeDirectory(cache, receipt.Recipe), receipt.Build)
	if err := verifyGameDepot(previous, receipt.Recipe, receipt.Build); err != nil {
		return err
	}
	uid, gid, err := lookupIDs(user, user)
	if err != nil {
		return err
	}
	stage, err := os.MkdirTemp(filepath.Join(cache, "builds"), ".swap-")
	if err != nil {
		return err
	}
	cleanup := true
	defer func() {
		if cleanup {
			_ = os.RemoveAll(stage)
		}
	}()
	mode, err := cloneGameBuild(ctx, build.tree, stage)
	if err != nil {
		return err
	}
	if mode != "reflink" {
		return errors.New("could not prepare the gameserver update using reflinks")
	}
	stageID, err := gameDepotDirectoryID(stage)
	if err != nil {
		return err
	}
	running, err := checkGameSwitchService(serviceName, instanceDir)
	if err != nil {
		return err
	}
	if running && profile.RequireStopped {
		return errGameDepotRequiresStopped
	}
	if running && payloadValue(payload, "game_depot_refresh_job") != "" && profile.DeferRunningAutoApply {
		return errors.New("the update was deferred because the server is running. Save the game before restarting")
	}
	if running && receipt.Recipe.AppID == "1690800" {
		if err := verifySatisfactorySharedStopPolicy(serviceName); err != nil {
			return err
		}
	}
	receipt.Pending = &gameDepotSwap{Stage: filepath.Base(stage), Root: stageID, Running: running}
	if err := writeGameDepotReceipt(path, *receipt); err != nil {
		return err
	}
	cleanup = false // The durable receipt owns this directory until recovery or commit.
	if running {
		err = stopGameDepotService(serviceName, receipt.Recipe)
	}
	if err == nil {
		err = mergeGameDepotOverlay(instanceDir, previous, stage, uid, gid, profile)
	}
	if err == nil && profile.MergeSevenDaysConfig {
		if payloadValue(payload, "seven_days_to_die_managed_ports") != "true" || payloadValue(payload, "game_key", "game_type") != "seven_days_to_die" {
			err = errors.New("missing managed port configuration for 7 Days to Die")
		} else {
			err = ensureSevenDaysToDiePorts(stage, payload)
		}
	}
	if err == nil && receipt.Recipe.Source == "fivem" {
		err = ensureFiveMConfig(stage, payload)
	}
	if err == nil {
		err = ensureAdditionalDepotSettings(stage, receipt.Recipe, payload)
	}
	if err == nil {
		err = setGameDepotTreeOwner(stage, uid, gid)
	}
	if _, bohemia := licensedBohemiaDepotProfile(receipt.Recipe.Source); err == nil && bohemia {
		if payloadValue(payload, "bohemia_shared_config") != "true" || payloadValue(payload, "game_key") != receipt.Recipe.Source {
			err = errors.New("missing managed configuration for the Bohemia shared gameserver")
		} else {
			err = ensureBohemiaSharedConfig(stage, payload)
		}
	}
	if err == nil {
		err = exchangeGameDepotDirectories(pool, instanceDir, stage, receipt.Root, stageID)
	}
	if err == nil && (running || restart) {
		err = start()
	}
	if err != nil {
		return errors.Join(err, recoverGameDepotSwap(path, receipt, cache, pool, instanceDir, serviceName, gameDepotRecoveryOptions{resumePrevious: true}))
	}
	committed := *receipt
	committed.Build, committed.Root, committed.Pending = build.id, stageID, nil
	if err := writeGameDepotReceipt(path, committed); err != nil {
		return fmt.Errorf("persist the new shared build: %w", err)
	}
	// The swapped-out tree has no live mount. Keep it if that has changed, so
	// a cleanup failure never invalidates the running installation.
	if verifyGameSwitchRemovals("", []string{stage}) == nil {
		_ = os.RemoveAll(stage)
	}
	return nil
}

func ensureAdditionalDepotSettings(stage string, recipe gameDepotRecipe, payload map[string]any) error {
	game := payloadValue(payload, "game_key")
	switch recipe.identity() {
	case "2278520":
		if game != "enshrouded" || payloadValue(payload, "wine_shared_slots") == "" {
			return errors.New("missing managed configuration for Enshrouded")
		}
		return ensureEnshroudedWineConfig(stage, payload)
	case "1829350":
		if game != "v_rising" || payloadValue(payload, "wine_shared_slots") == "" {
			return errors.New("missing managed configuration for V Rising")
		}
		return ensureVRisingWineConfig(stage, payload)
	case "windrose":
		if game != "windrose" || payloadValue(payload, "windrose_managed_config") != "true" {
			return errors.New("missing managed configuration for Windrose")
		}
		return ensureWindroseSharedConfig(stage, payload)
	default:
		return nil
	}
}

func verifySatisfactorySharedStopPolicy(serviceName string) error {
	properties, err := readGameDepotServiceProperties(serviceName, "KillMode,KillSignal,SuccessExitStatus")
	if err != nil {
		return fmt.Errorf("verify the Satisfactory shutdown policy: %w", err)
	}
	if properties["KillMode"] != "mixed" || properties["KillSignal"] != "2" || properties["SuccessExitStatus"] != "130" {
		return errors.New("save the Satisfactory world and stop it in the game's Server Manager, then start it from the panel before applying this update")
	}
	return nil
}

func stopGameDepotService(serviceName string, recipe gameDepotRecipe) error {
	if err := runCommand("systemctl", "stop", "--", serviceName); err != nil {
		return err
	}
	if requiresCleanGameDepotStop(recipe) {
		return verifyGameDepotCleanStop(serviceName)
	}
	return nil
}

func verifyGameDepotCleanStop(serviceName string) error {
	result, err := commandOutputRunner("systemctl", "show", "--property=Result", "--value", "--", serviceName)
	if err != nil {
		return fmt.Errorf("verify clean gameserver shutdown: %w", err)
	}
	if strings.TrimSpace(result) != "success" {
		return errors.New("the game server did not shut down cleanly. The prior build is still installed")
	}
	return nil
}

func recoverGameDepotSwap(path string, receipt *gameDepotInstallation, cache, pool, instanceDir, serviceName string, options gameDepotRecoveryOptions) error {
	pending := receipt.Pending
	if pending.Stage != filepath.Base(pending.Stage) || len(pending.Stage) < len(".swap-")+1 || pending.Stage[:len(".swap-")] != ".swap-" {
		return errors.New("invalid staged shared gameserver path")
	}
	stage := filepath.Join(cache, "builds", pending.Stage)
	current, err := gameDepotDirectoryID(instanceDir)
	if err != nil {
		return err
	}
	exchanged := current == pending.Root
	if options.interrupted {
		running, err := checkGameSwitchService(serviceName, instanceDir)
		if err != nil {
			return err
		}
		if exchanged && running {
			return errors.New("save and stop the running gameserver before recovering the interrupted shared update")
		}
	}
	if exchanged {
		if !options.interrupted {
			if err := runCommand("systemctl", "stop", "--", serviceName); err != nil {
				return err
			}
		}
		if err := exchangeGameDepotDirectories(pool, instanceDir, stage, pending.Root, receipt.Root); err != nil {
			return err
		}
	} else if current != receipt.Root {
		return errors.New("cannot locate the previous shared gameserver build")
	}
	if options.resumePrevious && pending.Running {
		if err := startGameDepotService(serviceName); err != nil {
			return err
		}
	}
	receipt.Pending = nil
	if err := writeGameDepotReceipt(path, *receipt); err != nil {
		return err
	}
	if identity, err := gameDepotDirectoryID(stage); err == nil && identity == pending.Root {
		if options.interrupted || exchanged {
			log.Printf("retained candidate of a recovered gameserver update service=%s path=%s", serviceName, stage)
		} else if verifyGameSwitchRemovals("", []string{stage}) == nil {
			_ = os.RemoveAll(stage)
		}
	}
	return nil
}

func startGameDepotService(serviceName string) error {
	if err := runCommand("systemctl", "start", "--", serviceName); err != nil {
		return err
	}
	return ensureServiceActive(serviceName, time.Now().UTC())
}

func gameDepotRuntimeStatus(job jobs.Job, serviceName string) string {
	_, instanceDir, _, err := gameDepotInstancePaths(job)
	if err != nil {
		return ""
	}
	running, err := checkGameSwitchService(serviceName, instanceDir)
	if err != nil {
		return ""
	}
	if running {
		return "running"
	}
	return "stopped"
}

func exchangeGameDepotDirectories(pool, instanceDir, stage string, liveID, stageID depotDirectoryID) error {
	if id, err := gameDepotDirectoryID(instanceDir); err != nil || id != liveID {
		return errors.New("live gameserver directory changed before switching builds")
	}
	if id, err := gameDepotDirectoryID(stage); err != nil || id != stageID {
		return errors.New("staged gameserver directory changed before switching builds")
	}
	relative, err := filepath.Rel(pool, instanceDir)
	if err != nil || !filepath.IsLocal(relative) || relative == "." {
		return errors.New("invalid gameserver directory for shared build exchange")
	}
	live, err := openGameDepotInstanceParent(pool, filepath.Dir(relative))
	if err != nil {
		return err
	}
	defer func() { _ = live.Close() }()
	staged, err := os.Open(filepath.Dir(stage))
	if err != nil {
		return err
	}
	defer func() { _ = staged.Close() }()
	if err := unix.Renameat2(int(live.Fd()), filepath.Base(relative), int(staged.Fd()), filepath.Base(stage), unix.RENAME_EXCHANGE); err != nil {
		return err
	}
	if err := errors.Join(live.Sync(), staged.Sync()); err != nil {
		return fmt.Errorf("persist the shared gameserver directory exchange: %w", err)
	}
	return nil
}
