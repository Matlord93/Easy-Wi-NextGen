package main

import (
	"bytes"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"os"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"time"

	"easywi/agent/internal/jobs"
)

const gameSwitchJobType = "instance.game.switch"
const gameserverProfilesDirectory = ".easywi-games"
const gameSwitchReceiptSuffix = ".easywi-game-switch.json"

type gameSwitchReceipt struct {
	Source           string            `json:"source"`
	UnitHash         [sha256.Size]byte `json:"unit_sha256"`
	PreviousUnit     []byte            `json:"previous_unit,omitempty"`
	PreviousUnitMode os.FileMode       `json:"previous_mode,omitempty"`
	PreviousRunning  bool              `json:"previous_running,omitempty"`
	Output           map[string]string `json:"output"`
}

type gameSwitchPlan struct {
	baseDir          string
	home             string
	root             string
	source           string
	target           string
	service          string
	customerID       string
	instanceID       string
	targetTemplateID string
}

func handleInstanceGameSwitch(job jobs.Job, logSender JobLogSender) (jobs.Result, func() error) {
	if runtime.GOOS != "linux" {
		return failedResultWithErrorCode(job.ID, "unsupported_os", "Gameserver switching requires Linux.")
	}
	if confirmed, ok := job.Payload["delete_previous_game"].(bool); !ok || !confirmed {
		return failedResultWithErrorCode(job.ID, "GAME_SWITCH_CONFIRMATION_REQUIRED", "Confirm the deletion of the old game before switching.")
	}
	plan, err := resolveGameSwitchPlan(job.Payload)
	if err != nil {
		return failureResult(job.ID, err)
	}
	unitPath := filepath.Join("/etc/systemd/system", plan.service+".service")
	if output, err := recoverGameSwitchResult(unitPath, plan); err != nil {
		return failureResult(job.ID, err)
	} else if output != nil {
		return jobs.Result{JobID: job.ID, Status: "success", Output: output, Completed: time.Now().UTC()}, nil
	}
	if _, err := checkGameSwitchService(plan.service, plan.source); err != nil {
		return failureResult(job.ID, err)
	}
	if info, err := os.Lstat(plan.source); err != nil || !info.IsDir() {
		return failureResult(job.ID, errors.New("current gameserver directory is unavailable"))
	}
	if err := clearGameSwitchTarget(plan); err != nil {
		return failureResult(job.ID, fmt.Errorf("prepare a clean target game directory: %w", err))
	}

	job.Type = gameSwitchJobType
	job.Payload = maps.Clone(job.Payload)
	job.Payload["base_dir"] = plan.baseDir
	job.Payload["install_path"] = plan.target
	job.Payload["game_switch_root"] = plan.root
	job.Payload["source_install_path"] = plan.source
	job.Payload["service_name"] = plan.service
	job.Payload["customer_id"] = plan.customerID
	job.Payload["instance_id"] = plan.instanceID
	job.Payload["template_id"] = plan.targetTemplateID
	job.Payload["autostart"] = false
	job.Payload["use_shared_storage"] = false
	job.Payload["shared_enabled"] = false
	job.Payload["shared_runtime_mode"] = "none"
	delete(job.Payload, "shared_paths")

	result, complete := handleSniperInstall(job, logSender)
	if result.Status == "success" {
		if recovered, err := recoverGameSwitchResult(unitPath, plan); err == nil && recovered != nil {
			result.Output = recovered
		} else {
			result.Output["cleanup_state"] = "failed"
			if err == nil {
				err = errors.New("could not verify the activated game before deleting the old data")
			}
			result.Output["cleanup_error"] = err.Error()
		}
	} else if _, err := checkGameSwitchService(plan.service, plan.source); err == nil {
		// A failed target install may have downloaded large files. It is safe to
		// remove them only while the current unit still points at the old game.
		if err := clearGameSwitchTarget(plan); err != nil {
			result.Output["cleanup_error"] = fmt.Sprintf("remove partially installed game: %v", err)
		}
	}
	result.Completed = time.Now().UTC()
	return result, complete
}

func resolveGameSwitchPlan(payload map[string]any) (gameSwitchPlan, error) {
	var plan gameSwitchPlan
	customer, err := parsePositiveInt(payloadValue(payload, "customer_id"), "customer_id")
	if err != nil {
		return plan, err
	}
	instance, err := parsePositiveInt(payloadValue(payload, "instance_id"), "instance_id")
	if err != nil {
		return plan, err
	}
	targetTemplate, err := parsePositiveInt(payloadValue(payload, "template_id"), "template_id")
	if err != nil {
		return plan, err
	}
	sourceTemplate, err := parsePositiveInt(payloadValue(payload, "source_template_id"), "source_template_id")
	if err != nil {
		return plan, err
	}
	originalTemplate, err := parsePositiveInt(payloadValue(payload, "game_switch_original_template_id"), "game_switch_original_template_id")
	if err != nil {
		return plan, err
	}
	plan.customerID = strconv.Itoa(customer)
	plan.instanceID = strconv.Itoa(instance)
	plan.targetTemplateID = strconv.Itoa(targetTemplate)
	plan.service = "gs-" + plan.instanceID
	if service := payloadValue(payload, "service_name"); service != "" && service != plan.service {
		return gameSwitchPlan{}, errors.New("gameserver switch service_name does not match the instance")
	}
	plan.baseDir = payloadValue(payload, "base_dir")
	if plan.baseDir == "" {
		plan.baseDir = defaultInstanceBaseDir()
	}
	if !filepath.IsAbs(plan.baseDir) || strings.ContainsAny(plan.baseDir, "\x00\r\n") {
		return gameSwitchPlan{}, errors.New("base_dir must be an absolute directory")
	}
	account := buildInstanceUsername(plan.customerID, plan.instanceID)
	resolve := func(key string) (string, string, error) {
		path := payloadValue(payload, key)
		if !filepath.IsAbs(path) || filepath.Clean(path) != path || strings.ContainsAny(path, "\x00\r\n") {
			return "", "", fmt.Errorf("%s must be a canonical absolute directory", key)
		}
		home, resolved, err := resolveGameserverDirectories(plan.baseDir, path, account)
		if err != nil {
			return "", "", fmt.Errorf("%s: %w", key, err)
		}
		return home, resolved, nil
	}
	if plan.home, plan.root, err = resolve("game_switch_root"); err != nil {
		return gameSwitchPlan{}, err
	}
	if _, plan.source, err = resolve("source_install_path"); err != nil {
		return gameSwitchPlan{}, err
	}
	if _, plan.target, err = resolve("install_path"); err != nil {
		return gameSwitchPlan{}, err
	}
	if plan.source != gameSwitchProfilePath(plan.root, sourceTemplate) && (plan.source != plan.root || sourceTemplate != originalTemplate) {
		return gameSwitchPlan{}, errors.New("source directory does not match the current gameserver profile")
	}
	if plan.target != gameSwitchProfilePath(plan.root, targetTemplate) || plan.target == plan.source || targetTemplate == sourceTemplate {
		return gameSwitchPlan{}, errors.New("target directory does not match the selected gameserver profile")
	}
	return plan, nil
}

func gameSwitchProfilePath(root string, selectedTemplate int) string {
	return filepath.Join(root, gameserverProfilesDirectory, strconv.Itoa(selectedTemplate))
}

func isGameserverProfilePath(path string) bool {
	name := filepath.Base(path)
	id, err := strconv.Atoi(name)
	return filepath.Base(filepath.Dir(path)) == gameserverProfilesDirectory && err == nil && id > 0 && strconv.Itoa(id) == name
}

func gameserverScriptHome(userHomeDir, instanceDir string) string {
	if isGameserverProfilePath(instanceDir) {
		return instanceDir
	}
	return userHomeDir
}

func checkGameSwitchService(service, expectedDirectory string) (bool, error) {
	output, err := commandOutputRunner("systemctl", "show", "--no-pager", "--property=LoadState,WorkingDirectory,ActiveState", "--", service)
	if err != nil {
		return false, fmt.Errorf("inspect current gameserver service: %w", err)
	}
	properties := make(map[string]string)
	for line := range strings.SplitSeq(output, "\n") {
		if key, value, found := strings.Cut(line, "="); found {
			properties[key] = value
		}
	}
	if properties["LoadState"] != "loaded" || filepath.Clean(properties["WorkingDirectory"]) != expectedDirectory {
		return false, errors.New("gameserver service does not match the expected directory")
	}
	switch properties["ActiveState"] {
	case "active", "reloading", "activating":
		return true, nil
	case "inactive", "failed":
		return false, nil
	case "deactivating":
		return false, errors.New("gameserver service is still stopping")
	default:
		return false, errors.New("could not determine the gameserver service status")
	}
}

func readGameSwitchFile(path string, sizeLimit int64) ([]byte, os.FileInfo, error) {
	info, err := os.Lstat(path)
	if err != nil {
		return nil, nil, err
	}
	if !info.Mode().IsRegular() || info.Size() > sizeLimit {
		return nil, nil, errors.New("gameserver switch file must be regular and within the size limit")
	}
	data, err := os.ReadFile(path)
	return data, info, err
}

func recoverGameSwitchResult(unitPath string, plan gameSwitchPlan) (map[string]string, error) {
	data, info, err := readGameSwitchFile(unitPath+gameSwitchReceiptSuffix, 2<<20)
	if err != nil || info.Mode().Perm() != 0o600 {
		return nil, nil
	}
	if owner, _ := fileOwnerIDs(info); owner != os.Geteuid() {
		return nil, nil
	}
	var receipt gameSwitchReceipt
	if json.Unmarshal(data, &receipt) != nil || receipt.Source != plan.source || receipt.Output["install_path"] != plan.target || receipt.Output["template_id"] != plan.targetTemplateID {
		return nil, nil
	}
	unit, _, err := readGameSwitchFile(unitPath, 1<<20)
	if err != nil || sha256.Sum256(unit) != receipt.UnitHash {
		return nil, nil
	}
	if running, err := checkGameSwitchService(plan.service, plan.target); err != nil {
		if receipt.Output["cleanup_state"] != "" || len(receipt.PreviousUnit) == 0 {
			return nil, fmt.Errorf("verify previously activated gameserver: %w", err)
		}
		if err := resumePreparedGameSwitch(unitPath, plan, receipt); err != nil {
			return nil, err
		}
	} else if running {
		return nil, errors.New("the prepared gameserver is already running; refusing to remove old data")
	}
	if receipt.Output["cleanup_state"] != "complete" {
		// Persist the irreversible phase before touching the old files. A retry
		// can then continue cleanup without attempting to revive a partial game.
		receipt.Output["cleanup_state"] = "pending"
		receipt.PreviousUnit = nil
		receipt.PreviousUnitMode = 0
		receipt.PreviousRunning = false
		if err := writeGameSwitchReceipt(unitPath, receipt); err != nil {
			receipt.Output["cleanup_state"] = "failed"
			receipt.Output["cleanup_error"] = fmt.Sprintf("record pending game cleanup: %v", err)
			return receipt.Output, nil
		}
		if err := deleteOldGameSwitchData(plan); err != nil {
			receipt.Output["cleanup_state"] = "failed"
			receipt.Output["cleanup_error"] = err.Error()
		} else {
			receipt.Output["cleanup_state"] = "complete"
			delete(receipt.Output, "cleanup_error")
		}
		if err := writeGameSwitchReceipt(unitPath, receipt); err != nil {
			receipt.Output["cleanup_state"] = "failed"
			if previousError := receipt.Output["cleanup_error"]; previousError != "" {
				err = errors.Join(errors.New(previousError), err)
			}
			receipt.Output["cleanup_error"] = err.Error()
		}
	}
	return receipt.Output, nil
}

func writeGameSwitchReceipt(unitPath string, receipt gameSwitchReceipt) error {
	data, err := json.Marshal(receipt)
	if err != nil {
		return fmt.Errorf("encode gameserver switch receipt: %w", err)
	}
	return publishInstanceFile(filepath.Dir(unitPath), filepath.Base(unitPath)+gameSwitchReceiptSuffix, bytes.NewReader(data), 0o600)
}

func activateGameSwitchUnit(unitPath, service, source, target string, content []byte, result map[string]string) error {
	wasRunning, err := checkGameSwitchService(service, source)
	if err != nil {
		return err
	}
	previous, info, err := readGameSwitchFile(unitPath, 1<<20)
	if err != nil {
		return fmt.Errorf("read current gameserver unit: %w", err)
	}
	receipt := gameSwitchReceipt{
		Source: source, UnitHash: sha256.Sum256(content), Output: result,
		PreviousUnit: previous, PreviousUnitMode: info.Mode().Perm(), PreviousRunning: wasRunning,
	}
	if err := writeGameSwitchReceipt(unitPath, receipt); err != nil {
		return fmt.Errorf("record prepared gameserver switch: %w", err)
	}
	if err := stopGameserverForReinstall(service); err != nil {
		return err
	}
	dir, name := filepath.Dir(unitPath), filepath.Base(unitPath)
	if err := publishInstanceFile(dir, name, bytes.NewReader(content), instanceFileMode); err != nil {
		return errors.Join(fmt.Errorf("publish new gameserver unit: %w", err), startPreviousGameSwitchService(service, wasRunning))
	}
	if err := reloadGameSwitchTarget(service, target); err != nil {
		return errors.Join(err, restoreGameSwitchUnit(unitPath, service, receipt))
	}
	return nil
}

func resumePreparedGameSwitch(unitPath string, plan gameSwitchPlan, receipt gameSwitchReceipt) error {
	running, err := checkGameSwitchService(plan.service, plan.source)
	if err != nil {
		return fmt.Errorf("verify previous gameserver before resuming switch: %w", err)
	}
	receipt.PreviousRunning = receipt.PreviousRunning || running
	if err := stopGameserverForReinstall(plan.service); err != nil {
		return err
	}
	if err := reloadGameSwitchTarget(plan.service, plan.target); err != nil {
		return errors.Join(err, restoreGameSwitchUnit(unitPath, plan.service, receipt))
	}
	return nil
}

func reloadGameSwitchTarget(service, target string) error {
	if err := runCommand("systemctl", "daemon-reload"); err != nil {
		return fmt.Errorf("reload new gameserver unit: %w", err)
	}
	running, err := checkGameSwitchService(service, target)
	if err != nil {
		return fmt.Errorf("verify new gameserver service: %w", err)
	}
	if running {
		return errors.Join(errors.New("new gameserver service unexpectedly started"), stopGameserverForReinstall(service))
	}
	return nil
}

func restoreGameSwitchUnit(unitPath, service string, receipt gameSwitchReceipt) error {
	if err := publishInstanceFile(filepath.Dir(unitPath), filepath.Base(unitPath), bytes.NewReader(receipt.PreviousUnit), receipt.PreviousUnitMode); err != nil {
		return fmt.Errorf("restore previous gameserver unit: %w", err)
	}
	if err := runCommand("systemctl", "daemon-reload"); err != nil {
		return fmt.Errorf("reload previous gameserver unit: %w", err)
	}
	return startPreviousGameSwitchService(service, receipt.PreviousRunning)
}

func startPreviousGameSwitchService(service string, wasRunning bool) error {
	if wasRunning {
		return runCommand("systemctl", "start", "--", service)
	}
	return nil
}
