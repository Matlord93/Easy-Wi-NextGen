package main

import (
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"log"
	"os"
	"os/exec"
	"os/user"
	"path/filepath"
	"regexp"
	"runtime"
	"strconv"
	"strings"
	"time"

	"easywi/agent/internal/jobs"
	"easywi/agent/internal/system"
)

var (
	buildIDRegex                                   = regexp.MustCompile(`(?i)build(?:[_\s-]?id)?[:\s]+([0-9]+)`)
	versionRegex                                   = regexp.MustCompile(`(?i)version[:\s]+([0-9a-zA-Z._-]+)`)
	jsonLineRegex                                  = regexp.MustCompile(`\{.*\}`)
	forceInstallDirRegex                           = regexp.MustCompile(`(?i)(\+force_install_dir\s+)(?:'[^']*'|"(?:[^"\\]|\\.)*"|\\.|[^\s'"\\;&|])+`)
	forceInstallDirPresenceRegex                   = regexp.MustCompile(`(?i)\+force_install_dir\b`)
	steamcmdInjectRegex                            = regexp.MustCompile(`(?i)(^|\s)([^\s]*steamcmd(?:\.sh|\.exe)?)(\s)`)
	steamcmdCommandRegex                           = regexp.MustCompile(`(^|\s)(/var/lib/easywi/game/steamcmd/steamcmd\.sh|/usr/local/bin/steamcmd|steamcmd)(\s|$)`)
	steamcmdArchiveURL                             = "https://steamcdn-a.akamaihd.net/client/installer/steamcmd_linux.tar.gz"
	wineBootstrapRegex                             = regexp.MustCompile(`(?is)^\s*(?:bash\s+-lc\s+)?["']?\s*set\s+-e\s*;\s*if\s+!\s+command\s+-v\s+wine\b.*?\bfi\s*;\s*`)
	ansiControlRegex                               = regexp.MustCompile(`\x1b(?:[@-Z\\-_]|\[[0-?]*[ -/]*[@-~])`)
	steamLoginRegex                                = regexp.MustCompile(`(?i)\+login\s+("[^"]+"|'[^']+'|\S+)`)
	steamAppUpdateRegex                            = regexp.MustCompile(`(?i)\+app_update\s+([0-9]+)`)
	steamCmdSuccessRegex                           = regexp.MustCompile(`(?im)success!\s*app\s*['"]?([0-9]+)['"]?\s*(fully installed|already up to date)\.?\s*$`)
	chownRecursiveFn                               = func(path string, uid, gid int) error { return os.Chown(path, uid, gid) }
	ensureSharedGroupAndMembershipFn               = ensureSharedGroupAndMembership
	permissionOps                    PermissionOps = permissionCommandOps{}
)

const steamCmdRetryLimit = 3

type permissionCommandOps struct{}
type PermissionOps interface {
	ChgrpRecursive(group, path string) error
	ChmodSetGID(paths ...string) error
	SetfaclRecursive(path, aclSpec string) error
	SetfaclDefaultRecursive(path, aclSpec string) error
}

type permissionCommandOpsMock struct {
	chgrpRecursiveFn          func(group, path string) error
	chmodSetGIDFn             func(paths ...string) error
	setfaclRecursiveFn        func(path, aclSpec string) error
	setfaclDefaultRecursiveFn func(path, aclSpec string) error
}

func (m permissionCommandOpsMock) ChgrpRecursive(group, path string) error {
	return m.chgrpRecursiveFn(group, path)
}
func (m permissionCommandOpsMock) ChmodSetGID(paths ...string) error {
	return m.chmodSetGIDFn(paths...)
}
func (m permissionCommandOpsMock) SetfaclRecursive(path, aclSpec string) error {
	return m.setfaclRecursiveFn(path, aclSpec)
}
func (m permissionCommandOpsMock) SetfaclDefaultRecursive(path, aclSpec string) error {
	return m.setfaclDefaultRecursiveFn(path, aclSpec)
}

func (permissionCommandOps) ChgrpRecursive(group, path string) error {
	return runCommand("chgrp", "-R", group, path)
}
func (permissionCommandOps) ChmodSetGID(paths ...string) error {
	args := append([]string{"g+s"}, paths...)
	return runCommand("chmod", args...)
}
func (permissionCommandOps) SetfaclRecursive(path, aclSpec string) error {
	return runCommand("setfacl", "-R", "-m", aclSpec, path)
}
func (permissionCommandOps) SetfaclDefaultRecursive(path, aclSpec string) error {
	return runCommand("setfacl", "-R", "-d", "-m", aclSpec, path)
}

func handleSniperInstall(job jobs.Job, logSender JobLogSender) (jobs.Result, func() error) {
	return handleSniperAction(job, "install", logSender)
}

func handleSniperUpdate(job jobs.Job, logSender JobLogSender) (jobs.Result, func() error) {
	serviceName := payloadValue(job.Payload, "service_name")
	if serviceName == "" {
		serviceName = "gs-" + payloadValue(job.Payload, "instance_id")
	}
	depot, err := applyGameDepotUpdate(job, serviceName, nil, logSender)
	if err != nil {
		return failGameDepotActivation(job, serviceName, err)
	}
	if depot.buildID != "" {
		output := collectServiceDiagnostics(serviceName)
		output["message"] = "gameserver updated from the prepared build"
		output["service_name"] = serviceName
		output["status"] = gameDepotRuntimeStatus(job, serviceName)
		depot.apply(output)
		return jobs.Result{JobID: job.ID, Status: "success", Output: output, Completed: time.Now().UTC()}, nil
	}
	return handleSniperAction(job, "update", logSender)
}

func failGameDepotActivation(job jobs.Job, serviceName string, err error) (jobs.Result, func() error) {
	result, done := failureResult(job.ID, err)
	if status := gameDepotRuntimeStatus(job, serviceName); status != "" {
		result.Output["game_depot_runtime_status"] = status
	}
	return result, done
}

func handleSniperSharedUpdate(job jobs.Job, logSender JobLogSender) (jobs.Result, func() error) {
	baseDir := payloadValue(job.Payload, "base_dir")
	if baseDir == "" {
		baseDir = defaultInstanceBaseDir()
	}
	sharedKey := strings.TrimSpace(payloadValue(job.Payload, "shared_key"))
	if sharedKey == "" {
		var err error
		sharedKey, err = buildSharedKey(job.Payload)
		if err != nil {
			return failureResult(job.ID, fmt.Errorf("SHARED_KEY_INVALID: %w", err))
		}
	}
	if strings.TrimSpace(sharedKey) == "" {
		return failureResult(job.ID, errors.New("SHARED_KEY_INVALID: shared_key empty"))
	}
	sharedServer := sharedServerDir(baseDir, sharedKey)
	manifestPath := sharedManifestPath(baseDir, sharedKey)
	mf, err := readSharedManifest(manifestPath)
	if err != nil {
		return failureResult(job.ID, fmt.Errorf("SHARED_MANIFEST_INVALID: %w", err))
	}
	if mf.SharedKey != "" && strings.TrimSpace(mf.SharedKey) != sharedKey {
		return failureResult(job.ID, fmt.Errorf("SHARED_MANIFEST_INVALID: manifest shared_key mismatch (%s != %s)", mf.SharedKey, sharedKey))
	}
	if mf.Status == "installing" || mf.Status == "updating" {
		return failureResult(job.ID, fmt.Errorf("SHARED_MANIFEST_INVALID: shared server busy with status=%s", mf.Status))
	}
	if _, err := os.Stat(sharedServer); err != nil {
		if os.IsNotExist(err) {
			return failureResult(job.ID, fmt.Errorf("SHARED_SERVER_MISSING: %s", sharedServer))
		}
		return failureResult(job.ID, fmt.Errorf("SHARED_SERVER_MISSING: %w", err))
	}
	lockRelease, err := acquireSharedStorageLockWithTimeout(sharedLockPath(baseDir, sharedKey), 2*time.Minute)
	if err != nil {
		return failureResult(job.ID, fmt.Errorf("SHARED_LOCK_TIMEOUT: %w", err))
	}
	defer lockRelease()
	mf.Status = "updating"
	mf.FailureReason = ""
	_ = writeSharedManifest(manifestPath, *mf)
	if logSender != nil {
		logSender.Send(job.ID, []string{fmt.Sprintf("SHARED_UPDATE_STARTED shared_key=%s shared_server=%s", sharedKey, sharedServer)}, nil)
	}

	updateCommand := payloadValue(job.Payload, "update_command")
	if strings.TrimSpace(updateCommand) == "" {
		err := errors.New("SHARED_UPDATE_FAILED: missing update_command")
		_ = markSharedManifestFailed(manifestPath, err)
		if logSender != nil && job.ID != "" {
			logSender.Send(job.ID, []string{"steamcmd_not_started"}, nil)
		}
		return failureResult(job.ID, err)
	}
	if logSender != nil {
		logSender.Send(job.ID, []string{fmt.Sprintf("Shared update may affect running instances using shared_key=%s", sharedKey)}, nil)
	}
	osUsername := buildInstanceUsername(payloadValue(job.Payload, "customer_id"), payloadValue(job.Payload, "instance_id"))
	templateValues := buildInstanceTemplateValues(sharedServer, sharedServer, payloadValue(job.Payload, "required_ports"), parsePayloadPorts(job.Payload), job.Payload)
	renderedCommand, err := renderGameserverCommand(updateCommand, templateValues)
	if err != nil {
		_ = markSharedManifestFailed(manifestPath, err)
		return failureResult(job.ID, fmt.Errorf("SHARED_UPDATE_FAILED: %w", err))
	}
	renderedCommand = stripWineBootstrap(renderedCommand)
	renderedCommand = normalizeSteamCmdInstallDir(renderedCommand, sharedServer)

	usesSteamCmd := steamcmdCommandRegex.MatchString(renderedCommand)
	steamCmdExecPath := ""
	if usesSteamCmd {
		steamCmdExecPath = resolveSteamCmdExecPath(instanceDirSteamCmdDir(sharedServer))
		if steamCmdExecPath == "" {
			steamCmdExecPath = "$STEAMCMD_EXEC"
		}
		renderedCommand = replaceSteamCmdExecutable(renderedCommand, steamCmdExecPath)
		if err := validateSteamCmdCommand(renderedCommand); err != nil {
			_ = markSharedManifestFailed(manifestPath, err)
			if logSender != nil {
				logSender.Send(job.ID, []string{"shared update failed", fmt.Sprintf("reason=%s", err.Error()), "Job failed"}, nil)
			}
			return failureResult(job.ID, err)
		}
	}
	if logSender != nil {
		logSender.Send(job.ID, []string{
			fmt.Sprintf("shared_key=%s", sharedKey),
			fmt.Sprintf("shared_group=%s", sharedGroupName(sharedKey)),
			fmt.Sprintf("shared_server=%s", sharedServer),
			fmt.Sprintf("run_as_user=%s", osUsername),
		}, nil)
	}
	if _, prepErr := prepareSharedStoragePermissions(baseDir, sharedKey, osUsername); prepErr != nil {
		err := fmt.Errorf("shared_permissions_invalid: %w", prepErr)
		_ = markSharedManifestFailed(manifestPath, err)
		if logSender != nil {
			logSender.Send(job.ID, []string{"shared update failed", "reason=shared_permissions_invalid", "Job failed"}, nil)
		}
		return failureResult(job.ID, err)
	}
	installSnippet := ""
	postInstallSnippet := ""
	if usesSteamCmd {
		steamCmdDir := instanceDirSteamCmdDir(sharedServer)
		installSnippet = steamCmdInstallSnippet(steamCmdDir)
		postInstallSnippet = steamCmdClientSnippet(steamCmdDir, sharedServer)
		steamDumpDir := filepath.Join(sharedServer, ".steam-dumps")
		if err := prepareSteamDumpDir(job.ID, logSender, osUsername, steamDumpDir); err != nil {
			_ = markSharedManifestFailed(manifestPath, err)
			return failureResult(job.ID, err)
		}
		installSnippet += fmt.Sprintf("export TMPDIR=%s; ", shellEscape(steamDumpDir))
	}
	shellCmd := buildSniperInstallShellCommand(sharedServer, renderedCommand, installSnippet, postInstallSnippet)
	runScriptPath := ""
	if usesSteamCmd {
		steamCmdValidate := resolveSteamCmdValidateFlag(job.Payload, "shared_update", true)
		login := "anonymous"
		if m := steamLoginRegex.FindStringSubmatch(renderedCommand); len(m) > 1 {
			login = strings.Trim(strings.TrimSpace(m[1]), `"'`)
		}
		appID := strings.TrimSpace(payloadValue(job.Payload, "steam_app_id"))
		if m := steamAppUpdateRegex.FindStringSubmatch(renderedCommand); appID == "" && len(m) > 1 {
			appID = strings.TrimSpace(m[1])
		}
		runScriptPath = filepath.Join(sharedServer, ".update", fmt.Sprintf("shared_update_%s.txt", sanitizeJobToken(job.ID)))
		if err := writeSteamCmdRunScript(runScriptPath, sharedServer, login, appID, osUsername, steamCmdValidate); err != nil {
			_ = markSharedManifestFailed(manifestPath, err)
			return failureResult(job.ID, fmt.Errorf("SHARED_UPDATE_FAILED: %w", err))
		}
		defer func() { _ = os.Remove(runScriptPath) }()
		shellCmd = buildSniperInstallShellCommand(sharedServer, fmt.Sprintf("%s +runscript %s", steamCmdExecutableArgument(steamCmdExecPath), shellEscape(runScriptPath)), installSnippet, postInstallSnippet)
	}
	if usesSteamCmd && logSender != nil {
		steamCmdValidate := resolveSteamCmdValidateFlag(job.Payload, "shared_update", true)
		logSender.Send(job.ID, []string{fmt.Sprintf("shared_update_command=%s", maskSensitiveValues(fmt.Sprintf("%s +runscript %s", steamCmdExecPath, runScriptPath), templateValues))}, nil)
		logSender.Send(job.ID, []string{
			fmt.Sprintf("steamcmd_validate=%t", steamCmdValidate),
			fmt.Sprintf("steamcmd_update_command=%s", maskSensitiveValues(fmt.Sprintf("%s +runscript %s", steamCmdExecPath, runScriptPath), templateValues)),
		}, nil)
		steamCmdStat, steamCmdStatErr := os.Stat(steamCmdExecPath)
		logSender.Send(job.ID, []string{
			fmt.Sprintf("steamcmd_path=%s", steamCmdExecPath),
			fmt.Sprintf("runscript_path=%s", runScriptPath),
			fmt.Sprintf("force_install_dir=%s", sharedServer),
			fmt.Sprintf("command_work_dir=%s", sharedServer),
			fmt.Sprintf("steamcmd_exists=%t", steamCmdStatErr == nil),
			fmt.Sprintf("steamcmd_executable=%t", steamCmdStatErr == nil && steamCmdStat.Mode()&0o111 != 0),
		}, nil)
		if stat, statErr := os.Stat(runScriptPath); statErr == nil && !stat.IsDir() {
			logSender.Send(job.ID, []string{"runscript_exists=true"}, nil)
			uid, gid := fileOwnerIDs(stat)
			logSender.Send(job.ID, []string{
				fmt.Sprintf("runscript_owner=%d", uid),
				fmt.Sprintf("runscript_group=%d", gid),
				fmt.Sprintf("runscript_permissions=%04o", stat.Mode().Perm()),
			}, nil)
		}
		readableByUser := isReadableByUser(osUsername, runScriptPath)
		logSender.Send(job.ID, []string{fmt.Sprintf("runscript_readable_by_user=%t", readableByUser)}, nil)
		if content, readErr := os.ReadFile(runScriptPath); readErr == nil {
			logSender.Send(job.ID, []string{"runscript_content_start", strings.TrimSpace(string(content)), "runscript_content_end"}, nil)
		}
		if !readableByUser {
			err = errors.New("runscript_not_readable")
			_ = markSharedManifestFailed(manifestPath, err)
			logSender.Send(job.ID, []string{"shared update failed", "reason=runscript_not_readable", "Job failed"}, nil)
			return failureResult(job.ID, err)
		}
		lockPath := sharedLockPath(baseDir, sharedKey)
		lockDetails, permErr := validateSharedUpdatePermissions(sharedServer, runScriptPath, steamCmdExecPath, lockPath, osUsername, sharedGroupName(sharedKey))
		lockLogs := []string{
			fmt.Sprintf("lock_dir=%s", lockDetails.LockDir),
			fmt.Sprintf("lock_path=%s", lockDetails.LockPath),
			fmt.Sprintf("lock_path_parent=%s", lockDetails.LockPathParent),
			fmt.Sprintf("lock_path_matches_lock_dir=%t", lockDetails.LockPathMatches),
			fmt.Sprintf("lock_test_command=%s", lockDetails.LockTestCommand),
			fmt.Sprintf("effective_groups=%s", lockDetails.EffectiveGroups),
			fmt.Sprintf("lock_test_exit_code=%d", lockDetails.ExitCode),
			fmt.Sprintf("lock_test_stdout=%s", lockDetails.Stdout),
			fmt.Sprintf("lock_test_stderr=%s", lockDetails.Stderr),
		}
		if lockDetails.EffectiveGroupsCheckSkipped {
			lockLogs = append(lockLogs, "effective_groups_check_skipped=true")
		}
		if lockDetails.EffectiveGroupsError != "" {
			lockLogs = append(lockLogs, fmt.Sprintf("effective_groups_error=%s", lockDetails.EffectiveGroupsError))
		}
		if lockDetails.SharedGroupChecked {
			lockLogs = append(lockLogs, fmt.Sprintf("shared_group_member=%t", lockDetails.SharedGroupMember))
		}
		logSender.Send(job.ID, lockLogs, nil)
		if permErr != nil {
			err = permErr
			_ = markSharedManifestFailed(manifestPath, err)
			logSender.Send(job.ID, []string{"shared update failed", fmt.Sprintf("reason=%s", err.Error()), "Job failed"}, nil)
			return failureResult(job.ID, err)
		}
	}
	if info, statErr := os.Stat(sharedServer); statErr != nil || !info.IsDir() {
		err = fmt.Errorf("SHARED_UPDATE_FAILED: shared server path not usable: %s", sharedServer)
		_ = markSharedManifestFailed(manifestPath, err)
		return failureResult(job.ID, err)
	}
	output, err := runCommandOutputAsUserWithLogs(osUsername, shellCmd, job.ID, logSender)
	if err != nil {
		reason := "steamcmd_command_failed"
		exitCode := "unknown"
		if strings.Contains(err.Error(), errCommandTimeout.Error()) || strings.Contains(err.Error(), errNoProgress.Error()) {
			reason = "steamcmd_no_progress_timeout"
			exitCode = "timeout"
		}
		if logSender != nil {
			logSender.Send(job.ID, []string{
				"shared update failed",
				fmt.Sprintf("reason=%s", reason),
				fmt.Sprintf("exit_code=%s", exitCode),
				fmt.Sprintf("last_output=%s", trimOutput(stripANSIString(output), 500)),
				fmt.Sprintf("shared update failed exit_error=%v run_as_user=%s steamcmd_path=%s shared_key=%s shared_server=%s", err, osUsername, steamCmdExecPath, sharedKey, sharedServer),
				"Job failed",
			}, nil)
		}
		_ = markSharedManifestFailed(manifestPath, err)
		return failureResult(job.ID, fmt.Errorf("SHARED_UPDATE_FAILED: %w", err))
	}

	now := time.Now().UTC().Format(time.RFC3339)
	mf.LastSuccessfulUpdateAt = now
	mf.Status = "ready"
	mf.FailureReason = ""
	_ = writeSharedManifest(manifestPath, *mf)

	return jobs.Result{JobID: job.ID, Status: "success", Completed: time.Now().UTC(), Output: map[string]string{
		"message":                   "shared update completed",
		"shared_key":                sharedKey,
		"shared_result":             "SHARED_UPDATE_SUCCESS",
		"shared_status":             "ready",
		"last_successful_update_at": now,
		"shared_server_path":        sharedServer,
		"manifest_path":             manifestPath,
		"install_log":               trimOutput(output, 4000),
	}}, nil
}

func resolveSteamAppID(payload map[string]any, command string) string {
	appID := strings.TrimSpace(payloadValue(payload, "steam_app_id"))
	if appID != "" {
		return appID
	}
	if m := steamAppUpdateRegex.FindStringSubmatch(command); len(m) > 1 {
		return strings.TrimSpace(m[1])
	}
	return ""
}

func normalizeSteamOutput(output string) string {
	clean := stripANSIString(output)
	lines := strings.Split(clean, "\n")
	norm := make([]string, 0, len(lines))
	for _, line := range lines {
		line = strings.Join(strings.Fields(strings.TrimSpace(line)), " ")
		if line != "" {
			norm = append(norm, line)
		}
	}
	return strings.Join(norm, "\n")
}

func steamCmdSuccessReason(output, steamAppID string) string {
	n := normalizeSteamOutput(output)
	if n == "" {
		return "steamcmd_no_output"
	}
	if steamAppID != "" {
		if strings.Contains(n, "Success! App '"+steamAppID+"' fully installed.") {
			return "fully_installed"
		}
		if strings.Contains(n, "Success! App '"+steamAppID+"' already up to date.") {
			return "already_up_to_date"
		}
	}
	if steamCmdInstallSucceeded(n, steamAppID) {
		return "success_message_detected"
	}
	return "missing_success_confirmation"
}

func sanitizeJobToken(jobID string) string {
	v := strings.Map(func(r rune) rune {
		if (r >= 'a' && r <= 'z') || (r >= 'A' && r <= 'Z') || (r >= '0' && r <= '9') || r == '_' || r == '-' {
			return r
		}
		return '_'
	}, strings.TrimSpace(jobID))
	if v == "" {
		return "unknown"
	}
	return v
}

func writeSteamCmdRunScript(path, installDir, login, appID, username string, validate bool) error {
	if strings.TrimSpace(appID) == "" {
		return errors.New("missing_app_update")
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		return fmt.Errorf("mkdir runscript dir: %w", err)
	}
	validateArg := ""
	if validate {
		validateArg = " validate"
	}
	if shellPathArgument(installDir) != installDir {
		installDir = strconv.Quote(installDir)
	}
	content := fmt.Sprintf("force_install_dir %s\nlogin %s\napp_update %s%s\nquit\n", installDir, login, appID, validateArg)
	if err := os.WriteFile(path, []byte(content), 0o644); err != nil {
		return err
	}
	if username != "" {
		if u, err := user.Lookup(username); err == nil {
			uid, _ := strconv.Atoi(u.Uid)
			gid, _ := strconv.Atoi(u.Gid)
			_ = os.Chown(filepath.Dir(path), uid, gid)
			_ = os.Chown(path, uid, gid)
		}
	}
	return nil
}

func resolveSteamCmdValidateFlag(payload map[string]any, mode string, fallback bool) bool {
	mode = strings.ToLower(strings.TrimSpace(mode))
	switch mode {
	case "reinstall":
		return true
	case "manual_update", "repair", "shared_update":
		if v, ok := payload["steamcmd_validate_on_manual_update"]; ok {
			return parseBool(v, true)
		}
		if v, ok := payload["steamcmd_validate_on_update"]; ok {
			return parseBool(v, true)
		}
		return true
	case "auto_update":
		if v, ok := payload["steamcmd_validate_on_auto_update"]; ok {
			return parseBool(v, false)
		}
		if v, ok := payload["steamcmd_validate_on_update"]; ok {
			return parseBool(v, false)
		}
		return fallback
	default:
		if v, ok := payload["steamcmd_validate_on_update"]; ok {
			return parseBool(v, fallback)
		}
		return fallback
	}
}

func isReadableByUser(username, path string) bool {
	cmd := exec.Command("runuser", "-u", username, "--", "test", "-r", path)
	return cmd.Run() == nil
}

func shellEscape(v string) string {
	return "'" + strings.ReplaceAll(v, "'", "'\"'\"'") + "'"
}

func validateSteamCmdCommand(command string) error {
	lower := strings.ToLower(command)
	if !strings.Contains(lower, "+force_install_dir") {
		return fmt.Errorf("missing_force_install_dir")
	}
	if !strings.Contains(lower, "+app_update") {
		return fmt.Errorf("missing_app_update")
	}
	if !strings.Contains(lower, "+quit") {
		return fmt.Errorf("missing_quit")
	}
	return nil
}

func resolveSteamCmdExecPath(steamCmdDir string) string {
	for _, candidate := range []string{
		filepath.Join(steamCmdDir, "steamcmd.sh"),
		filepath.Join(steamCmdDir, "linux64", "steamcmd"),
		filepath.Join(steamCmdDir, "linux32", "steamcmd"),
	} {
		if info, err := os.Stat(candidate); err == nil && !info.IsDir() {
			return candidate
		}
	}
	return ""
}

func markSharedManifestFailed(manifestPath string, reason error) error {
	mf, err := readSharedManifest(manifestPath)
	if err != nil {
		return err
	}
	mf.Status = "failed"
	mf.FailureReason = reason.Error()
	return writeSharedManifest(manifestPath, *mf)
}

func evaluateSharedInstallReuse(manifestPath, installTargetDir, action, command string, sharedSpecs []sharedPathSpec, payload map[string]any, sharedKey string) (sharedManifest, bool, error) {
	hash := fmt.Sprintf("%x", sha256.Sum256([]byte(command)))
	now := time.Now().UTC().Format(time.RFC3339)
	mf := sharedManifest{
		SharedKey:          sharedKey,
		TemplateID:         payloadValue(payload, "template_id"),
		TemplateName:       payloadValue(payload, "template_slug", "template_key", "game_key", "template_name"),
		CreatedAt:          now,
		UpdatedAt:          now,
		InstallCommandHash: hash,
		SharedPaths:        sharedSpecs,
	}
	if ex, err := readSharedManifest(manifestPath); err == nil {
		mf = *ex
	}
	if action == "install" && mf.Status == "ready" && mf.InstallCommandHash == hash {
		if _, err := os.Stat(installTargetDir); err == nil {
			return mf, true, nil
		}
	}
	if action == "update" {
		mf.Status = "updating"
	} else {
		mf.Status = "installing"
	}
	if err := writeSharedManifest(manifestPath, mf); err != nil {
		return mf, false, err
	}
	return mf, false, nil
}

func handleSniperAction(job jobs.Job, action string, logSender JobLogSender) (jobs.Result, func() error) {
	archiveSource, err := readStandaloneOfficialArchive(job.Payload)
	if err != nil {
		return failureResult(job.ID, err)
	}
	if err := verifyWineSharedRuntime(job.Payload); err != nil {
		return failureResult(job.ID, err)
	}
	if err := verifySteamWineTools(job.Payload); err != nil {
		return failureResult(job.ID, err)
	}
	instanceID := payloadValue(job.Payload, "instance_id")
	customerID := payloadValue(job.Payload, "customer_id")
	steamAppID := strings.TrimSpace(payloadValue(job.Payload, "steam_app_id"))
	installCommand := payloadValue(job.Payload, "install_command")
	updateCommand := payloadValue(job.Payload, "update_command")
	baseDir := payloadValue(job.Payload, "base_dir")
	serviceName := payloadValue(job.Payload, "service_name")
	startParams := payloadValue(job.Payload, "start_params")
	requiredPortsRaw := payloadValue(job.Payload, "required_ports")
	templateKey := payloadValue(job.Payload, "template_key", "game_key")
	switchingGame := job.Type == gameSwitchJobType
	cpuLimitValue := payloadValue(job.Payload, "cpu_limit")
	ramLimitValue := payloadValue(job.Payload, "ram_limit")
	autostart := parsePayloadBool(payloadValue(job.Payload, "autostart", "auto_start"), true)

	missing := missingValues([]requiredValue{
		{key: "instance_id", value: instanceID},
		{key: "customer_id", value: customerID},
		{key: "start_params", value: startParams},
		{key: "cpu_limit", value: cpuLimitValue},
		{key: "ram_limit", value: ramLimitValue},
	})
	if len(missing) > 0 {
		return jobs.Result{
			JobID:     job.ID,
			Status:    "failed",
			Output:    map[string]string{"message": "missing required values: " + strings.Join(missing, ", ")},
			Completed: time.Now().UTC(),
		}, nil
	}

	if baseDir == "" {
		baseDir = defaultInstanceBaseDir()
	}
	sharedSpecs, err := parseSharedPathSpecs(job.Payload)
	if err != nil {
		return failureResult(job.ID, err)
	}
	sharedContextActive := shouldUseSharedStorage(job.Payload, "sniper_"+action) && len(sharedSpecs) > 0
	sharedEnabled := sharedContextActive && action == "install"
	if serviceName == "" {
		serviceName = fmt.Sprintf("gs-%s", instanceID)
	}

	osUsername := buildInstanceUsername(customerID, instanceID)
	defaultHomeDir := fmt.Sprintf("%s/%s", strings.TrimRight(baseDir, "/"), osUsername)
	payloadInstallPath := strings.TrimSpace(payloadValue(job.Payload, "install_path", "instance_dir"))
	if payloadInstallPath == "" {
		payloadInstallPath = defaultHomeDir
	}
	userHomeDir, instanceDir, err := resolveGameserverDirectories(baseDir, payloadInstallPath, osUsername)
	if err != nil {
		return failureResult(job.ID, err)
	}
	var archiveBuild officialGameArchive
	if archiveSource != "" {
		installed, err := installedStandaloneOfficialArchive(instanceDir, archiveSource)
		if err != nil {
			return failureResult(job.ID, err)
		}
		switch {
		case action == "update" && installed.ID == "":
			// A pre-existing Steam installation keeps its original source.
			archiveSource = ""
		case action == "update":
			running, err := checkGameSwitchService(serviceName, instanceDir)
			if err != nil {
				return failureResult(job.ID, err)
			}
			if running {
				return failureResult(job.ID, errStandaloneArchiveRequiresStopped)
			}
		default:
			archiveBuild = installed
		}
		if archiveSource != "" {
			if err := validateStandaloneOfficialArchiveTarget(job.Payload); err != nil {
				return failureResult(job.ID, err)
			}
			startParams = standaloneOfficialArchiveStartup(archiveSource, job.Payload)
		}
	}
	allocatedPorts := parsePayloadPorts(job.Payload)
	templateValues := buildInstanceTemplateValues(userHomeDir, instanceDir, requiredPortsRaw, allocatedPorts, job.Payload)
	var renderedStartParams string
	prepareMinecraft := payloadValue(job.Payload, "minecraft_managed") == "true" || payloadValue(job.Payload, "minecraft_java_version") != ""
	if !prepareMinecraft {
		renderedStartParams, err = renderGameserverCommand(startParams, templateValues)
		if err != nil {
			return failureResult(job.ID, fmt.Errorf("start parameters: %w", err))
		}
	}
	if err := ensureGroup(osUsername); err != nil {
		return failureResult(job.ID, err)
	}
	if err := ensureUser(osUsername, osUsername, userHomeDir); err != nil {
		return failureResult(job.ID, err)
	}
	if err := prepareGameserverBaseDir(baseDir); err != nil {
		return failureResult(job.ID, err)
	}
	if err := ensureInstanceDir(userHomeDir); err != nil {
		return failureResult(job.ID, err)
	}
	if err := ensureInstanceDir(instanceDir); err != nil {
		return failureResult(job.ID, err)
	}
	uid, gid, err := lookupIDs(osUsername, osUsername)
	if err != nil {
		return failureResult(job.ID, err)
	}
	if err := os.Chown(userHomeDir, uid, gid); err != nil {
		return failureResult(job.ID, fmt.Errorf("chown %s: %w", userHomeDir, err))
	}
	if err := os.Chown(instanceDir, uid, gid); err != nil {
		return failureResult(job.ID, fmt.Errorf("chown %s: %w", instanceDir, err))
	}
	if switchingGame && isGameserverProfilePath(instanceDir) {
		// A newly created profile parent must be traversable by runuser.
		profileParent := filepath.Dir(instanceDir)
		if err := os.Chown(profileParent, uid, gid); err != nil {
			return failureResult(job.ID, fmt.Errorf("chown gameserver profiles directory: %w", err))
		}
	}
	if err := os.Chmod(userHomeDir, instanceDirMode); err != nil {
		return failureResult(job.ID, fmt.Errorf("chmod %s: %w", userHomeDir, err))
	}
	if err := os.Chmod(instanceDir, instanceDirMode); err != nil {
		return failureResult(job.ID, fmt.Errorf("chmod %s: %w", instanceDir, err))
	}

	installStarted := time.Now()
	if prepareMinecraft {
		if err := prepareManagedMinecraftInstall(instanceDir, osUsername, job.Payload, minecraftInstallProgress(job.ID, logSender)); err != nil {
			return failureResult(job.ID, err)
		}
		if err := ensureManagedMinecraftJava(job.Payload); err != nil {
			return failureResult(job.ID, err)
		}
		templateValues = buildInstanceTemplateValues(userHomeDir, instanceDir, requiredPortsRaw, allocatedPorts, job.Payload)
		renderedStartParams, err = renderGameserverCommand(startParams, templateValues)
		if err != nil {
			return failureResult(job.ID, fmt.Errorf("start parameters: %w", err))
		}
	}

	cpuLimit, err := parsePositiveInt(cpuLimitValue, "cpu_limit")
	if err != nil {
		return failureResult(job.ID, err)
	}
	ramLimit, err := parsePositiveInt(ramLimitValue, "ram_limit")
	if err != nil {
		return failureResult(job.ID, err)
	}

	var command string
	var steamCmdExecPath string
	if action == "install" {
		command = installCommand
	} else {
		command = updateCommand
	}
	if archiveSource != "" {
		command = ":" // Publisher installs run through the private archive path.
	}

	usesSteamCmd := false
	if command == "" {
		steamCmdExecPath = "$STEAMCMD_EXEC"
		command = buildSteamCmdCommand(steamCmdExecPath, instanceDir, steamAppID, action == "install")
		usesSteamCmd = true
	}

	if command == "" {
		return jobs.Result{
			JobID:     job.ID,
			Status:    "failed",
			Output:    map[string]string{"message": "no install or update command configured"},
			Completed: time.Now().UTC(),
		}, nil
	}

	requestedCommand := command
	renderedCommand, err := renderGameserverCommand(command, templateValues)
	if err != nil {
		return failureResult(job.ID, err)
	}

	command = renderedCommand
	command = stripWineBootstrap(command)
	command = normalizeSteamCmdInstallDir(command, instanceDir)

	if !usesSteamCmd && steamcmdCommandRegex.MatchString(command) {
		usesSteamCmd = true
		steamCmdExecPath = "$STEAMCMD_EXEC"
		command = replaceSteamCmdExecutable(command, steamCmdExecPath)
	}

	installRoot := instanceDir
	installRootSource := "existing_instance"
	installTargetDir := installRoot
	runtimeRoot := instanceDir
	sharedInstallRoot := ""
	sharedKey := ""
	gameType, gameTypeSource := resolveGameType(job.Payload)
	sharedRuntimeMode := strings.ToLower(strings.TrimSpace(payloadValue(job.Payload, "shared_runtime_mode")))
	sharedRuntimeModeEffective := sharedRuntimeMode
	if strings.Contains(gameType, "minecraft") {
		sharedRuntimeModeEffective = "none"
	}
	if sharedEnabled {
		if gameType == "" {
			return failureResult(job.ID, errors.New("game_type_missing"))
		}
		if sharedRuntimeMode == "" || sharedRuntimeMode == "none" {
			return failureResult(job.ID, errors.New("shared_runtime_mode_missing"))
		}
	}
	sharedRuntimeSupported := !strings.Contains(gameType, "minecraft") && sharedRuntimeMode != "none"
	if sharedEnabled && !sharedRuntimeSupported {
		if logSender != nil && job.ID != "" {
			logSender.Send(job.ID, []string{"shared_runtime_supported=false", fmt.Sprintf("game_type=%s", gameType), fmt.Sprintf("game_type_source=%s", gameTypeSource), fmt.Sprintf("shared_runtime_mode=%s", sharedRuntimeMode), fmt.Sprintf("shared_runtime_mode_effective=%s", sharedRuntimeModeEffective)}, nil)
		}
		sharedEnabled = false
	}
	if action == "update" {
		installTargetDir = installRoot
		if logSender != nil && job.ID != "" {
			logSender.Send(job.ID, []string{"shared_runtime_validation_required=false", "runtime_prepare_required=false", "shared_context_active=false"}, nil)
		}
	}

	if sharedEnabled {
		k, err := buildSharedKey(job.Payload)
		if err != nil {
			return failureResult(job.ID, err)
		}
		if strings.TrimSpace(k) == "" {
			return failureResult(job.ID, errors.New("shared_key_missing"))
		}
		sharedKey = k
		commandWorkDir, prepErr := prepareSharedStoragePermissions(baseDir, sharedKey, osUsername)
		if prepErr != nil {
			return failureResult(job.ID, prepErr)
		}
		installTargetDir = commandWorkDir
		sharedInstallRoot = commandWorkDir
		if logSender != nil && job.ID != "" {
			logSender.Send(job.ID, []string{
				fmt.Sprintf("shared_root created/prepared: %s", filepath.Join(baseDir, "Shared")),
				fmt.Sprintf("shared_server owner set: %s", installTargetDir),
				fmt.Sprintf("command_work_dir: %s", installTargetDir),
				fmt.Sprintf("osUsername: %s", osUsername),
			}, nil)
		}
		if err := os.MkdirAll(installTargetDir, instanceDirMode); err != nil {
			return failureResult(job.ID, err)
		}
	}

	if logSender != nil && job.ID != "" {
		if action != "update" {
			logSharedValidationState(logSender, job.ID, "sniper_"+action, job.Payload, sharedSpecs, sharedEnabled, installTargetDir)
		}
		logSender.Send(job.ID, []string{
			fmt.Sprintf("game_type=%s", gameType),
			fmt.Sprintf("game_type_source=%s", gameTypeSource),
			fmt.Sprintf("shared_runtime_mode=%s", sharedRuntimeMode),
			fmt.Sprintf("shared_runtime_mode_effective=%s", sharedRuntimeModeEffective),
			fmt.Sprintf("steam_app_id=%s", steamAppID),
			fmt.Sprintf("template_id=%s", payloadValue(job.Payload, "template_id")),
			fmt.Sprintf("user_home_dir=%s", userHomeDir),
			fmt.Sprintf("legacy_instance_dir=%s", defaultHomeDir),
			fmt.Sprintf("game_dir=%s", instanceDir),
			fmt.Sprintf("instance_dir=%s", instanceDir),
			fmt.Sprintf("template_INSTANCE_DIR=%s", templateValues["INSTANCE_DIR"]),
			fmt.Sprintf("effective_install_dir=%s", installTargetDir),
			fmt.Sprintf("shared_server_dir=%s", sharedInstallRoot),
		}, nil)
		for i, sp := range sharedSpecs {
			logSender.Send(job.ID, []string{fmt.Sprintf("shared_paths[%d]: source=%s target=%s mode=%s exclude=%v", i, sp.Source, sp.Target, sp.Mode, sp.Exclude)}, nil)
		}
		for _, legacyName := range []string{"srcds_run", "steamapps", "left4dead2", "bin", "platform"} {
			legacyPath := filepath.Join(userHomeDir, legacyName)
			if info, statErr := os.Stat(legacyPath); statErr == nil {
				logSender.Send(job.ID, []string{fmt.Sprintf("legacy_home_install_artifact_detected path=%s is_dir=%t", legacyPath, info.IsDir())}, nil)
			}
		}
	}
	if sharedEnabled {
		for _, sp := range sharedSpecs {
			switch strings.ToLower(strings.TrimSpace(sp.Mode)) {
			case "symlink", "shared_tree", "legacy_symlink":
				return failureResult(job.ID, errors.New("shared_runtime_legacy_removed"))
			}
		}
	}

	command = normalizeSteamCmdInstallDir(command, installTargetDir)
	command = withWineWindowsSteamPlatform(command, job.Payload)
	var depotResult gameDepotCacheResult
	var archiveCommitted, archiveStarted bool
	if archiveSource != "" && archiveBuild.ID == "" {
		pool := filepath.Dir(userHomeDir)
		build, stage, err := stageStandaloneOfficialArchive(job, pool, archiveSource, -1, -1, logSender)
		if err != nil {
			return failureResult(job.ID, err)
		}
		if !switchingGame {
			if err := ensureStandaloneOfficialInstallStopped(serviceName); err != nil {
				_ = os.RemoveAll(stage)
				return failureResult(job.ID, err)
			}
		}
		finish, err := activateStandaloneOfficialArchive(pool, instanceDir, stage, archiveSource, uid, gid)
		if finish == nil {
			_ = os.RemoveAll(stage)
		} else {
			defer func() {
				if !archiveCommitted && archiveStarted {
					if err := stopGameserverForReinstall(serviceName); err != nil {
						log.Printf("retaining publisher archive staging directory %s: %v", stage, err)
						return
					}
				}
				finish(archiveCommitted)
			}()
		}
		if err != nil {
			return failureResult(job.ID, err)
		}
		archiveBuild = build
	}
	recipe, _ := readGameDepotRecipe(job.Payload)
	canUseDepot := archiveSource == "" && action == "install" && (usesSteamCmd || recipe.Source != "") && !sharedEnabled && !prepareMinecraft
	if gameDepotRequiresReflink(job.Payload) && !canUseDepot {
		return failureResult(job.ID, errors.New("required shared gameserver storage cannot use this installation path"))
	}
	if canUseDepot {
		depotResult, err = installFromGameDepotCache(job, filepath.Dir(userHomeDir), instanceDir, uid, gid, logSender)
		if err != nil {
			return failureResult(job.ID, err)
		}
	}
	if depotResult.buildID == "" && !sharedContextActive {
		command, err = resolveLegacyFiveMArchiveCommand(job.Payload, requestedCommand, command)
		if err != nil {
			return failureResult(job.ID, err)
		}
	}
	commandWorkDir := instanceDir
	if sharedEnabled {
		commandWorkDir = installTargetDir
	}
	if logSender != nil && job.ID != "" {
		logSender.Send(job.ID, []string{fmt.Sprintf("command_work_dir=%s", commandWorkDir)}, nil)
	}
	installSnippet := ""
	postInstallSnippet := ""
	if usesSteamCmd && depotResult.buildID == "" {
		steamCmdDir := instanceDirSteamCmdDir(commandWorkDir)
		installSnippet = steamCmdInstallSnippet(steamCmdDir)
		postInstallSnippet = steamCmdClientSnippet(steamCmdDir, installTargetDir)
		steamDumpDir := filepath.Join(installTargetDir, ".steam-dumps")
		if err := prepareSteamDumpDir(job.ID, logSender, osUsername, steamDumpDir); err != nil {
			return failureResult(job.ID, err)
		}
		installSnippet += fmt.Sprintf("export TMPDIR=%s; ", shellEscape(steamDumpDir))
	}
	shellCmd := buildSniperInstallShellCommand(commandWorkDir, command, installSnippet, postInstallSnippet)
	runScriptPath := ""
	steamCmdExecPath = ""
	if sharedEnabled && usesSteamCmd {
		steamCmdValidate := resolveSteamCmdValidateFlag(job.Payload, "manual_update", true)
		steamCmdExecPath = resolveSteamCmdExecPath(instanceDirSteamCmdDir(installTargetDir))
		if steamCmdExecPath == "" {
			steamCmdExecPath = "$STEAMCMD_EXEC"
		}
		login := "anonymous"
		if m := steamLoginRegex.FindStringSubmatch(command); len(m) > 1 {
			login = strings.Trim(strings.TrimSpace(m[1]), `"'`)
		}
		steamAppID = resolveSteamAppID(job.Payload, command)
		runScriptPath = filepath.Join(installTargetDir, ".update", fmt.Sprintf("install_%s.txt", sanitizeJobToken(job.ID)))
		if err := writeSteamCmdRunScript(runScriptPath, installTargetDir, login, steamAppID, osUsername, steamCmdValidate); err != nil {
			return failureResult(job.ID, err)
		}
		shellCmd = buildSniperInstallShellCommand(commandWorkDir, fmt.Sprintf("%s +runscript %s", steamCmdExecutableArgument(steamCmdExecPath), shellEscape(runScriptPath)), installSnippet, postInstallSnippet)
	}

	sharedResult := ""
	sharedManifestFile := ""
	if sharedEnabled {
		lockRelease, err := acquireSharedStorageLockWithTimeout(sharedLockPath(baseDir, sharedKey), 2*time.Minute)
		if err != nil {
			return failureResult(job.ID, err)
		}
		defer lockRelease()
		manifestPath := sharedManifestPath(baseDir, sharedKey)
		sharedManifestFile = manifestPath
		_, reuse, err := evaluateSharedInstallReuse(manifestPath, installTargetDir, action, command, sharedSpecs, job.Payload, sharedKey)
		if err != nil {
			return failureResult(job.ID, fmt.Errorf("shared manifest prepare failed: %w", err))
		}
		if reuse {
			sharedResult = "SHARED_INSTALL_REUSED"
		}
	}
	markSharedFailure := func(err error) {
		if sharedEnabled && sharedManifestFile != "" && err != nil {
			_ = markSharedManifestFailed(sharedManifestFile, err)
		}
	}

	if logSender != nil && job.ID != "" {
		maskedInstall := maskSensitiveValues(command, templateValues)
		if steamAppID == "" {
			logSender.Send(job.ID, []string{"steam_app_id_missing"}, nil)
		}
		logSender.Send(job.ID, []string{
			fmt.Sprintf("job_type=normal_%s", action),
			fmt.Sprintf("install_root=%s", installRoot),
			fmt.Sprintf("runtime_root=%s", runtimeRoot),
			fmt.Sprintf("shared_install_root=%s", sharedInstallRoot),
			fmt.Sprintf("install_root_source=%s", installRootSource),
			fmt.Sprintf("force_install_dir=%s", installTargetDir),
			fmt.Sprintf("command_work_dir=%s", commandWorkDir),
			fmt.Sprintf("shared_enabled=%t", sharedEnabled),
			fmt.Sprintf("shared_context_active=%t", sharedContextActive),
			fmt.Sprintf("shared_runtime_validation_required=%t", action != "update"),
			fmt.Sprintf("runtime_prepare_required=%t", action != "update"),
			fmt.Sprintf("sniper %s starting (steam_app_id=%s uses_steamcmd=%t command=%s)", action, steamAppID, usesSteamCmd, maskedInstall),
			fmt.Sprintf("rendered_install_command=%s", maskedInstall),
		}, nil)
		if sharedEnabled && usesSteamCmd {
			steamCmdValidate := resolveSteamCmdValidateFlag(job.Payload, "manual_update", true)
			st, stErr := os.Stat(steamCmdExecPath)
			_, rstErr := os.Stat(runScriptPath)
			logSender.Send(job.ID, []string{
				fmt.Sprintf("steamcmd_exec_resolved=%s", steamCmdExecPath),
				fmt.Sprintf("steamcmd_exists=%t", stErr == nil),
				fmt.Sprintf("steamcmd_executable=%t", stErr == nil && st.Mode()&0o111 != 0),
				fmt.Sprintf("runscript_path=%s", runScriptPath),
				fmt.Sprintf("runscript_exists=%t", rstErr == nil),
				fmt.Sprintf("steamcmd_validate=%t", steamCmdValidate),
				fmt.Sprintf("steamcmd_update_command=%s", maskSensitiveValues(fmt.Sprintf("%s +runscript %s", steamCmdExecPath, runScriptPath), templateValues)),
			}, nil)
		}
	}

	output := ""
	if archiveSource == "" && depotResult.buildID == "" && (!sharedEnabled || action != "install" || sharedResult != "SHARED_INSTALL_REUSED") {
		var err error
		if logSender != nil && job.ID != "" {
			logSender.Send(job.ID, []string{"command started: runuser", "command_started=true"}, nil)
		}
		output, err = runCommandOutputAsUserWithLogs(osUsername, shellCmd, job.ID, logSender)
		if err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, err)
		}
	}
	if usesSteamCmd && depotResult.buildID == "" {
		for attempts := 0; attempts < steamCmdRetryLimit && shouldRetrySteamCmd(output, steamAppID); attempts++ {
			retryOutput, retryErr := runCommandOutputAsUserWithLogs(osUsername, shellCmd, job.ID, logSender)
			if retryErr != nil {
				markSharedFailure(retryErr)
				return failureResult(job.ID, retryErr)
			}
			if retryOutput != "" {
				if output != "" {
					output = output + "\n" + retryOutput
				} else {
					output = retryOutput
				}
			}
		}
	}
	if sharedEnabled {
		if err := copyNonSharedFromServer(installTargetDir, instanceDir, sharedSpecs); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, fmt.Errorf("SHARED_INSTALL_FAILED: %w", err))
		}
		if err := applySharedPaths(instanceDir, installTargetDir, sharedSpecs); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, fmt.Errorf("INSTANCE_LINK_FAILED: %w", err))
		}
		if err := prepareSteamClientRuntimeLinks(installTargetDir, instanceDir, osUsername); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, fmt.Errorf("STEAM_RUNTIME_LINK_FAILED: %w", err))
		}
		if err := ensureSharedStartScript(instanceDir, installTargetDir, osUsername, resolveStartScriptName(job.Payload, templateValues, isCS2Template(job.Payload, templateValues))); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, fmt.Errorf("STARTSCRIPT_MISSING: %w", err))
		}
		if err := validateSharedInstanceLayout(instanceDir, installTargetDir, sharedSpecs, isCS2Template(job.Payload, templateValues)); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, fmt.Errorf("SHARED_INSTANCE_PREPARE_FAILED: %w", err))
		}
		manifestPath := sharedManifestPath(baseDir, sharedKey)
		if mf, err := readSharedManifest(manifestPath); err == nil {
			mf.Status = "ready"
			mf.FailureReason = ""
			now := time.Now().UTC().Format(time.RFC3339)
			if action == "install" {
				mf.LastSuccessfulInstallAt = now
			}
			if action == "update" {
				mf.LastSuccessfulUpdateAt = now
				sharedResult = "SHARED_INSTALL_UPDATED"
			}
			if sharedResult == "" {
				sharedResult = "SHARED_INSTALL_CREATED"
			}
			_ = writeSharedManifest(manifestPath, *mf)
		}
	}
	if usesSteamCmd && depotResult.buildID == "" {
		steamCmdSuccess := steamCmdInstallSucceeded(normalizeSteamOutput(output), steamAppID)
		steamCmdReason := steamCmdSuccessReason(output, steamAppID)
		if logSender != nil && job.ID != "" {
			noValidate := steamCmdReason == "already_up_to_date" && !resolveSteamCmdValidateFlag(job.Payload, "manual_update", true)
			logSender.Send(job.ID, []string{
				"command_exit_code=0",
				fmt.Sprintf("steamcmd_stdout_size=%d", len(strings.TrimSpace(output))),
				"steamcmd_stderr_size=0",
				fmt.Sprintf("steamcmd_success_detected=%t", steamCmdSuccess),
				fmt.Sprintf("steamcmd_success_reason=%s", steamCmdReason),
				fmt.Sprintf("steamcmd_no_validate_performed=%t", noValidate),
			}, nil)
		}
		if strings.TrimSpace(normalizeSteamOutput(output)) == "" {
			markSharedFailure(errors.New("steamcmd_no_output"))
			return failureResult(job.ID, errors.New("steamcmd_no_output"))
		}
		if err := steamCmdInstallError(output, steamAppID); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, fmt.Errorf("steamcmd_failed: %w", err))
		}
	}

	if err := ensureMinecraftEula(instanceDir, job.Payload); err != nil {
		markSharedFailure(err)
		return failureResult(job.ID, fmt.Errorf("eula: %w", err))
	}
	if err := ensureMinecraftServerProperties(instanceDir, job.Payload); err != nil {
		markSharedFailure(err)
		return failureResult(job.ID, fmt.Errorf("server.properties: %w", err))
	}
	if err := ensureSevenDaysToDiePorts(instanceDir, job.Payload); err != nil {
		markSharedFailure(err)
		return failureResult(job.ID, fmt.Errorf("serverconfig.xml: %w", err))
	}
	if err := ensureFiveMConfig(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, fmt.Errorf("server.cfg: %w", err))
	}
	if action != "update" || !usesWindroseWineConfig(job.Payload) {
		if err := ensureWindroseSharedConfig(instanceDir, job.Payload); err != nil {
			return failureResult(job.ID, fmt.Errorf("ServerDescription.json: %w", err))
		}
	}
	if err := ensureBohemiaSharedConfig(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, err)
	}
	if err := verifySteamWineExecutable(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, err)
	}
	if err := ensureEnshroudedWineConfig(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, err)
	}
	if err := ensureVRisingWineConfig(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, err)
	}

	isCS2 := isCS2Template(job.Payload, templateValues)
	if isCS2 && action == "update" {
		if err := reapplyCS2MetamodSearchPath(instanceDir); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, fmt.Errorf("restore MetaMod in gameinfo.gi after CS2 update: %w", err))
		}
	}
	startScriptName := resolveStartScriptName(job.Payload, templateValues, isCS2)
	generatedStartScriptPath := ""
	if strings.EqualFold(startScriptName, "start.sh") {
		generatedStartScriptPath = filepath.Join(instanceDir, "start.sh")
	}
	expectedStartExecutablePath, validationMode, validationRequired, resolveErr := resolveExpectedStartExecutable(instanceDir, renderedStartParams, generatedStartScriptPath)
	if resolveErr != nil {
		markSharedFailure(resolveErr)
		return failureResult(job.ID, resolveErr)
	}
	log.Printf("template_id=%s template_key=%s template_slug=%s game_key=%s template_name=%s steam_app_id=%s is_cs2_template=%t start_command_raw=%s rendered_start_command=%s rendered_start_params=%s start_script_name=%s start_script_path=%s generated_start_script_path=%s expected_start_executable_path=%s start_validation_mode=%s start_validation_required=%t game_dir=%s",
		strings.TrimSpace(payloadValue(job.Payload, "template_id")),
		strings.TrimSpace(payloadValue(job.Payload, "template_key")),
		strings.TrimSpace(payloadValue(job.Payload, "template_slug")),
		strings.TrimSpace(payloadValue(job.Payload, "game_key")),
		strings.TrimSpace(payloadValue(job.Payload, "template_name")),
		strings.TrimSpace(payloadValue(job.Payload, "steam_app_id")),
		isCS2,
		maskSensitiveValues(startParams, templateValues),
		maskSensitiveValues(renderedStartParams, templateValues),
		maskSensitiveValues(renderedStartParams, templateValues),
		startScriptName,
		strings.TrimSpace(payloadValue(job.Payload, "start_script_path")),
		generatedStartScriptPath,
		expectedStartExecutablePath,
		validationMode,
		validationRequired,
		instanceDir,
	)
	if validationRequired && expectedStartExecutablePath == "" && !isCS2 {
		err := fmt.Errorf("START_CONFIG_MISSING template=%s game_key=%s", strings.TrimSpace(payloadValue(job.Payload, "template_key")), strings.TrimSpace(payloadValue(job.Payload, "game_key")))
		markSharedFailure(err)
		return failureResult(job.ID, err)
	}
	scriptExists, scriptExecutable, scriptErr := validateSniperStartExecutablePath(instanceDir, expectedStartExecutablePath, job.Payload)
	if scriptErr != nil {
		markSharedFailure(scriptErr)
		return failureResult(job.ID, scriptErr)
	}
	if validationRequired && !scriptExists && strings.EqualFold(filepath.Base(expectedStartExecutablePath), "start.sh") && strings.TrimSpace(renderedStartParams) != "" {
		if strings.ContainsAny(renderedStartParams, "\n\r") {
			markSharedFailure(fmt.Errorf("start params must not contain newlines"))
			return failureResult(job.ID, fmt.Errorf("start params must not contain newlines"))
		}
		generated := []byte("#!/bin/bash\ncd " + shellEscape(instanceDir) + "\nexec " + renderedStartParams + "\n")
		if err := os.WriteFile(expectedStartExecutablePath, generated, instanceFileMode); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, err)
		}
		_ = os.Chmod(expectedStartExecutablePath, 0o755)
		if uid, gid, err := lookupIDs(osUsername, osUsername); err == nil {
			_ = os.Chown(expectedStartExecutablePath, uid, gid)
		}
		scriptExists, scriptExecutable, scriptErr = validateSniperStartExecutablePath(instanceDir, expectedStartExecutablePath, job.Payload)
		if scriptErr != nil {
			markSharedFailure(scriptErr)
			return failureResult(job.ID, scriptErr)
		}
		validationMode = "generated_script"
	}
	if validationRequired && expectedStartExecutablePath != "" && (!scriptExists || !scriptExecutable) {
		userHomeExecutablePath := filepath.Join(userHomeDir, filepath.Base(expectedStartExecutablePath))
		if strings.HasPrefix(expectedStartExecutablePath, filepath.Clean(instanceDir)+string(os.PathSeparator)) {
			if info, statErr := os.Stat(userHomeExecutablePath); statErr == nil && !info.IsDir() {
				err := fmt.Errorf("INSTALL_DIR_MISMATCH expected=%s actual=%s", instanceDir, userHomeDir)
				markSharedFailure(err)
				return failureResult(job.ID, err)
			}
		}
		err := fmt.Errorf("START_EXECUTABLE_MISSING path=%s mode=%s template=%s", expectedStartExecutablePath, validationMode, strings.TrimSpace(payloadValue(job.Payload, "template_key")))
		markSharedFailure(err)
		return failureResult(job.ID, err)
	}
	if !validationRequired {
		log.Printf("start_validation_skipped mode=%s", validationMode)
	}
	if isWindroseTemplate(job.Payload, renderedStartParams) {
		log.Printf("windrose_start_command=%s", maskSensitiveValues(renderedStartParams, templateValues))
		if err := runWindrosePreflight(instanceDir, job.Payload, renderedStartParams); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, err)
		}
	}
	startScriptPath, err := writeStartScriptInGameDir(gameserverScriptHome(userHomeDir, instanceDir), instanceDir, renderedStartParams)
	if err != nil {
		markSharedFailure(err)
		return failureResult(job.ID, err)
	}

	unitPath := filepath.Join("/etc/systemd/system", fmt.Sprintf("%s.service", serviceName))
	unitContent := systemdUnitTemplate(serviceName, osUsername, instanceDir, instanceDir, startScriptPath, "", cpuLimit, ramLimit)
	unitContent = withDepotGameStopSignal(unitContent, job)
	unitContent = withStandaloneOfficialStopSignal(unitContent, archiveSource)
	unitContent, err = addMinecraftSystemdPreflight(unitContent, instanceDir, osUsername, job.Payload)
	if err != nil {
		return failureResult(job.ID, err)
	}
	if switchingGame {
		// Finish target preparation before stopping the current game or publishing its replacement.
		if err := chownInstanceTreeNoFollow(instanceDir, osUsername, filepath.Join(instanceDir, gameserverProfilesDirectory)); err != nil {
			return failureResult(job.ID, err)
		}
	} else {
		if err := os.WriteFile(unitPath, []byte(unitContent), instanceFileMode); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, fmt.Errorf("write systemd unit: %w", err))
		}
		if err := runCommand("systemctl", "daemon-reload"); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, err)
		}
	}
	if autostart {
		_ = runCommand("systemctl", "enable", serviceName)
	}
	if action != "install" {
		if err := validateBinaryExists(instanceDir, renderedStartParams); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, err)
		}
		archiveStarted = archiveSource != ""
		if err := runCommand("systemctl", "start", serviceName); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, err)
		}
		restartAt := time.Now().UTC()
		if err := ensureServiceActive(serviceName, restartAt); err != nil {
			markSharedFailure(err)
			log.Printf("service_health_status=unhealthy service_name=%s", serviceName)
			return failureResult(job.ID, fmt.Errorf("service_unhealthy_after_update: %w", err))
		}
		log.Printf("service_health_status=healthy service_name=%s", serviceName)
	}

	if !switchingGame {
		if err := chownInstanceTreeNoFollow(instanceDir, osUsername); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, err)
		}
		if err := chownInstanceTreeNoFollow(userHomeDir, osUsername); err != nil {
			markSharedFailure(err)
			return failureResult(job.ID, err)
		}
	}

	maskedCommand := maskSensitiveValues(renderedStartParams, templateValues)
	log.Printf("instance=%s template=%s start_command=%s start_script_path=%s", instanceID, templateKey, maskedCommand, startScriptPath)

	buildID, version := extractBuildInfo(output)
	if archiveBuild.ID != "" {
		buildID, version = archiveBuild.ID, archiveBuild.Version
	}
	if payloadValue(job.Payload, "minecraft_managed") == "true" {
		buildID = payloadValue(job.Payload, "minecraft_build")
		version = payloadValue(job.Payload, "minecraft_version")
	}
	resultOutput := map[string]string{
		"message":           "sniper " + action + " completed",
		"java_version":      payloadValue(job.Payload, "minecraft_java_version"),
		"start_script_path": startScriptPath,
		"service_name":      serviceName,
		"cpu_limit":         strconv.Itoa(cpuLimit),
		"ram_limit":         strconv.Itoa(ramLimit),
		"autostart":         strconv.FormatBool(autostart),
	}
	if trimmed := trimOutput(output, 4000); trimmed != "" {
		resultOutput["install_log"] = trimmed
	}
	if buildID != "" {
		resultOutput["build_id"] = buildID
	}
	if version != "" {
		resultOutput["version"] = version
	}
	depotResult.apply(resultOutput)
	if sharedResult != "" {
		resultOutput["shared_result"] = sharedResult
		resultOutput["shared_key"] = sharedKey
	}
	if switchingGame {
		resultOutput["install_path"] = instanceDir
		resultOutput["template_id"] = payloadValue(job.Payload, "template_id")
		resultOutput["status"] = "stopped"
		if err := activateGameSwitchUnit(unitPath, serviceName, payloadValue(job.Payload, "source_install_path"), instanceDir, []byte(unitContent), resultOutput); err != nil {
			return failureResult(job.ID, err)
		}
	}
	if action == "install" {
		system.ReleaseInstalledFilesFromPageCache(filepath.Dir(userHomeDir), instanceDir, installStarted)
	}
	archiveCommitted = true

	return jobs.Result{
		JobID:     job.ID,
		Status:    "success",
		Output:    resultOutput,
		Completed: time.Now().UTC(),
	}, nil
}

func isCS2Template(payload map[string]any, templateValues map[string]string) bool {
	candidates := []string{
		strings.ToLower(strings.TrimSpace(payloadValue(payload, "game_key"))),
		strings.ToLower(strings.TrimSpace(payloadValue(payload, "template_key"))),
		strings.ToLower(strings.TrimSpace(payloadValue(payload, "template_slug"))),
		strings.ToLower(strings.TrimSpace(payloadValue(payload, "steam_app_id"))),
		strings.ToLower(strings.TrimSpace(payloadValue(payload, "template_name"))),
		strings.ToLower(strings.TrimSpace(templateValues["GAME_KEY"])),
		strings.ToLower(strings.TrimSpace(templateValues["TEMPLATE_KEY"])),
		strings.ToLower(strings.TrimSpace(templateValues["TEMPLATE_SLUG"])),
		strings.ToLower(strings.TrimSpace(templateValues["STEAM_APP_ID"])),
		strings.ToLower(strings.TrimSpace(templateValues["TEMPLATE_NAME"])),
	}
	for _, c := range candidates {
		switch c {
		case "cs2", "730", "counter-strike 2", "counter strike 2":
			return true
		}
	}
	return false
}

func resolveStartScriptName(payload map[string]any, templateValues map[string]string, isCS2 bool) string {
	for _, key := range []string{"start_script", "game_script", "server_script"} {
		if v := strings.TrimSpace(payloadValue(payload, key)); v != "" {
			return filepath.Base(v)
		}
	}
	if cmd := strings.TrimSpace(templateValues["START_COMMAND"]); cmd != "" {
		first := commandWords(cmd)
		if len(first) > 0 && strings.HasSuffix(first[0], ".sh") {
			return filepath.Base(first[0])
		}
	}
	if isCS2 {
		return "cs2.sh"
	}
	return ""
}

func startExecutableToken(command string) string {
	words := commandWords(command)
	// Recognize a simple command with an environment prefix. Leave compound
	// shell scripts to Bash, since their working directory can change.
	if runtime.GOOS != "windows" && len(words) > 0 && isShellAssignmentToken(words[0]) {
		for len(words) > 0 && isShellAssignmentToken(words[0]) {
			words = words[1:]
		}
		if len(words) > 0 && words[0] == "exec" {
			words = words[1:]
			if len(words) > 0 && words[0] == "--" {
				words = words[1:]
			}
		}
	}
	if len(words) == 0 {
		return ""
	}
	return strings.Trim(words[0], `"'`)
}

func resolveExecutableCandidatePath(gameDir, value string) (string, string, bool) {
	first := startExecutableToken(value)
	if first == "" || strings.HasPrefix(first, "-") || strings.ContainsAny(first, "|&;<>(){}") {
		return "", "", false
	}
	base := strings.ToLower(filepath.Base(first))
	switch base {
	case "bash", "sh", "zsh", "env", "runuser", "screen", "tmux":
		return "", "shell_command", true
	}
	if filepath.IsAbs(first) {
		return filepath.Clean(first), "direct_binary", true
	}
	if strings.HasPrefix(first, "./") {
		return filepath.Clean(filepath.Join(gameDir, strings.TrimPrefix(first, "./"))), "direct_binary", true
	}
	if strings.Contains(first, "/") || strings.Contains(first, ".") || strings.HasSuffix(first, "_run") || strings.HasPrefix(first, "srcds") || strings.HasPrefix(first, "server") {
		return filepath.Clean(filepath.Join(gameDir, first)), "direct_binary", true
	}
	return "", "", false
}

func resolveExpectedStartExecutable(gameDir string, renderedStartCommand string, generatedStartScriptPath string) (path string, mode string, required bool, err error) {
	if p := strings.TrimSpace(generatedStartScriptPath); p != "" {
		return filepath.Clean(p), "generated_script", true, nil
	}
	if candidate, candidateMode, ok := resolveExecutableCandidatePath(gameDir, renderedStartCommand); ok {
		if candidateMode == "shell_command" {
			return "", "shell_command", false, nil
		}
		return candidate, "direct_binary", true, nil
	}
	return "", "shell_command", false, nil
}

func validateSniperStartExecutablePath(gameDir, expectedPath string, payload map[string]any) (bool, bool, error) {
	// Managed Java is provisioned and version-checked before start validation.
	// Allow only that exact runtime, never arbitrary executables outside gameDir.
	majorText := payloadValue(payload, "minecraft_java_version")
	major, err := strconv.Atoi(majorText)
	channel := payloadValue(payload, "minecraft_channel")
	javaChannel := channel == "vanilla" || channel == "paper" || channel == "spigot" || channel == "bungeecord"
	allowManagedJava := payloadValue(payload, "minecraft_managed") == "true" &&
		javaChannel &&
		err == nil && supportedMinecraftJava(major) &&
		filepath.IsAbs(expectedPath) &&
		filepath.Clean(expectedPath) == managedMinecraftJavaBinaryPath(majorText) &&
		filepath.Clean(expectedPath) == payloadValue(payload, "java_bin")
	return validateExpectedStartExecutablePath(gameDir, expectedPath, allowManagedJava)
}

func validateExpectedStartExecutablePath(gameDir, expectedPath string, allowExternal bool) (bool, bool, error) {
	if strings.TrimSpace(expectedPath) == "" {
		return false, false, nil
	}
	cleanResolved := filepath.Clean(expectedPath)
	if !allowExternal {
		if rel, err := filepath.Rel(gameDir, cleanResolved); err == nil && (rel == ".." || strings.HasPrefix(rel, ".."+string(os.PathSeparator))) {
			return false, false, fmt.Errorf("START_EXECUTABLE_OUTSIDE_GAME_DIR path=%s game_dir=%s", cleanResolved, gameDir)
		}
	}
	st, err := os.Lstat(cleanResolved)
	if err != nil {
		if os.IsNotExist(err) {
			return false, false, nil
		}
		return false, false, err
	}
	if st.Mode()&os.ModeSymlink != 0 {
		targetInfo, err := os.Stat(cleanResolved)
		if err != nil {
			if os.IsNotExist(err) {
				return false, false, nil
			}
			return false, false, err
		}
		execOk := targetInfo.Mode()&0o111 != 0
		return true, execOk, nil
	}
	execOk := st.Mode()&0o111 != 0
	return true, execOk, nil
}
func ensureSharedStartScript(gameDir, sharedServer, osUsername, scriptName string) error {
	if strings.TrimSpace(scriptName) == "" {
		scriptName = "start.sh"
	}
	src := filepath.Join(sharedServer, "game", filepath.Base(scriptName))
	if _, err := os.Stat(src); err != nil {
		if os.IsNotExist(err) {
			return fmt.Errorf("missing %s", src)
		}
		return err
	}
	dst := filepath.Join(gameDir, filepath.Base(scriptName))
	if err := copyPathRecursive(src, dst); err != nil {
		return err
	}
	if err := os.Chmod(dst, 0o755); err != nil {
		return err
	}
	uid, gid, err := lookupIDs(osUsername, osUsername)
	if err == nil {
		_ = os.Chown(dst, uid, gid)
	}
	return nil
}

func validateSharedInstanceLayout(gameDir, sharedServer string, specs []sharedPathSpec, cs2Template bool) error {
	for _, sp := range specs {
		target := filepath.Join(gameDir, sp.Target)
		info, err := os.Lstat(target)
		if err != nil {
			return fmt.Errorf("missing shared target %s: %w", target, err)
		}
		if sp.Mode == "symlink" && info.Mode()&os.ModeSymlink == 0 {
			return fmt.Errorf("%s must be symlink", sp.Target)
		}
	}
	if !cs2Template {
		return nil
	}
	requiredSymlinks := []string{"bin", "platform", "core", "csgo_community_addons"}
	for _, rel := range requiredSymlinks {
		p := filepath.Join(gameDir, rel)
		info, err := os.Lstat(p)
		if err != nil {
			return err
		}
		if info.Mode()&os.ModeSymlink == 0 {
			return fmt.Errorf("%s must be symlink", rel)
		}
	}
	if info, err := os.Stat(filepath.Join(gameDir, "csgo")); err != nil || !info.IsDir() {
		return fmt.Errorf("csgo must be a directory")
	}
	binExe := filepath.Join(gameDir, "bin", "linuxsteamrt64", "cs2")
	if info, err := os.Stat(binExe); err != nil || info.Mode()&0o111 == 0 {
		return fmt.Errorf("CS2_BINARY_MISSING: %s", binExe)
	}
	cs2 := filepath.Join(gameDir, "cs2.sh")
	if info, err := os.Stat(cs2); err != nil || info.Mode()&0o111 == 0 {
		return fmt.Errorf("STARTSCRIPT_MISSING: %s", cs2)
	}
	sdk64 := filepath.Join(gameDir, ".steam", "sdk64", "steamclient.so")
	if _, err := os.Stat(sdk64); err != nil {
		return fmt.Errorf("STEAMCLIENT_SDK64_MISSING: %s", sdk64)
	}
	sdk32Shared, _ := resolveSteamClientSource(sharedServer, "32")
	if sdk32Shared != "" {
		sdk32 := filepath.Join(gameDir, ".steam", "sdk32", "steamclient.so")
		if _, err := os.Stat(sdk32); err != nil {
			return fmt.Errorf("STEAMCLIENT_SDK32_MISSING: %s", sdk32)
		}
	}
	_ = sharedServer
	return nil
}

func resolveSteamClientSource(sharedServer, arch string) (string, bool) {
	var paths []string
	if arch == "64" {
		paths = []string{".steam/sdk64/steamclient.so", "Steam/linux64/steamclient.so", "linux64/steamclient.so"}
	} else {
		paths = []string{".steam/sdk32/steamclient.so", "Steam/linux32/steamclient.so", "linux32/steamclient.so"}
	}
	for _, rel := range paths {
		p := filepath.Join(sharedServer, rel)
		if st, err := os.Stat(p); err == nil && !st.IsDir() {
			return p, true
		}
	}
	return "", false
}

func prepareSteamClientRuntimeLinks(sharedServerDir, gameDir, osUsername string) error {
	sdk64Source, ok := resolveSteamClientSource(sharedServerDir, "64")
	if !ok {
		return fmt.Errorf("STEAMCLIENT_SDK64_MISSING: no shared source in %s", sharedServerDir)
	}
	sdk32Source, has32 := resolveSteamClientSource(sharedServerDir, "32")
	for _, rel := range []string{".steam", ".steam/sdk64", ".steam/sdk32"} {
		if err := os.MkdirAll(filepath.Join(gameDir, rel), instanceDirMode); err != nil {
			return err
		}
	}
	linkTargets := map[string]string{filepath.Join(gameDir, ".steam", "sdk64", "steamclient.so"): sdk64Source}
	if has32 {
		linkTargets[filepath.Join(gameDir, ".steam", "sdk32", "steamclient.so")] = sdk32Source
	}
	uid, gid, idErr := lookupIDs(osUsername, osUsername)
	for dst, src := range linkTargets {
		_ = os.RemoveAll(dst)
		if err := os.Symlink(src, dst); err != nil {
			return err
		}
		if idErr == nil {
			_ = osLchownFn(dst, uid, gid)
		}
	}
	return nil
}

func prepareSharedStoragePermissions(baseDir, sharedKey, osUsername string) (string, error) {
	sharedRoot := filepath.Join(baseDir, "Shared")
	sharedKeyRoot := sharedRootFor(baseDir, sharedKey)
	sharedServer := sharedServerDir(baseDir, sharedKey)
	sharedSteam := filepath.Join(sharedServer, ".steam")
	locksDir, _ := resolveSharedLockPaths(baseDir, sharedKey)
	sharedGroup := sharedGroupName(sharedKey)
	for _, dir := range []string{
		sharedRoot,
		sharedKeyRoot,
		sharedServer,
		sharedSteam,
		filepath.Join(sharedSteam, "sdk32"),
		filepath.Join(sharedSteam, "sdk64"),
		filepath.Join(sharedServer, ".steamcmd"),
		filepath.Join(sharedServer, ".update"),
		locksDir,
	} {
		if err := os.MkdirAll(dir, instanceDirMode); err != nil {
			return "", fmt.Errorf("prepare shared dir %s: %w", dir, err)
		}
		if err := os.Chmod(dir, 0o2775); err != nil {
			return "", fmt.Errorf("chmod shared dir %s: %w", dir, err)
		}
	}
	if err := ensureSharedGroupAndMembershipFn(sharedGroup, osUsername); err != nil {
		return "", err
	}
	if uid, gid, err := lookupIDs(osUsername, osUsername); err == nil {
		_ = chownRecursiveFn(sharedKeyRoot, uid, gid)
	}
	_ = permissionOps.ChgrpRecursive(sharedGroup, sharedKeyRoot)
	_ = permissionOps.ChmodSetGID(sharedKeyRoot, sharedServer, filepath.Join(sharedServer, ".steamcmd"), filepath.Join(sharedServer, ".update"), locksDir)
	aclSpec := buildSharedACLSpec(sharedGroup)
	if aclSpec != "" {
		_ = permissionOps.SetfaclRecursive(sharedServer, aclSpec)
		_ = permissionOps.SetfaclDefaultRecursive(sharedServer, aclSpec)
	}
	_ = filepath.WalkDir(sharedKeyRoot, func(path string, d os.DirEntry, walkErr error) error {
		if walkErr != nil {
			return nil
		}
		if d.IsDir() {
			_ = os.Chmod(path, 0o2775)
		} else {
			// Preserve execute bit on files that already have it (e.g. steamcmd.sh).
			// chmod also updates the ACL mask, so stripping the execute bit here
			// would block group execute access even when setfacl grants rwx.
			info, infoErr := d.Info()
			if infoErr == nil && info.Mode()&0o111 != 0 {
				_ = os.Chmod(path, 0o775)
			} else {
				_ = os.Chmod(path, 0o664)
			}
		}
		return nil
	})
	return sharedServer, nil
}

func buildSharedACLSpec(sharedGroup string) string {
	group := strings.TrimSpace(sharedGroup)
	if group == "" {
		return ""
	}
	return "g:" + group + ":rwx"
}

func sharedGroupName(sharedKey string) string {
	return "sharedsrv_" + sanitizeJobToken(sharedKey)
}

func ensureSharedGroupAndMembership(groupName, username string) error {
	if strings.TrimSpace(groupName) == "" || strings.TrimSpace(username) == "" {
		return errors.New("shared group or user missing")
	}
	_ = exec.Command("getent", "group", groupName).Run()
	if err := runCommand("groupadd", "-f", groupName); err != nil {
		return fmt.Errorf("group setup failed: %w", err)
	}
	if err := runCommand("usermod", "-a", "-G", groupName, username); err != nil {
		return fmt.Errorf("group membership setup failed: %w", err)
	}
	return nil
}

type sharedLockValidationDetails struct {
	LockDir                     string
	LockPath                    string
	LockPathParent              string
	LockPathMatches             bool
	LockTestCommand             string
	EffectiveGroups             string
	EffectiveGroupsCheckSkipped bool
	EffectiveGroupsError        string
	SharedGroup                 string
	SharedGroupChecked          bool
	SharedGroupMember           bool
	ExitCode                    int
	Stdout                      string
	Stderr                      string
}

func validateSharedUpdatePermissions(sharedServer, runScriptPath, steamCmdExecPath, lockPath, username, sharedGroup string) (sharedLockValidationDetails, error) {
	details := sharedLockValidationDetails{
		LockDir:                     filepath.Join(sharedServer, ".locks"),
		LockPath:                    lockPath,
		SharedGroup:                 sharedGroup,
		ExitCode:                    -1,
		EffectiveGroupsCheckSkipped: true,
	}
	details.LockPathParent = filepath.Dir(details.LockPath)
	details.LockPathMatches = details.LockPathParent == details.LockDir
	lockProbe := details.LockPath + ".write_test"
	details.LockTestCommand = fmt.Sprintf("test -d %s && test -w %s && touch %s && rm -f %s", shellEscape(details.LockDir), shellEscape(details.LockDir), shellEscape(lockProbe), shellEscape(lockProbe))
	if !details.LockPathMatches {
		return details, fmt.Errorf("lock_path_mismatch: lock_dir=%s lock_path=%s", details.LockDir, details.LockPath)
	}
	details.EffectiveGroupsCheckSkipped = false
	checks := [][]string{
		{"test", "-x", sharedServer},
		{"test", "-w", sharedServer},
		{"test", "-r", runScriptPath},
		{"test", "-x", steamCmdExecPath},
	}
	groupCmd := exec.Command("runuser", "-u", username, "--", "id", "-Gn")
	groupOut, groupErr := groupCmd.CombinedOutput()
	details.EffectiveGroups = strings.TrimSpace(string(groupOut))
	if groupErr != nil {
		details.EffectiveGroupsError = strings.TrimSpace(string(groupOut))
		details.Stderr = details.EffectiveGroupsError
		if exitErr, ok := groupErr.(*exec.ExitError); ok {
			details.ExitCode = exitErr.ExitCode()
		}
		return details, fmt.Errorf("lock_command_invalid: resolve effective groups failed: %w", groupErr)
	}
	details.SharedGroupChecked = true
	details.SharedGroupMember = strings.Contains(" "+details.EffectiveGroups+" ", " "+sharedGroup+" ")
	if !details.SharedGroupMember {
		return details, fmt.Errorf("not_member_of_shared_group: expected=%s effective_groups=%s", sharedGroup, details.EffectiveGroups)
	}
	for _, args := range checks {
		cmd := exec.Command("runuser", append([]string{"-u", username, "--"}, args...)...)
		if err := cmd.Run(); err != nil {
			return details, fmt.Errorf("permission check failed for %v: %w", args, err)
		}
	}
	if details.LockDir == "" {
		return details, errors.New("lock_command_invalid")
	}
	if err := os.MkdirAll(details.LockDir, 0o2775); err != nil {
		return details, fmt.Errorf("lock_dir_missing: %w", err)
	}
	dirCmd := exec.Command("runuser", "-u", username, "--", "test", "-d", details.LockDir)
	if out, err := dirCmd.CombinedOutput(); err != nil {
		details.Stderr = strings.TrimSpace(string(out))
		if exitErr, ok := err.(*exec.ExitError); ok {
			details.ExitCode = exitErr.ExitCode()
		}
		return details, fmt.Errorf("lock_dir_missing: %w", err)
	}
	wCmd := exec.Command("runuser", "-u", username, "--", "test", "-w", details.LockDir)
	if out, err := wCmd.CombinedOutput(); err != nil {
		details.Stderr = strings.TrimSpace(string(out))
		if exitErr, ok := err.(*exec.ExitError); ok {
			details.ExitCode = exitErr.ExitCode()
		}
		return details, fmt.Errorf("lock_dir_not_writable: %w", err)
	}
	touchCmd := exec.Command("runuser", "-u", username, "--", "touch", lockProbe)
	if out, err := touchCmd.CombinedOutput(); err != nil {
		details.Stdout = strings.TrimSpace(string(out))
		details.Stderr = strings.TrimSpace(string(out))
		if exitErr, ok := err.(*exec.ExitError); ok {
			details.ExitCode = exitErr.ExitCode()
		}
		return details, fmt.Errorf("lock_test_failed: %w", err)
	}
	rmCmd := exec.Command("runuser", "-u", username, "--", "rm", "-f", lockProbe)
	if out, err := rmCmd.CombinedOutput(); err != nil {
		details.Stdout = strings.TrimSpace(string(out))
		details.Stderr = strings.TrimSpace(string(out))
		if exitErr, ok := err.(*exec.ExitError); ok {
			details.ExitCode = exitErr.ExitCode()
		}
		return details, fmt.Errorf("lock_test_failed: cleanup failed: %w", err)
	}
	details.ExitCode = 0
	return details, nil
}

func stripWineBootstrap(command string) string {
	trimmed := strings.TrimSpace(command)
	if trimmed == "" {
		return command
	}
	stripped := wineBootstrapRegex.ReplaceAllString(trimmed, "")
	if stripped == trimmed {
		candidate := strings.ReplaceAll(trimmed, `\"`, `"`)
		marker := "if ! command -v wine"
		if idx := strings.Index(strings.ToLower(candidate), marker); idx >= 0 {
			prefixStart := idx
			if b := strings.LastIndex(candidate[:idx], "bash -lc"); b >= 0 {
				prefixStart = b
			}
			if end := strings.Index(strings.ToLower(candidate[idx:]), "fi; fi;"); end >= 0 {
				endPos := idx + end + len("fi; fi;")
				stripped = candidate[:prefixStart] + candidate[endPos:]
			}
		}
	}
	if strings.HasSuffix(stripped, "\"") && strings.Count(trimmed, "\"")%2 == 1 {
		stripped = strings.TrimSuffix(stripped, "\"")
	}
	if strings.HasSuffix(stripped, "'") && strings.Count(trimmed, "'")%2 == 1 {
		stripped = strings.TrimSuffix(stripped, "'")
	}
	if stripped == "" {
		return trimmed
	}
	if strings.Contains(strings.ToLower(trimmed), "bash -lc") {
		quoteCount := strings.Count(stripped, `"`)
		if quoteCount%2 == 1 {
			stripped = strings.TrimSuffix(stripped, `"`)
		}
	}
	return stripped
}

func buildSniperInstallShellCommand(commandWorkDir, installCommand, installSnippet, postInstallSnippet string) string {
	escapedDir := shellEscape(commandWorkDir)
	return fmt.Sprintf(
		"export HOME=%[1]s; export XDG_DATA_HOME=%[1]s/.local/share; "+
			"mkdir -p %[1]s/.steam %[1]s/.local/share; "+
			"%[3]s"+
			"cd %[1]s && %[2]s; easywi_install_exit=$?; [ \"$easywi_install_exit\" -eq 0 ] || exit \"$easywi_install_exit\"; "+
			"%[4]s",
		escapedDir, installCommand, installSnippet, postInstallSnippet,
	)
}

func prepareSteamDumpDir(jobID string, logSender JobLogSender, osUsername, dumpDir string) error {
	dumpDir = strings.TrimSpace(dumpDir)
	if dumpDir == "" {
		return errors.New("steam_dump_dir_missing")
	}
	cleanupErr := runCommand("bash", "-lc", "find /tmp -maxdepth 1 -name 'dumps*' -exec rm -rf {} +")
	if cleanupErr != nil && logSender != nil && jobID != "" {
		logSender.Send(jobID, []string{fmt.Sprintf("steam_dump_cleanup_error=%v", cleanupErr)}, nil)
	}
	if err := os.MkdirAll(dumpDir, 0o700); err != nil {
		return fmt.Errorf("steam_dump_dir_prepare_failed: %w", err)
	}
	_ = runCommand("chown", "-R", osUsername+":"+osUsername, dumpDir)
	if err := os.Chmod(dumpDir, 0o700); err != nil {
		return fmt.Errorf("steam_dump_dir_prepare_failed: %w", err)
	}
	if logSender != nil && jobID != "" {
		logSender.Send(jobID, []string{
			fmt.Sprintf("steam_dump_dir=%s", dumpDir),
			fmt.Sprintf("steam_dump_cleanup_done=%t", cleanupErr == nil),
			fmt.Sprintf("steam_dump_cleanup_error=%v", cleanupErr),
		}, nil)
	}
	return nil
}

func buildSteamCmdCommand(steamCmdPath, instanceDir, steamAppID string, validate bool) string {
	if steamAppID == "" {
		return ""
	}
	parts := []string{
		steamCmdExecutableArgument(steamCmdPath),
		"+force_install_dir", shellPathArgument(instanceDir),
		"+login", "anonymous",
		"+app_update", steamAppID,
	}
	if validate {
		parts = append(parts, "validate")
	}
	parts = append(parts, "+quit")
	return strings.Join(parts, " ")
}

func instanceDirSteamCmdDir(instanceDir string) string {
	return filepath.Join(instanceDir, ".steamcmd")
}

func steamCmdInstallSnippet(steamCmdDir string) string {
	escapedDir := shellPathArgument(steamCmdDir)
	return fmt.Sprintf(
		"mkdir -p %[1]s; "+
			"if [ ! -x %[1]s/steamcmd.sh ] && [ ! -x %[1]s/linux64/steamcmd ] && [ ! -x %[1]s/linux32/steamcmd ]; then "+
			"archive=%[1]s/steamcmd_linux.tar.gz; "+
			"if command -v curl >/dev/null 2>&1; then "+
			"curl -fsSL %[2]q -o \"$archive\"; "+
			"elif command -v wget >/dev/null 2>&1; then "+
			"wget -qO \"$archive\" %[2]q; "+
			"else "+
			"echo \"steamcmd download failed: missing curl or wget\" >&2; exit 1; "+
			"fi; "+
			"tar -xzf \"$archive\" -C %[1]s; "+
			"rm -f \"$archive\"; "+
			"fi; "+
			"if [ -x %[1]s/steamcmd.sh ]; then "+
			"STEAMCMD_EXEC=%[1]s/steamcmd.sh; "+
			"elif [ -x %[1]s/linux64/steamcmd ]; then "+
			"STEAMCMD_EXEC=%[1]s/linux64/steamcmd; "+
			"elif [ -x %[1]s/linux32/steamcmd ]; then "+
			"STEAMCMD_EXEC=%[1]s/linux32/steamcmd; "+
			"else "+
			"echo \"steamcmd executable not found\" >&2; exit 1; "+
			"fi; "+
			"export STEAMCMD_EXEC; ",
		escapedDir,
		steamcmdArchiveURL,
	)
}

func steamCmdClientSnippet(steamCmdDir, instanceDir string) string {
	escapedDir := shellPathArgument(steamCmdDir)
	escapedInstance := shellPathArgument(instanceDir)
	return fmt.Sprintf(
		"if [ -d %[1]s ]; then "+
			"mkdir -p %[2]s/.steam/sdk32 %[2]s/.steam/sdk64; "+
			"if [ -f %[1]s/linux32/steamclient.so ]; then "+
			"cp -f %[1]s/linux32/steamclient.so %[2]s/.steam/sdk32/steamclient.so; "+
			"fi; "+
			"if [ -f %[1]s/linux64/steamclient.so ]; then "+
			"cp -f %[1]s/linux64/steamclient.so %[2]s/.steam/sdk64/steamclient.so; "+
			"fi; "+
			"fi; ",
		escapedDir,
		escapedInstance,
	)
}

func steamCmdExecutableArgument(path string) string {
	if path == "$STEAMCMD_EXEC" {
		return `"$STEAMCMD_EXEC"`
	}
	return shellPathArgument(path)
}

func replaceSteamCmdExecutable(command, steamCmdPath string) string {
	if command == "" {
		return ""
	}
	escapedPath := strings.ReplaceAll(steamCmdExecutableArgument(steamCmdPath), "$", "$$")
	return steamcmdCommandRegex.ReplaceAllString(command, "${1}"+escapedPath+"${3}")
}

func normalizeSteamCmdInstallDir(command, instanceDir string) string {
	if command == "" || instanceDir == "" {
		return command
	}

	normalized := strings.ReplaceAll(command, "{{INSTANCE_DIR}}", instanceDir)
	normalized = strings.ReplaceAll(normalized, "{{INSTALL_DIR}}", instanceDir)

	escapedDir := strings.ReplaceAll(shellPathArgument(instanceDir), "$", "$$")
	if forceInstallDirPresenceRegex.MatchString(normalized) {
		normalized = forceInstallDirRegex.ReplaceAllString(normalized, "${1}"+escapedDir)
	}
	if !forceInstallDirPresenceRegex.MatchString(normalized) && steamcmdInjectRegex.MatchString(normalized) {
		normalized = steamcmdInjectRegex.ReplaceAllString(normalized, "${1}${2} +force_install_dir "+escapedDir+"${3}")
	}
	return normalized
}

func shouldRetrySteamCmd(output string, steamAppID string) bool {
	clean := stripANSIString(output)
	if clean == "" {
		return false
	}
	lower := strings.ToLower(clean)
	if !strings.Contains(lower, "update complete") {
		return false
	}
	if steamCmdInstallSucceeded(clean, steamAppID) || strings.Contains(lower, "fully installed") {
		return false
	}
	return true
}

func stripANSIString(output string) string {
	return ansiControlRegex.ReplaceAllString(output, "")
}

func steamCmdInstallSucceeded(output string, steamAppID string) bool {
	clean := stripANSIString(output)
	if clean == "" {
		return false
	}
	matches := steamCmdSuccessRegex.FindAllStringSubmatch(clean, -1)
	if len(matches) > 0 {
		if steamAppID == "" {
			return true
		}
		for _, match := range matches {
			if len(match) > 1 && strings.TrimSpace(match[1]) == strings.TrimSpace(steamAppID) {
				return true
			}
		}
	}
	return false
}

func steamCmdHasRealError(output string) bool {
	lower := strings.ToLower(stripANSIString(output))
	errorMarkers := []string{
		"error!",
		"failed",
		"no subscription",
		"invalid platform",
		"disk write failure",
		"content file locked",
		"missing file privileges",
		"timeout",
		"state is 0x602",
	}
	for _, marker := range errorMarkers {
		if strings.Contains(lower, marker) {
			return true
		}
	}
	return false
}

func steamCmdInstallFailedLine(output string) string {
	if output == "" {
		return ""
	}
	for _, line := range strings.Split(output, "\n") {
		trimmed := strings.TrimSpace(line)
		if trimmed == "" {
			continue
		}
		if strings.Contains(strings.ToLower(trimmed), "error! failed to install app") {
			return trimmed
		}
	}
	return ""
}

func steamCmdInstallError(output, steamAppID string) error {
	clean := stripANSIString(output)
	if steamCmdInstallSucceeded(clean, steamAppID) {
		return nil
	}
	if line := steamCmdInstallFailedLine(clean); line != "" {
		return fmt.Errorf("%s", line)
	}
	if steamCmdHasRealError(clean) {
		return fmt.Errorf("steamcmd finished with detected error markers")
	}
	log.Printf("STEAMCMD_INSTALL_CONFIRMATION_MISSING_BUT_EXIT_ZERO")
	return fmt.Errorf("steamcmd_failed: missing success confirmation")
}

func extractBuildInfo(output string) (string, string) {
	clean := stripANSIString(output)
	trimmed := strings.TrimSpace(clean)
	if trimmed == "" {
		return "", ""
	}

	lines := strings.Split(trimmed, "\n")
	for i := len(lines) - 1; i >= 0; i-- {
		line := strings.TrimSpace(lines[i])
		if line == "" {
			continue
		}
		if jsonLineRegex.MatchString(line) {
			match := jsonLineRegex.FindString(line)
			var data map[string]any
			if err := json.Unmarshal([]byte(match), &data); err == nil {
				buildID, _ := data["build_id"].(string)
				version, _ := data["version"].(string)
				return buildID, version
			}
		}
		break
	}

	buildID := ""
	version := ""

	if match := buildIDRegex.FindStringSubmatch(clean); len(match) > 1 {
		buildID = match[1]
	}

	if match := versionRegex.FindStringSubmatch(clean); len(match) > 1 {
		version = match[1]
	}

	return buildID, version
}
