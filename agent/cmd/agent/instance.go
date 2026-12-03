package main

import (
	"bufio"
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"

	"easywi/agent/internal/jobs"
	"easywi/agent/internal/system"
)

const (
	baseDirMode             = 0o755
	instanceDirMode         = 0o750
	instanceFileMode        = 0o640
	maxConsoleCommandLength = 1024
)

var consoleCommandRateLimiter = newTokenBucketLimiter(5, time.Second)

func handleInstanceCreate(job jobs.Job, senders ...JobLogSender) (jobs.Result, func() error) {
	if gameDepotRequiresReflink(job.Payload) {
		return failureResult(job.ID, errors.New("required shared gameserver storage cannot use this installation path"))
	}
	if runtime.GOOS == "windows" {
		return handleInstanceCreateWindows(job)
	}

	instanceID := payloadValue(job.Payload, "instance_id")
	customerID := payloadValue(job.Payload, "customer_id")
	startParams := payloadValue(job.Payload, "start_params")
	cpuLimitValue := payloadValue(job.Payload, "cpu_limit")
	ramLimitValue := payloadValue(job.Payload, "ram_limit")
	diskLimitValue := payloadValue(job.Payload, "disk_limit")
	requiredPortsRaw := payloadValue(job.Payload, "required_ports")
	baseDir := payloadValue(job.Payload, "base_dir")
	serviceName := payloadValue(job.Payload, "service_name")
	autostart := parsePayloadBool(payloadValue(job.Payload, "autostart", "auto_start"), true)

	missing := missingValues([]requiredValue{
		{key: "instance_id", value: instanceID},
		{key: "customer_id", value: customerID},
		{key: "start_params", value: startParams},
		{key: "cpu_limit", value: cpuLimitValue},
		{key: "ram_limit", value: ramLimitValue},
		{key: "disk_limit", value: diskLimitValue},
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
	if serviceName == "" {
		serviceName = fmt.Sprintf("gs-%s", instanceID)
	}
	if err := ensureBaseDir(baseDir); err != nil {
		return failureResult(job.ID, err)
	}

	cpuLimit, err := parsePositiveInt(cpuLimitValue, "cpu_limit")
	if err != nil {
		return failureResult(job.ID, err)
	}
	ramLimit, err := parsePositiveInt(ramLimitValue, "ram_limit")
	if err != nil {
		return failureResult(job.ID, err)
	}
	diskLimit, err := parsePositiveInt(diskLimitValue, "disk_limit")
	if err != nil {
		return failureResult(job.ID, err)
	}
	osUsername := buildInstanceUsername(customerID, instanceID)
	instanceDir := filepath.Join(baseDir, osUsername)
	if err := ensureGroup(osUsername); err != nil {
		return failureResult(job.ID, err)
	}
	if err := ensureUser(osUsername, osUsername, instanceDir); err != nil {
		return failureResult(job.ID, err)
	}

	dataDir := filepath.Join(instanceDir, "data")
	logsDir := filepath.Join(instanceDir, "logs")
	configDir := filepath.Join(instanceDir, "config")

	for _, dir := range []string{instanceDir, dataDir, logsDir, configDir} {
		if err := ensureInstanceDir(dir); err != nil {
			return failureResult(job.ID, err)
		}
	}

	uid, gid, err := lookupIDs(osUsername, osUsername)
	if err != nil {
		return failureResult(job.ID, err)
	}
	for _, dir := range []string{instanceDir, dataDir, logsDir, configDir} {
		if err := os.Chown(dir, uid, gid); err != nil {
			return failureResult(job.ID, fmt.Errorf("chown %s: %w", dir, err))
		}
		if err := os.Chmod(dir, instanceDirMode); err != nil {
			return failureResult(job.ID, fmt.Errorf("chmod %s: %w", dir, err))
		}
	}

	allocatedPorts, err := parsePayloadPortsStrict(job.Payload, "port_block_ports", "ports")
	if err != nil {
		return failureResult(job.ID, err)
	}
	if len(allocatedPorts) == 0 {
		allocatedPorts, err = allocateCustomerPorts(customerID)
		if err != nil {
			return failureResult(job.ID, err)
		}
	}

	if err := openPorts(allocatedPorts); err != nil {
		return failureResult(job.ID, err)
	}

	installStarted := time.Now()
	if err := prepareManagedMinecraftInstall(instanceDir, osUsername, job.Payload, minecraftInstallProgress(job.ID, firstMinecraftLogSender(senders))); err != nil {
		return failureResult(job.ID, err)
	}
	if err := ensureManagedMinecraftJava(job.Payload); err != nil {
		return failureResult(job.ID, err)
	}
	templateValues := buildInstanceTemplateValues(instanceDir, instanceDir, requiredPortsRaw, allocatedPorts, job.Payload)
	sharedSpecs, err := selectedSharedPathSpecs(job.Payload, "instance_create")
	if err != nil {
		return failureResult(job.ID, err)
	}
	renderedStartParams, err := renderGameserverCommand(startParams, templateValues)
	if err != nil {
		return failureResult(job.ID, err)
	}
	startScriptPath, err := writeStartScript(instanceDir, renderedStartParams)
	if err != nil {
		return failureResult(job.ID, err)
	}
	startCommand := startScriptPath
	startParams = ""
	sharedActive := len(sharedSpecs) > 0
	sharedRoot := payloadValue(job.Payload, "shared_server_dir")
	if sharedRoot == "" {
		sharedKey := payloadValue(job.Payload, "shared_key")
		if sharedKey != "" {
			sharedRoot = sharedServerDir(baseDir, sharedKey)
		}
	}
	logSharedValidationState(nil, job.ID, "instance_create", job.Payload, sharedSpecs, sharedActive, sharedRoot)
	if sharedActive {
		if err := applySharedPaths(instanceDir, sharedRoot, sharedSpecs); err != nil {
			return failureResult(job.ID, err)
		}
	}
	if err := chownInstanceTreeNoFollow(instanceDir, osUsername); err != nil {
		return failureResult(job.ID, err)
	}

	unitPath := filepath.Join("/etc/systemd/system", fmt.Sprintf("%s.service", serviceName))
	unitContent := systemdUnitTemplate(serviceName, osUsername, instanceDir, instanceDir, startCommand, startParams, cpuLimit, ramLimit)
	unitContent = withDepotGameStopSignal(unitContent, job)
	unitContent, err = addMinecraftSystemdPreflight(unitContent, instanceDir, osUsername, job.Payload)
	if err != nil {
		return failureResult(job.ID, err)
	}
	if err := os.WriteFile(unitPath, []byte(unitContent), instanceFileMode); err != nil {
		return failureResult(job.ID, fmt.Errorf("write systemd unit: %w", err))
	}
	if err := runCommand("systemctl", "daemon-reload"); err != nil {
		return failureResult(job.ID, err)
	}
	system.ReleaseInstalledFilesFromPageCache(filepath.Dir(instanceDir), instanceDir, installStarted)
	if autostart {
		if err := runCommand("systemctl", "enable", "--now", serviceName); err != nil {
			return failureResult(job.ID, err)
		}
	} else {
		if err := runCommand("systemctl", "start", serviceName); err != nil {
			return failureResult(job.ID, err)
		}
	}
	if err := ensureServiceActive(serviceName, time.Now().UTC()); err != nil {
		return failureResult(job.ID, err)
	}

	diagnostics := collectServiceDiagnostics(serviceName)
	if payloadValue(job.Payload, "minecraft_managed") == "true" {
		diagnostics["version"] = payloadValue(job.Payload, "minecraft_version")
		diagnostics["build_id"] = payloadValue(job.Payload, "minecraft_build")
		diagnostics["java_version"] = payloadValue(job.Payload, "minecraft_java_version")
	}
	return jobs.Result{
		JobID:  job.ID,
		Status: "success",
		Output: mergeDiagnostics(map[string]string{
			"os_username":       osUsername,
			"instance_dir":      instanceDir,
			"data_dir":          dataDir,
			"logs_dir":          logsDir,
			"config_dir":        configDir,
			"service_name":      serviceName,
			"cpu_limit":         strconv.Itoa(cpuLimit),
			"ram_limit":         strconv.Itoa(ramLimit),
			"disk_limit":        strconv.Itoa(diskLimit),
			"autostart":         strconv.FormatBool(autostart),
			"allocated_ports":   strings.Join(intSliceToStrings(allocatedPorts), ","),
			"required_ports":    requiredPortsRaw,
			"start_script_path": startScriptPath,
		}, diagnostics),
		Completed: time.Now().UTC(),
	}, nil
}

func handleInstanceStart(job jobs.Job, logSender JobLogSender) (jobs.Result, func() error) {
	if runtime.GOOS == "windows" {
		return handleInstanceWindowsServiceAction(job, "start")
	}

	instanceID := payloadValue(job.Payload, "instance_id")
	serviceName := payloadValue(job.Payload, "service_name")
	if serviceName == "" && instanceID != "" {
		serviceName = fmt.Sprintf("gs-%s", instanceID)
	}

	missing := missingValues([]requiredValue{
		{key: "instance_id", value: instanceID},
	})
	if len(missing) > 0 && serviceName == "" {
		return jobs.Result{
			JobID:     job.ID,
			Status:    "failed",
			Output:    map[string]string{"message": "missing required values: " + strings.Join(missing, ", ")},
			Completed: time.Now().UTC(),
		}, nil
	}

	if err := recoverGameDepotBeforeStart(job, serviceName); err != nil {
		return failureResult(job.ID, err)
	}
	if err := syncInstanceRuntimeLimits(serviceName, job.Payload); err != nil {
		return failureResult(job.ID, err)
	}
	runtimeUpdates, err := applyInstanceRuntimeOverrides(job.Payload)
	if err != nil {
		return failureResult(job.ID, err)
	}
	if err := adoptSatisfactorySharedStopPolicy(job, serviceName, runtimeUpdates["start_script_path"], "/etc/systemd/system"); err != nil {
		return failureResult(job.ID, err)
	}

	if err := runCommand("systemctl", "start", serviceName); err != nil {
		return failureResult(job.ID, err)
	}
	if err := ensureServiceActive(serviceName, time.Now().UTC()); err != nil {
		return failureResult(job.ID, err)
	}

	streamServiceLogs(job.ID, logSender, serviceName, 10*time.Second)
	if err := ensureServiceActive(serviceName, time.Now().UTC()); err != nil {
		return failureResult(job.ID, err)
	}

	diagnostics := collectServiceDiagnostics(serviceName)
	if payloadValue(job.Payload, "minecraft_managed") == "true" {
		diagnostics["version"] = payloadValue(job.Payload, "minecraft_version")
		diagnostics["build_id"] = payloadValue(job.Payload, "minecraft_build")
		diagnostics["java_version"] = payloadValue(job.Payload, "minecraft_java_version")
	}
	diagnostics["service_name"] = serviceName
	for key, value := range runtimeUpdates {
		diagnostics[key] = value
	}

	return jobs.Result{
		JobID:     job.ID,
		Status:    "success",
		Output:    diagnostics,
		Completed: time.Now().UTC(),
	}, nil
}

func handleInstanceStop(job jobs.Job, logSender JobLogSender) (jobs.Result, func() error) {
	if runtime.GOOS == "windows" {
		return handleInstanceWindowsServiceAction(job, "stop")
	}

	instanceID := payloadValue(job.Payload, "instance_id")
	serviceName := payloadValue(job.Payload, "service_name")
	if serviceName == "" && instanceID != "" {
		serviceName = fmt.Sprintf("gs-%s", instanceID)
	}

	missing := missingValues([]requiredValue{
		{key: "instance_id", value: instanceID},
	})
	if len(missing) > 0 && serviceName == "" {
		return jobs.Result{
			JobID:     job.ID,
			Status:    "failed",
			Output:    map[string]string{"message": "missing required values: " + strings.Join(missing, ", ")},
			Completed: time.Now().UTC(),
		}, nil
	}

	if err := runCommand("systemctl", "stop", serviceName); err != nil {
		return failureResult(job.ID, err)
	}

	streamServiceLogs(job.ID, logSender, serviceName, 5*time.Second)

	diagnostics := collectServiceDiagnostics(serviceName)
	if payloadValue(job.Payload, "minecraft_managed") == "true" {
		diagnostics["version"] = payloadValue(job.Payload, "minecraft_version")
		diagnostics["build_id"] = payloadValue(job.Payload, "minecraft_build")
		diagnostics["java_version"] = payloadValue(job.Payload, "minecraft_java_version")
	}
	diagnostics["service_name"] = serviceName

	return jobs.Result{
		JobID:     job.ID,
		Status:    "success",
		Output:    diagnostics,
		Completed: time.Now().UTC(),
	}, nil
}

func handleInstanceRestart(job jobs.Job, logSender JobLogSender) (jobs.Result, func() error) {
	if runtime.GOOS == "windows" {
		return handleInstanceWindowsServiceAction(job, "restart")
	}

	instanceID := payloadValue(job.Payload, "instance_id")
	serviceName := payloadValue(job.Payload, "service_name")
	if serviceName == "" && instanceID != "" {
		serviceName = fmt.Sprintf("gs-%s", instanceID)
	}

	missing := missingValues([]requiredValue{
		{key: "instance_id", value: instanceID},
	})
	if len(missing) > 0 && serviceName == "" {
		return jobs.Result{
			JobID:     job.ID,
			Status:    "failed",
			Output:    map[string]string{"message": "missing required values: " + strings.Join(missing, ", ")},
			Completed: time.Now().UTC(),
		}, nil
	}

	if err := syncInstanceRuntimeLimits(serviceName, job.Payload); err != nil {
		return failureResult(job.ID, err)
	}
	var runtimeUpdates map[string]string
	depot, err := applyGameDepotUpdate(job, serviceName, func() error {
		var err error
		runtimeUpdates, err = applyInstanceRuntimeOverrides(job.Payload)
		return err
	}, logSender)
	if err != nil {
		return failGameDepotActivation(job, serviceName, err)
	}
	if depot.buildID == "" {
		if err := runCommand("systemctl", "restart", serviceName); err != nil {
			return failureResult(job.ID, err)
		}
		if err := checkGameserverStartup(serviceName, job.ID, logSender); err != nil {
			return failureResult(job.ID, err)
		}
	}

	diagnostics := collectServiceDiagnostics(serviceName)
	depot.apply(diagnostics)
	if payloadValue(job.Payload, "minecraft_managed") == "true" {
		diagnostics["version"] = payloadValue(job.Payload, "minecraft_version")
		diagnostics["build_id"] = payloadValue(job.Payload, "minecraft_build")
		diagnostics["java_version"] = payloadValue(job.Payload, "minecraft_java_version")
	}
	diagnostics["service_name"] = serviceName
	for key, value := range runtimeUpdates {
		diagnostics[key] = value
	}

	return jobs.Result{
		JobID:     job.ID,
		Status:    "success",
		Output:    diagnostics,
		Completed: time.Now().UTC(),
	}, nil
}

func handleInstanceDelete(job jobs.Job) (jobs.Result, func() error) {
	if runtime.GOOS == "windows" {
		return handleInstanceDeleteWindows(job)
	}

	instanceID := payloadValue(job.Payload, "instance_id")
	customerID := payloadValue(job.Payload, "customer_id")
	serviceName := payloadValue(job.Payload, "service_name")
	if serviceName == "" && instanceID != "" {
		serviceName = fmt.Sprintf("gs-%s", instanceID)
	}

	missing := missingValues([]requiredValue{
		{key: "instance_id", value: instanceID},
	})
	if len(missing) > 0 {
		return jobs.Result{
			JobID:     job.ID,
			Status:    "failed",
			Output:    map[string]string{"message": "missing required values: " + strings.Join(missing, ", ")},
			Completed: time.Now().UTC(),
		}, nil
	}

	instanceDir, err := resolveInstanceDir(job.Payload)
	if err != nil {
		return failureResult(job.ID, err)
	}
	if filepath.Clean(instanceDir) == "/" {
		return failureResult(job.ID, fmt.Errorf("refusing to remove root path"))
	}

	if commandExists("systemctl") {
		if err := runCommand("systemctl", "stop", serviceName); err != nil {
			log.Printf("instance.remove: stop service %s (best-effort): %v", serviceName, err)
		}
		if err := runCommand("systemctl", "disable", serviceName); err != nil {
			log.Printf("instance.remove: disable service %s (best-effort): %v", serviceName, err)
		}
	}

	unitPath := filepath.Join("/etc/systemd/system", fmt.Sprintf("%s.service", serviceName))
	if err := os.Remove(unitPath); err != nil && !os.IsNotExist(err) {
		return failureResult(job.ID, fmt.Errorf("remove unit %s: %w", unitPath, err))
	}
	if err := os.Remove(unitPath + gameSwitchReceiptSuffix); err != nil && !os.IsNotExist(err) {
		log.Printf("instance.remove: remove switch receipt for %s: %v", serviceName, err)
	}

	if commandExists("systemctl") {
		if err := runCommand("systemctl", "daemon-reload"); err != nil {
			log.Printf("instance.remove: daemon-reload (best-effort): %v", err)
		}
	}

	if err := os.RemoveAll(instanceDir); err != nil {
		return failureResult(job.ID, fmt.Errorf("remove instance dir: %w", err))
	}

	if customerID != "" {
		osUsername := buildInstanceUsername(customerID, instanceID)
		if err := runCommand("userdel", "--remove", osUsername); err != nil {
			log.Printf("instance.remove: userdel %s (best-effort): %v", osUsername, err)
		}
		if err := runCommand("groupdel", osUsername); err != nil {
			log.Printf("instance.remove: groupdel %s (best-effort): %v", osUsername, err)
		}
	}

	return jobs.Result{
		JobID:  job.ID,
		Status: "success",
		Output: map[string]string{
			"instance_dir": instanceDir,
			"service_name": serviceName,
		},
		Completed: time.Now().UTC(),
	}, nil
}

func handleInstanceLogsTail(job jobs.Job, logSender JobLogSender) (jobs.Result, func() error) {
	if runtime.GOOS == "windows" {
		return failedResultWithErrorCode(job.ID, "unsupported_os", "instance logs tail unsupported on windows")
	}

	instanceID := payloadValue(job.Payload, "instance_id")
	serviceName := payloadValue(job.Payload, "service_name")
	if serviceName == "" && instanceID != "" {
		serviceName = fmt.Sprintf("gs-%s", instanceID)
	}

	missing := missingValues([]requiredValue{
		{key: "instance_id", value: instanceID},
	})
	if len(missing) > 0 && serviceName == "" {
		return jobs.Result{
			JobID:     job.ID,
			Status:    "failed",
			Output:    map[string]string{"message": "missing required values: " + strings.Join(missing, ", ")},
			Completed: time.Now().UTC(),
		}, nil
	}

	streamDuration := 60 * time.Second
	if globalJournalStreams != nil {
		detach, err := globalJournalStreams.Subscribe(instanceID, serviceName, job.ID, logSender)
		if err != nil {
			if logSender != nil {
				logSender.Send(job.ID, []string{fmt.Sprintf("journal stream unavailable: %v", err)}, nil)
			}
		} else {
			defer detach()
			time.Sleep(streamDuration)
		}
	} else {
		streamServiceLogs(job.ID, logSender, serviceName, streamDuration)
	}

	diagnostics := collectServiceDiagnostics(serviceName)
	if payloadValue(job.Payload, "minecraft_managed") == "true" {
		diagnostics["version"] = payloadValue(job.Payload, "minecraft_version")
		diagnostics["build_id"] = payloadValue(job.Payload, "minecraft_build")
		diagnostics["java_version"] = payloadValue(job.Payload, "minecraft_java_version")
	}
	diagnostics["service_name"] = serviceName

	return jobs.Result{
		JobID:     job.ID,
		Status:    "success",
		Output:    diagnostics,
		Completed: time.Now().UTC(),
	}, nil
}

func handleInstanceConsoleCommand(job jobs.Job, logSender JobLogSender) (jobs.Result, func() error) {
	if runtime.GOOS == "windows" {
		return failedResultWithErrorCode(job.ID, "unsupported_os", "instance console command unsupported on windows")
	}

	instanceID := payloadValue(job.Payload, "instance_id")
	command := strings.TrimSpace(payloadValue(job.Payload, "command"))

	serviceName := ""
	if instanceID != "" {
		serviceName = fmt.Sprintf("gs-%s", instanceID)
	}

	if command == "" {
		return jobs.Result{
			JobID:     job.ID,
			Status:    "failed",
			Output:    map[string]string{"message": "missing required values: command"},
			Completed: time.Now().UTC(),
		}, nil
	}

	sanitizedCommand, validationErr := sanitizeConsoleCommand(command)
	if validationErr != nil {
		return failedResultWithErrorCode(job.ID, "INVALID_INPUT", validationErr.Error())
	}
	if serviceName == "" && instanceID == "" {
		return jobs.Result{
			JobID:     job.ID,
			Status:    "failed",
			Output:    map[string]string{"message": "missing required values: instance_id"},
			Completed: time.Now().UTC(),
		}, nil
	}

	statusOutput, err := runCommandOutput("systemctl", "is-active", serviceName)
	if err != nil {
		return failureResult(job.ID, err)
	}
	if strings.TrimSpace(statusOutput) != "active" {
		return failureResult(job.ID, fmt.Errorf("service %s is not running", serviceName))
	}

	if !consoleCommandRateLimiter.Allow(instanceID) {
		return failedResultWithErrorCode(job.ID, "RATE_LIMITED", "console command rate limit exceeded")
	}

	socketPath := filepath.ToSlash(systemdConsoleSocketPath(instanceID))
	if socketPath == "" {
		return failedResultWithErrorCode(job.ID, "CONSOLE_UNAVAILABLE", "console socket is not configured")
	}

	if err := writeConsoleCommandToSocket(socketPath, sanitizedCommand); err != nil {
		if os.IsPermission(err) {
			return failedResultWithErrorCode(job.ID, "PERMISSION_DENIED", err.Error())
		}
		if errors.Is(err, os.ErrNotExist) {
			return failedResultWithErrorCode(job.ID, "CONSOLE_UNAVAILABLE", err.Error())
		}
		var netErr net.Error
		if errors.As(err, &netErr) || strings.Contains(strings.ToLower(err.Error()), "connect") {
			return failedResultWithErrorCode(job.ID, "CONSOLE_UNAVAILABLE", err.Error())
		}
		return failureResult(job.ID, fmt.Errorf("write console socket %s: %w", socketPath, err))
	}

	if logSender != nil {
		logSender.Send(job.ID, []string{"console command sent"}, nil)
	}

	return jobs.Result{
		JobID:  job.ID,
		Status: "success",
		Output: map[string]string{
			"message":      "command sent",
			"service_name": serviceName,
			"socket_path":  socketPath,
		},
		Completed: time.Now().UTC(),
	}, nil
}

func failedResultWithErrorCode(jobID, code, message string) (jobs.Result, func() error) {
	return jobs.Result{
		JobID:     jobID,
		Status:    "failed",
		Output:    map[string]string{"message": message, "error_code": code},
		Completed: time.Now().UTC(),
	}, nil
}

func handleInstanceCreateWindows(job jobs.Job) (jobs.Result, func() error) {
	instanceID := payloadValue(job.Payload, "instance_id")
	customerID := payloadValue(job.Payload, "customer_id")
	startParams := payloadValue(job.Payload, "start_params")
	baseDir := payloadValue(job.Payload, "base_dir")
	serviceName := payloadValue(job.Payload, "service_name")
	autostart := parsePayloadBool(payloadValue(job.Payload, "autostart", "auto_start"), true)

	missing := missingValues([]requiredValue{
		{key: "instance_id", value: instanceID},
		{key: "customer_id", value: customerID},
		{key: "start_params", value: startParams},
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
	if serviceName == "" {
		serviceName = fmt.Sprintf("gs-%s", instanceID)
	}

	osUsername := buildInstanceUsername(customerID, instanceID)
	instanceDir := filepath.Join(baseDir, osUsername)
	dataDir := filepath.Join(instanceDir, "data")
	logsDir := filepath.Join(instanceDir, "logs")
	configDir := filepath.Join(instanceDir, "config")

	for _, dir := range []string{instanceDir, dataDir, logsDir, configDir} {
		if err := ensureInstanceDir(dir); err != nil {
			return failureResult(job.ID, err)
		}
	}

	startScriptPath, err := writeStartScript(instanceDir, startParams)
	if err != nil {
		return failureResult(job.ID, err)
	}

	binPath := fmt.Sprintf(`"%s" /C "%s"`, os.Getenv("ComSpec"), startScriptPath)
	startMode := "demand"
	if autostart {
		startMode = "auto"
	}

	if _, err := runCommandOutput("sc", "query", serviceName); err != nil {
		if _, createErr := runCommandOutput("sc", "create", serviceName, "binPath=", binPath, "start=", startMode); createErr != nil {
			return failureResult(job.ID, fmt.Errorf("create windows service: %w", createErr))
		}
	}

	if _, err := runCommandOutput("sc", "start", serviceName); err != nil {
		return failureResult(job.ID, err)
	}

	return jobs.Result{
		JobID:  job.ID,
		Status: "success",
		Output: map[string]string{
			"os_username":       osUsername,
			"instance_dir":      instanceDir,
			"data_dir":          dataDir,
			"logs_dir":          logsDir,
			"config_dir":        configDir,
			"service_name":      serviceName,
			"start_script_path": startScriptPath,
			"autostart":         strconv.FormatBool(autostart),
		},
		Completed: time.Now().UTC(),
	}, nil
}

func handleInstanceWindowsServiceAction(job jobs.Job, action string) (jobs.Result, func() error) {
	serviceName := payloadValue(job.Payload, "service_name")
	if serviceName == "" {
		instanceID := payloadValue(job.Payload, "instance_id")
		if instanceID != "" {
			serviceName = fmt.Sprintf("gs-%s", instanceID)
		}
	}
	if serviceName == "" {
		return failureResult(job.ID, fmt.Errorf("missing service_name or instance_id"))
	}

	payload := map[string]any{"service_name": serviceName}
	return handleWindowsServiceAction(jobs.Job{ID: job.ID, Payload: payload}, action)
}

func handleInstanceDeleteWindows(job jobs.Job) (jobs.Result, func() error) {
	instanceID := payloadValue(job.Payload, "instance_id")
	customerID := payloadValue(job.Payload, "customer_id")
	serviceName := payloadValue(job.Payload, "service_name")
	baseDir := payloadValue(job.Payload, "base_dir")
	if serviceName == "" && instanceID != "" {
		serviceName = fmt.Sprintf("gs-%s", instanceID)
	}
	if baseDir == "" {
		baseDir = defaultInstanceBaseDir()
	}

	if serviceName != "" {
		_, _ = runCommandOutput("sc", "stop", serviceName)
		_, _ = runCommandOutput("sc", "delete", serviceName)
	}

	if customerID != "" && instanceID != "" {
		instanceDir := filepath.Join(baseDir, buildInstanceUsername(customerID, instanceID))
		if err := os.RemoveAll(instanceDir); err != nil {
			return failureResult(job.ID, fmt.Errorf("remove instance dir: %w", err))
		}
	}

	return jobs.Result{
		JobID:     job.ID,
		Status:    "success",
		Output:    map[string]string{"service_name": serviceName},
		Completed: time.Now().UTC(),
	}, nil
}

func handleInstanceReinstall(job jobs.Job, logSender JobLogSender) (jobs.Result, func() error) {
	if runtime.GOOS == "windows" {
		return failedResultWithErrorCode(job.ID, "unsupported_os", "instance reinstall unsupported on windows")
	}
	archiveSource, err := readStandaloneOfficialArchive(job.Payload)
	if err != nil {
		return failureResult(job.ID, err)
	}
	if err := verifySteamWineTools(job.Payload); err != nil {
		return failureResult(job.ID, err)
	}
	if err := verifyWineSharedRuntime(job.Payload); err != nil {
		return failureResult(job.ID, err)
	}

	instanceID := payloadValue(job.Payload, "instance_id")
	customerID := payloadValue(job.Payload, "customer_id")
	baseDir := payloadValue(job.Payload, "base_dir")
	serviceName := payloadValue(job.Payload, "service_name")
	startParams := payloadValue(job.Payload, "start_params")
	if archiveSource != "" {
		if err := validateStandaloneOfficialArchiveTarget(job.Payload); err != nil {
			return failureResult(job.ID, err)
		}
		startParams = standaloneOfficialArchiveStartup(archiveSource, job.Payload)
	}
	installCommand := payloadValue(job.Payload, "install_command")
	requiredPortsRaw := payloadValue(job.Payload, "required_ports")
	cpuLimitValue := payloadValue(job.Payload, "cpu_limit")
	ramLimitValue := payloadValue(job.Payload, "ram_limit")
	diskLimitValue := payloadValue(job.Payload, "disk_limit")
	backupOld := strings.EqualFold(payloadValue(job.Payload, "backup_old", "backup"), "true")
	autostart := parsePayloadBool(payloadValue(job.Payload, "autostart", "auto_start"), true)

	missing := missingValues([]requiredValue{
		{key: "instance_id", value: instanceID},
		{key: "customer_id", value: customerID},
		{key: "start_params", value: startParams},
		{key: "cpu_limit", value: cpuLimitValue},
		{key: "ram_limit", value: ramLimitValue},
		{key: "disk_limit", value: diskLimitValue},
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
	if serviceName == "" {
		serviceName = fmt.Sprintf("gs-%s", instanceID)
	}

	allocatedPorts, err := parsePayloadPortsStrict(job.Payload, "port_block_ports", "ports")
	if err != nil {
		return failureResult(job.ID, err)
	}

	cpuLimit, err := parsePositiveInt(cpuLimitValue, "cpu_limit")
	if err != nil {
		return failureResult(job.ID, err)
	}
	ramLimit, err := parsePositiveInt(ramLimitValue, "ram_limit")
	if err != nil {
		return failureResult(job.ID, err)
	}
	diskLimit, err := parsePositiveInt(diskLimitValue, "disk_limit")
	if err != nil {
		return failureResult(job.ID, err)
	}
	osUsername := buildInstanceUsername(customerID, instanceID)
	userHomeDir, instanceDir, err := resolveGameserverDirectories(baseDir, payloadValue(job.Payload, "install_path", "instance_dir"), osUsername)
	if err != nil {
		return failureResult(job.ID, err)
	}
	if _, err := os.Lstat(filepath.Join(instanceDir, gameserverProfilesDirectory)); err == nil {
		return failedResultWithErrorCode(job.ID, "GAME_PROFILES_PRESENT", "Reinstall blocked to protect the other games saved on this server.")
	} else if !os.IsNotExist(err) {
		return failureResult(job.ID, fmt.Errorf("inspect gameserver profiles before reinstalling: %w", err))
	}
	sharedSpecs, err := selectedSharedPathSpecs(job.Payload, "instance_reinstall")
	if err != nil {
		return failureResult(job.ID, err)
	}
	sharedActive := len(sharedSpecs) > 0
	sharedRoot := payloadValue(job.Payload, "shared_server_dir")
	if sharedActive && sharedRoot == "" {
		sharedKey := payloadValue(job.Payload, "shared_key")
		if sharedKey == "" {
			sharedKey, err = buildSharedKey(job.Payload)
			if err != nil {
				return failureResult(job.ID, err)
			}
		}
		sharedRoot = sharedServerDir(baseDir, sharedKey)
	}
	// Minecraft can resolve a different Java runtime after inspecting the downloaded artifact.
	if payloadValue(job.Payload, "minecraft_managed") != "true" && payloadValue(job.Payload, "minecraft_java_version") == "" {
		values := buildInstanceTemplateValues(userHomeDir, instanceDir, requiredPortsRaw, allocatedPorts, job.Payload)
		if _, err := renderGameserverCommand(startParams, values); err != nil {
			return failureResult(job.ID, fmt.Errorf("start parameters: %w", err))
		}
		if _, err := renderGameserverCommand(installCommand, values); err != nil {
			return failureResult(job.ID, fmt.Errorf("install command: %w", err))
		}
	}
	if err := prepareGameserverBaseDir(baseDir); err != nil {
		return failureResult(job.ID, err)
	}
	if err := ensureGroup(osUsername); err != nil {
		return failureResult(job.ID, err)
	}
	if err := ensureUser(osUsername, osUsername, userHomeDir); err != nil {
		return failureResult(job.ID, err)
	}

	dataDir := filepath.Join(instanceDir, "data")
	logsDir := filepath.Join(instanceDir, "logs")
	configDir := filepath.Join(instanceDir, "config")
	var backupPath string
	var configStash string
	uid, gid, err := lookupIDs(osUsername, osUsername)
	if err != nil {
		return failureResult(job.ID, err)
	}
	pool := filepath.Dir(userHomeDir)
	_, hasDepotRecipe := readGameDepotRecipe(job.Payload)
	if (sharedActive || hasDepotRecipe || archiveSource != "") && runtime.GOOS == "linux" {
		resolved, err := filepath.EvalSymlinks(instanceDir)
		if err == nil {
			err = verifyGameSwitchRemovals("", []string{resolved})
		}
		if err != nil && !os.IsNotExist(err) {
			log.Printf("gameserver reinstallation preflight failed: %v", err)
			return failedResultWithErrorCode(job.ID, "REINSTALL_UNAVAILABLE", "The server could not be prepared for reinstallation.")
		}
	}
	var archiveBuild officialGameArchive
	var depotResult gameDepotCacheResult
	var depotStaging string
	if archiveSource != "" {
		archiveBuild, depotStaging, err = stageStandaloneOfficialArchive(job, pool, archiveSource, uid, gid, logSender)
	} else {
		depotResult, depotStaging, err = stageGameDepotForReinstall(job, pool, uid, gid, logSender)
	}
	if err != nil {
		log.Printf("gameserver reinstallation depot preparation failed: %v", err)
		return failedResultWithErrorCode(job.ID, "REINSTALL_UNAVAILABLE", "The server could not be prepared for reinstallation.")
	}
	if depotStaging != "" {
		defer func() {
			if archiveSource == "" {
				forgetGameDepotReceipt(pool, filepath.Join(depotStaging, "server"))
			}
			_ = os.RemoveAll(depotStaging)
		}()
	}
	if depotResult.buildID == "" && !sharedActive {
		installCommand, err = resolveLegacyFiveMArchiveCommand(job.Payload, installCommand, installCommand)
		if err != nil {
			return failureResult(job.ID, err)
		}
	}

	if err := stopGameserverForReinstall(serviceName); err != nil {
		return failureResult(job.ID, err)
	}

	installStarted := time.Now()
	if _, err := os.Stat(instanceDir); err == nil {
		storageRoot := userHomeDir
		if instanceDir == userHomeDir {
			storageRoot = filepath.Dir(userHomeDir)
		}
		storage, err := os.OpenRoot(storageRoot)
		if err != nil {
			return failureResult(job.ID, err)
		}
		defer func() { _ = storage.Close() }()
		relative, err := filepath.Rel(storageRoot, instanceDir)
		if err != nil {
			return failureResult(job.ID, err)
		}
		if backupOld {
			backupName := fmt.Sprintf("%s.backup.%d", relative, time.Now().UTC().UnixNano())
			backupPath = filepath.Join(storageRoot, backupName)
			if err := storage.Rename(relative, backupName); err != nil {
				return failureResult(job.ID, fmt.Errorf("backup instance dir: %w", err))
			}
		} else {
			configPath := filepath.Join(instanceDir, "config")
			if _, err := os.Stat(configPath); err == nil {
				stash, err := os.MkdirTemp("", "easywi-config-")
				if err != nil {
					return failureResult(job.ID, fmt.Errorf("create config stash: %w", err))
				}
				if err := copyDir(configPath, stash); err != nil {
					return failureResult(job.ID, err)
				}
				configStash = stash
			}
			if err := storage.RemoveAll(relative); err != nil {
				return failureResult(job.ID, fmt.Errorf("remove instance dir: %w", err))
			}
		}
	}

	if depotStaging != "" {
		if err := publishReinstallGameDepot(pool, filepath.Join(depotStaging, "server"), instanceDir); err != nil {
			return failureResult(job.ID, fmt.Errorf("publish reinstalled gameserver files: %w", err))
		}
		if archiveSource == "" {
			if err := recordInstallGameDepotReceipt(job, pool, instanceDir, depotResult); err != nil {
				return failureResult(job.ID, fmt.Errorf("record reinstalled gameserver build: %w", err))
			}
		}
	}

	for _, dir := range []string{userHomeDir, instanceDir, dataDir, logsDir, configDir} {
		if err := ensureInstanceDir(dir); err != nil {
			return failureResult(job.ID, err)
		}
	}

	if backupPath != "" {
		if err := copyDir(filepath.Join(backupPath, "config"), configDir); err != nil {
			return failureResult(job.ID, err)
		}
	}
	if configStash != "" {
		if err := copyDir(configStash, configDir); err != nil {
			return failureResult(job.ID, err)
		}
		if err := os.RemoveAll(configStash); err != nil {
			return failureResult(job.ID, fmt.Errorf("remove config stash: %w", err))
		}
	}
	for _, dir := range []string{userHomeDir, instanceDir, dataDir, logsDir, configDir} {
		if err := os.Chown(dir, uid, gid); err != nil {
			return failureResult(job.ID, fmt.Errorf("chown %s: %w", dir, err))
		}
		if err := os.Chmod(dir, instanceDirMode); err != nil {
			return failureResult(job.ID, fmt.Errorf("chmod %s: %w", dir, err))
		}
	}
	if err := chownRecursive(configDir, uid, gid); err != nil {
		return failureResult(job.ID, err)
	}

	if err := prepareManagedMinecraftInstall(instanceDir, osUsername, job.Payload, minecraftInstallProgress(job.ID, logSender)); err != nil {
		return failureResult(job.ID, err)
	}
	if err := ensureManagedMinecraftJava(job.Payload); err != nil {
		return failureResult(job.ID, err)
	}
	templateValues := buildInstanceTemplateValues(userHomeDir, instanceDir, requiredPortsRaw, allocatedPorts, job.Payload)
	renderedStartParams, err := renderGameserverCommand(startParams, templateValues)
	if err != nil {
		return failureResult(job.ID, err)
	}
	startScriptPath, err := writeStartScriptInGameDir(gameserverScriptHome(userHomeDir, instanceDir), instanceDir, renderedStartParams)
	if err != nil {
		return failureResult(job.ID, err)
	}
	startCommand := startScriptPath
	startParams = ""

	unitPath := filepath.Join("/etc/systemd/system", fmt.Sprintf("%s.service", serviceName))
	unitContent := systemdUnitTemplate(serviceName, osUsername, instanceDir, instanceDir, startCommand, startParams, cpuLimit, ramLimit)
	unitContent = withDepotGameStopSignal(unitContent, job)
	unitContent = withStandaloneOfficialStopSignal(unitContent, archiveSource)
	unitContent, err = addMinecraftSystemdPreflight(unitContent, instanceDir, osUsername, job.Payload)
	if err != nil {
		return failureResult(job.ID, err)
	}
	if err := os.WriteFile(unitPath, []byte(unitContent), instanceFileMode); err != nil {
		return failureResult(job.ID, fmt.Errorf("write systemd unit: %w", err))
	}
	if err := runCommand("systemctl", "daemon-reload"); err != nil {
		return failureResult(job.ID, err)
	}

	diagnostics := collectServiceDiagnostics(serviceName)
	if payloadValue(job.Payload, "minecraft_managed") == "true" {
		diagnostics["version"] = payloadValue(job.Payload, "minecraft_version")
		diagnostics["build_id"] = payloadValue(job.Payload, "minecraft_build")
		diagnostics["java_version"] = payloadValue(job.Payload, "minecraft_java_version")
	}
	logSharedValidationState(logSender, job.ID, "instance_reinstall", job.Payload, sharedSpecs, sharedActive, sharedRoot)
	if sharedActive {
		if err := applySharedPaths(instanceDir, sharedRoot, sharedSpecs); err != nil {
			return failureResult(job.ID, err)
		}
	}
	if err := chownInstanceTreeNoFollow(instanceDir, osUsername); err != nil {
		return failureResult(job.ID, err)
	}

	if archiveSource == "" && depotResult.buildID == "" && installCommand != "" {
		renderedInstallCommand, err := renderGameserverCommand(installCommand, templateValues)
		if err != nil {
			return failureResult(job.ID, err)
		}

		renderedInstallCommand = normalizeSteamCmdInstallDir(renderedInstallCommand, instanceDir)
		usesSteamCmd := steamcmdCommandRegex.MatchString(renderedInstallCommand)
		if usesSteamCmd {
			steamAppID := resolveSteamAppID(job.Payload, renderedInstallCommand)
			renderedInstallCommand = buildSteamCmdCommand("$STEAMCMD_EXEC", instanceDir, steamAppID, resolveSteamCmdValidateFlag(job.Payload, "reinstall", true))
			if renderedInstallCommand == "" {
				return failureResult(job.ID, errors.New("missing_app_update"))
			}
			renderedInstallCommand = withWineWindowsSteamPlatform(renderedInstallCommand, job.Payload)
		}

		installWithDir := buildInstanceInstallShellCommand(instanceDir, renderedInstallCommand, usesSteamCmd)
		if logSender != nil && job.ID != "" {
			maskedInstall := maskSensitiveValues(renderedInstallCommand, templateValues)
			logSender.Send(job.ID, []string{fmt.Sprintf("instance reinstall install starting (uses_steamcmd=%t command=%s)", usesSteamCmd, maskedInstall)}, nil)
		}
		installOutput, err := runCommandOutputAsUserWithLogs(osUsername, installWithDir, job.ID, logSender)
		if err != nil {
			return failureResult(job.ID, fmt.Errorf("install command failed: %w", err))
		}
		steamAppID := payloadValue(job.Payload, "steam_app_id")
		if usesSteamCmd {
			for attempts := 0; attempts < steamCmdRetryLimit && shouldRetrySteamCmd(installOutput, steamAppID); attempts++ {
				retryOutput, retryErr := runCommandOutputAsUserWithLogs(osUsername, installWithDir, job.ID, logSender)
				if retryErr != nil {
					return failureResult(job.ID, fmt.Errorf("install command failed: %w", retryErr))
				}
				if retryOutput != "" {
					if installOutput != "" {
						installOutput += "\n" + retryOutput
					} else {
						installOutput = retryOutput
					}
				}
			}
			steamCmdSuccess := steamCmdInstallSucceeded(installOutput, steamAppID)
			steamCmdReason := "missing_success_confirmation"
			if steamCmdSuccess {
				steamCmdReason = "success_message_detected"
			}
			log.Printf("steamcmd_exit_code=0 steamcmd_success_detected=%t steamcmd_success_reason=%s", steamCmdSuccess, steamCmdReason)
			if !steamCmdInstallSucceeded(installOutput, steamAppID) && !steamCmdHasRealError(installOutput) && logSender != nil && job.ID != "" {
				logSender.Send(job.ID, []string{"STEAMCMD_INSTALL_CONFIRMATION_MISSING_BUT_EXIT_ZERO"}, nil)
			}
			if err := steamCmdInstallError(installOutput, steamAppID); err != nil {
				return failureResult(job.ID, fmt.Errorf("steamcmd_failed: %w", err))
			}
		}
		diagnostics["install_log"] = trimOutput(installOutput, 4000)
	}
	if err := verifySteamWineExecutable(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, err)
	}
	if err := validateBinaryExists(instanceDir, renderedStartParams); err != nil {
		return failureResult(job.ID, err)
	}

	if err := ensureMinecraftEula(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, fmt.Errorf("eula: %w", err))
	}
	if err := ensureMinecraftServerProperties(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, fmt.Errorf("server.properties: %w", err))
	}
	if err := ensureSevenDaysToDiePorts(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, fmt.Errorf("serverconfig.xml: %w", err))
	}
	if err := ensureFiveMConfig(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, fmt.Errorf("server.cfg: %w", err))
	}
	if err := ensureWindroseSharedConfig(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, fmt.Errorf("ServerDescription.json: %w", err))
	}
	if err := ensureEnshroudedWineConfig(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, err)
	}
	if err := ensureVRisingWineConfig(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, err)
	}
	if err := ensureBohemiaSharedConfig(instanceDir, job.Payload); err != nil {
		return failureResult(job.ID, err)
	}

	system.ReleaseInstalledFilesFromPageCache(filepath.Dir(userHomeDir), instanceDir, installStarted)
	if autostart {
		if err := runCommand("systemctl", "enable", serviceName); err != nil {
			log.Printf("instance.install: enable service %s (best-effort): %v", serviceName, err)
		}
	}
	if err := runCommand("systemctl", "start", serviceName); err != nil {
		return failureResult(job.ID, err)
	}
	restartAt := time.Now().UTC()
	if err := ensureServiceActive(serviceName, restartAt); err != nil {
		log.Printf("service_health_status=unhealthy service_name=%s", serviceName)
		return failureResult(job.ID, fmt.Errorf("service_unhealthy_after_update: %w", err))
	}
	log.Printf("service_health_status=healthy service_name=%s", serviceName)

	diagnostics["service_name"] = serviceName
	diagnostics["instance_dir"] = instanceDir
	diagnostics["data_dir"] = dataDir
	diagnostics["logs_dir"] = logsDir
	diagnostics["config_dir"] = configDir
	diagnostics["backup_old"] = strconv.FormatBool(backupOld)
	diagnostics["cpu_limit"] = strconv.Itoa(cpuLimit)
	diagnostics["ram_limit"] = strconv.Itoa(ramLimit)
	diagnostics["disk_limit"] = strconv.Itoa(diskLimit)
	diagnostics["autostart"] = strconv.FormatBool(autostart)
	diagnostics["start_script_path"] = startScriptPath
	depotResult.apply(diagnostics)
	if archiveBuild.ID != "" {
		diagnostics["build_id"], diagnostics["version"] = archiveBuild.ID, archiveBuild.Version
	}

	return jobs.Result{
		JobID:     job.ID,
		Status:    "success",
		Output:    diagnostics,
		Completed: time.Now().UTC(),
	}, nil
}

var reinstallGameDepot = installFromGameDepotCache

func stageGameDepotForReinstall(job jobs.Job, pool string, uid, gid int, logSender JobLogSender) (gameDepotCacheResult, string, error) {
	if !gameDepotRequiresReflink(job.Payload) {
		return gameDepotCacheResult{}, "", nil
	}
	_, eligible := readGameDepotRecipe(job.Payload)
	if !eligible {
		return gameDepotCacheResult{}, "", errors.New("shared gameserver build requirements are invalid")
	}
	staging, err := os.MkdirTemp(pool, ".easywi-reinstall-")
	if err != nil {
		return gameDepotCacheResult{}, "", err
	}
	server := filepath.Join(staging, "server")
	if err := os.Mkdir(server, instanceDirMode); err != nil {
		_ = os.RemoveAll(staging)
		return gameDepotCacheResult{}, "", err
	}
	result, err := reinstallGameDepot(job, pool, server, uid, gid, logSender)
	if err != nil || result.buildID == "" {
		forgetGameDepotReceipt(pool, server)
		_ = os.RemoveAll(staging)
		if err == nil {
			err = errors.New("shared gameserver build was not prepared")
		}
		return gameDepotCacheResult{}, "", err
	}
	return result, staging, nil
}

func publishReinstallGameDepot(pool, staging, instanceDir string) error {
	root, err := os.OpenRoot(pool)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()
	source, err := filepath.Rel(pool, staging)
	if err != nil {
		return err
	}
	target, err := filepath.Rel(pool, instanceDir)
	if err != nil {
		return err
	}
	if err := root.MkdirAll(filepath.Dir(target), instanceDirMode); err != nil {
		return err
	}
	return root.Rename(source, target)
}

func stopGameserverForReinstall(serviceName string) error {
	if err := runCommand("systemctl", "stop", "--", serviceName); err != nil {
		state, _ := commandOutputRunner("systemctl", "show", "--property=LoadState", "--property=ActiveState", "--", serviceName)
		properties := strings.Fields(state)
		// A failed first installation may not have created a unit yet.
		if !slices.Contains(properties, "LoadState=not-found") || !slices.Contains(properties, "ActiveState=inactive") {
			return fmt.Errorf("stop gameserver before reinstallation: %w", err)
		}
	}
	return nil
}

func buildInstanceInstallShellCommand(instanceDir, installCommand string, usesSteamCmd bool) string {
	installSnippet := ""
	postInstallSnippet := ""
	if usesSteamCmd {
		steamCmdDir := instanceDirSteamCmdDir(instanceDir)
		installSnippet = steamCmdInstallSnippet(steamCmdDir)
		postInstallSnippet = steamCmdClientSnippet(steamCmdDir, instanceDir)
	}

	return buildSniperInstallShellCommand(instanceDir, installCommand, installSnippet, postInstallSnippet)
}

func buildInstanceUsername(customerID, instanceID string) string {
	sanitizedInstance := sanitizeIdentifier(instanceID)
	if len(sanitizedInstance) > 8 {
		sanitizedInstance = sanitizedInstance[:8]
	}
	return fmt.Sprintf("gs%s%s", customerID, sanitizedInstance)
}

func sanitizeIdentifier(value string) string {
	value = strings.ToLower(value)
	var builder strings.Builder
	for _, r := range value {
		if (r >= 'a' && r <= 'z') || (r >= '0' && r <= '9') {
			builder.WriteRune(r)
		}
	}
	if builder.Len() == 0 {
		return "instance"
	}
	return builder.String()
}

func ensureInstanceDir(path string) error {
	if err := os.MkdirAll(path, instanceDirMode); err != nil {
		return fmt.Errorf("create dir %s: %w", path, err)
	}
	return nil
}

func ensureExecutable(path string) error {
	info, err := os.Stat(path)
	if err != nil {
		return fmt.Errorf("ensure executable %s: %w", path, err)
	}
	if info.IsDir() {
		return fmt.Errorf("ensure executable %s: path is a directory", path)
	}
	if err := os.Chmod(path, 0o755); err != nil {
		return fmt.Errorf("chmod executable %s: %w", path, err)
	}
	return nil
}

func ensureBaseDir(path string) error {
	if err := os.MkdirAll(path, baseDirMode); err != nil {
		return fmt.Errorf("create base dir %s: %w", path, err)
	}
	if err := os.Chmod(path, baseDirMode); err != nil {
		return fmt.Errorf("chmod base dir %s: %w", path, err)
	}
	return nil
}

func allocateCustomerPorts(customerID string) ([]int, error) {
	basePort := 30000
	if override := os.Getenv("EASYWI_PORT_POOL_START"); override != "" {
		if parsed, err := strconv.Atoi(override); err == nil {
			basePort = parsed
		}
	}
	id, err := strconv.Atoi(customerID)
	if err != nil || id <= 0 {
		return nil, fmt.Errorf("invalid customer_id %s", customerID)
	}
	start := basePort + (id-1)*5
	ports := make([]int, 0, 5)
	for i := 0; i < 5; i++ {
		ports = append(ports, start+i)
	}
	return ports, nil
}

const gameDepotStopDirectives = "KillMode=mixed\nKillSignal=SIGINT\nTimeoutStopSec=130s\n"
const satisfactoryStopDirectives = gameDepotStopDirectives + "SuccessExitStatus=130\n"

func withDepotGameStopSignal(unit string, job jobs.Job) string {
	if recipe, ok := readGameDepotRecipe(job.Payload); ok && recipe.RequireReflink &&
		(requiresCleanGameDepotStop(recipe) || recipe.Source == "factorio" || recipe.Source == "dayz") {
		directives := gameDepotStopDirectives
		if recipe.AppID == "1690800" {
			directives = satisfactoryStopDirectives
		}
		return strings.Replace(unit, "Restart=on-failure\n", directives+"Restart=on-failure\n", 1)
	}
	return unit
}

func requiresCleanGameDepotStop(recipe gameDepotRecipe) bool {
	return recipe.RequireReflink && (recipe.AppID == "896660" || recipe.AppID == "1690800")
}

func systemdUnitTemplateWithEnvFile(serviceName, user, workingDir, readWritePath, startCommand, startParams, envFilePath string, cpuLimit, ramLimit int) string {
	base := systemdUnitTemplate(serviceName, user, workingDir, readWritePath, startCommand, startParams, cpuLimit, ramLimit)
	if envFilePath == "" {
		return base
	}
	return strings.Replace(base, "[Service]\n", fmt.Sprintf("[Service]\nEnvironmentFile=%s\n", envFilePath), 1)
}

func systemdUnitTemplate(serviceName, user, workingDir, readWritePath, startCommand, startParams string, cpuLimit, ramLimit int) string {
	command := strings.TrimSpace(startCommand)
	if startParams != "" && !strings.Contains(startCommand, startParams) {
		command = strings.TrimSpace(command + " " + startParams)
	}
	execStart, runtimeDirectory := buildSystemdExecStart(serviceName, command)
	limits := buildSystemdLimits(cpuLimit, ramLimit)
	runtimeDirectoryLine := ""
	if runtimeDirectory != "" {
		runtimeDirectoryLine = fmt.Sprintf("RuntimeDirectory=%s\nRuntimeDirectoryMode=0750", runtimeDirectory)
	}
	return fmt.Sprintf(`[Unit]
Description=Easy-Wi Instance %s
After=network.target
StartLimitIntervalSec=60
StartLimitBurst=3

[Service]
Type=simple
User=%s
WorkingDirectory=%s
Environment=%s
Environment=%s
Environment=%s
ExecStartPre=/usr/bin/test -d %s
ExecStart=%s
StandardOutput=journal
StandardError=journal
Restart=on-failure
RestartSec=10
UMask=0027
LimitNOFILE=1048576
NoNewPrivileges=true
PrivateTmp=true
PrivateDevices=true
ProtectSystem=strict
ProtectHome=false
ReadWritePaths=%s
%s
%s

[Install]
WantedBy=multi-user.target
`, serviceName, user, systemdLiteral(workingDir),
		strconv.Quote(systemdLiteral("HOME="+workingDir)),
		strconv.Quote(systemdLiteral("XDG_CONFIG_HOME="+filepath.Join(workingDir, ".config"))),
		strconv.Quote(systemdLiteral("XDG_DATA_HOME="+filepath.Join(workingDir, ".local", "share"))),
		systemdExecArgument(workingDir), execStart, strconv.Quote(systemdLiteral(readWritePath)), runtimeDirectoryLine, limits)
}

func systemdLiteral(value string) string {
	return strings.ReplaceAll(value, "%", "%%")
}

func systemdExecArgument(value string) string {
	return strconv.Quote(systemdLiteral(strings.ReplaceAll(value, "$", "$$")))
}

func buildSystemdExecStart(serviceName, command string) (string, string) {
	instanceID := strings.TrimSpace(strings.TrimPrefix(serviceName, "gs-"))
	if !strings.HasPrefix(serviceName, "gs-") || instanceID == "" {
		return command, ""
	}
	socketPath := filepath.ToSlash(systemdConsoleSocketPath(instanceID))
	runtimeDirectory := filepath.Join("easywi/instances", instanceID)

	// Prefer the agent binary itself (--wrapper mode) so no separate
	// easywi-wrapper installation is required. Fall back to the legacy path
	// when the executable path cannot be determined.
	wrapperBin := "/usr/local/bin/easywi-wrapper"
	if agentExecutablePath != "" {
		wrapperBin = strconv.Quote(systemdLiteral(agentExecutablePath)) + " --wrapper"
	}
	return fmt.Sprintf("%s --instance-id %s --command-socket %s -- %s", wrapperBin, instanceID, socketPath, command), runtimeDirectory
}

func buildSystemdLimits(cpuLimit, ramLimit int) string {
	lines := []string{}
	if cpuLimit > 0 {
		lines = append(lines, fmt.Sprintf("CPUQuota=%d%%", cpuLimit))
	}
	if ramLimit > 0 {
		lines = append(lines,
			fmt.Sprintf("MemoryMax=%dM", ramLimit),
			"MemorySwapMax=0",
		)
	}
	return strings.Join(lines, "\n")
}

func intSliceToStrings(values []int) []string {
	parts := make([]string, 0, len(values))
	for _, value := range values {
		parts = append(parts, strconv.Itoa(value))
	}
	return parts
}

func buildInstanceTemplateValues(userHomeDir, instanceDir, requiredPortsRaw string, allocatedPorts []int, payload map[string]any) map[string]string {
	if strings.TrimSpace(userHomeDir) == "" {
		userHomeDir = instanceDir
	}
	values := map[string]string{
		"INSTANCE_DIR":  instanceDir,
		"INSTALL_DIR":   instanceDir,
		"GAME_DIR":      instanceDir,
		"instance_dir":  instanceDir,
		"install_path":  instanceDir,
		"game_dir":      instanceDir,
		"SERVER_DIR":    instanceDir,
		"USER_HOME_DIR": userHomeDir,
		"HOME_DIR":      userHomeDir,
	}

	for key, value := range parseEnvVars(payload) {
		if value == "" && !allowEmptyTemplateValue(key) {
			continue
		}
		values[key] = value
	}

	for key, value := range parseSecrets(payload) {
		if value == "" && !allowEmptyTemplateValue(key) {
			continue
		}
		values[key] = value
	}

	applyPortReservations(values, payload)

	portLabels := parsePortLabels(requiredPortsRaw)
	for idx, label := range portLabels {
		if idx >= len(allocatedPorts) {
			break
		}
		placeholder := "PORT_" + strings.ToUpper(label)
		values[placeholder] = strconv.Itoa(allocatedPorts[idx])
	}

	if payloadString(payload["game_key"]) == "hytale" {
		if _, ok := values["USE_AOT_CACHE"]; !ok {
			values["USE_AOT_CACHE"] = "0"
		}
	}

	// Bedrock uses the same port for IPv4 and IPv6. Derive PORT_GAMEV6 from
	// PORT_GAME when not explicitly allocated so start-command templates that
	// reference {{PORT_GAMEV6}} don't fail renderTemplateStrict.
	if isMinecraftBedrockTemplate(payload) {
		if _, hasV6 := values["PORT_GAMEV6"]; !hasV6 {
			if gamePort, hasGame := values["PORT_GAME"]; hasGame {
				values["PORT_GAMEV6"] = gamePort
			}
		}
	}

	if java := payloadValue(payload, "java_bin"); payloadValue(payload, "minecraft_java_version") != "" && java != "" {
		values["JAVA_BIN"] = shellEscape(java)
	}
	return values
}

func allowEmptyTemplateValue(key string) bool {
	switch strings.ToUpper(strings.TrimSpace(key)) {
	case "SERVER_PASSWORD", "STEAM_GSLT", "RCON_PASSWORD", "AUTHKEY", "WORKSHOP_MAP":
		return true
	default:
		return false
	}
}

func parseEnvVars(payload map[string]any) map[string]string {
	raw, ok := payload["env_vars"]
	if !ok || raw == nil {
		return map[string]string{}
	}

	switch typed := raw.(type) {
	case map[string]any:
		values := map[string]string{}
		for key, value := range typed {
			if stringValue := payloadString(value); stringValue != "" {
				values[key] = stringValue
			}
		}
		return values
	case []any:
		return parseEnvVarEntries(typed)
	case string:
		if typed == "" {
			return map[string]string{}
		}
		var entries []map[string]any
		if err := json.Unmarshal([]byte(typed), &entries); err == nil {
			return parseEnvVarEntries(entriesToAny(entries))
		}
		var list []string
		if err := json.Unmarshal([]byte(typed), &list); err == nil {
			return parseEnvVarStrings(list)
		}
		return parseEnvVarStrings(strings.FieldsFunc(typed, func(r rune) bool {
			return r == '\n' || r == ',' || r == ';'
		}))
	default:
		stringValue := payloadString(raw)
		if stringValue == "" {
			return map[string]string{}
		}
		return parseEnvVarStrings(strings.FieldsFunc(stringValue, func(r rune) bool {
			return r == '\n' || r == ',' || r == ';'
		}))
	}
}

func parseSecrets(payload map[string]any) map[string]string {
	raw, ok := payload["secrets"]
	if !ok || raw == nil {
		return map[string]string{}
	}

	switch typed := raw.(type) {
	case map[string]any:
		values := map[string]string{}
		for key, value := range typed {
			if stringValue := payloadString(value); stringValue != "" {
				values[key] = stringValue
			}
		}
		return values
	case []any:
		return parseSecretEntries(typed)
	default:
		return map[string]string{}
	}
}

func parseSecretEntries(entries []any) map[string]string {
	values := map[string]string{}
	for _, entry := range entries {
		typed, ok := entry.(map[string]any)
		if !ok {
			continue
		}
		key := strings.TrimSpace(payloadString(typed["key"]))
		value := payloadString(typed["value"])
		if value == "" {
			value = payloadString(typed["placeholder"])
		}
		if key != "" {
			values[key] = value
		}
	}
	return values
}

func applyPortReservations(values map[string]string, payload map[string]any) {
	raw, ok := payload["port_reservations"]
	if !ok || raw == nil {
		return
	}

	entries, ok := raw.([]any)
	if !ok {
		return
	}

	for _, entry := range entries {
		typed, ok := entry.(map[string]any)
		if !ok {
			continue
		}
		role := strings.TrimSpace(payloadString(typed["role"]))
		if role == "" {
			role = strings.TrimSpace(payloadString(typed["name"]))
		}
		if role == "" {
			continue
		}
		portValue := payloadString(typed["port"])
		if portValue == "" {
			continue
		}
		placeholder := "PORT_" + strings.ToUpper(role)
		values[placeholder] = portValue
	}
}

func parseEnvVarEntries(entries []any) map[string]string {
	values := map[string]string{}
	for _, entry := range entries {
		switch typed := entry.(type) {
		case map[string]any:
			key := strings.TrimSpace(payloadString(typed["key"]))
			value := payloadString(typed["value"])
			if key == "" {
				for k, v := range typed {
					key = strings.TrimSpace(k)
					value = payloadString(v)
					break
				}
			}
			if key != "" {
				values[key] = value
			}
		case string:
			for k, v := range parseEnvVarStrings([]string{typed}) {
				values[k] = v
			}
		default:
			if stringValue := payloadString(typed); stringValue != "" {
				for k, v := range parseEnvVarStrings([]string{stringValue}) {
					values[k] = v
				}
			}
		}
	}
	return values
}

func entriesToAny(entries []map[string]any) []any {
	values := make([]any, 0, len(entries))
	for _, entry := range entries {
		values = append(values, entry)
	}
	return values
}

func parseEnvVarStrings(values []string) map[string]string {
	parsed := map[string]string{}
	for _, entry := range values {
		entry = strings.TrimSpace(entry)
		if entry == "" {
			continue
		}
		parts := strings.SplitN(entry, "=", 2)
		if len(parts) == 0 {
			continue
		}
		key := strings.TrimSpace(parts[0])
		if key == "" {
			continue
		}
		value := ""
		if len(parts) > 1 {
			value = strings.TrimSpace(parts[1])
		}
		parsed[key] = value
	}
	return parsed
}

func parsePortLabels(requiredPortsRaw string) []string {
	if requiredPortsRaw == "" {
		return []string{}
	}
	fields := strings.FieldsFunc(requiredPortsRaw, func(r rune) bool {
		return r == ',' || r == ';' || r == ' ' || r == '\n' || r == '\t'
	})
	labels := make([]string, 0, len(fields))
	for _, field := range fields {
		field = strings.TrimSpace(field)
		if field == "" {
			continue
		}
		label := strings.SplitN(field, "/", 2)[0]
		label = strings.TrimSpace(label)
		if label == "" {
			continue
		}
		labels = append(labels, label)
	}
	return labels
}

func parsePayloadPortsStrict(payload map[string]any, keys ...string) ([]int, error) {
	for _, key := range keys {
		raw, ok := payload[key]
		if !ok {
			continue
		}

		ports, handled, err := parsePortsValue(raw)
		if err != nil {
			return nil, err
		}
		if handled && len(ports) > 0 {
			return ports, nil
		}
	}

	return []int{}, nil
}

func parsePayloadPorts(payload map[string]any) []int {
	if raw, ok := payload["ports"]; ok {
		if ports := parsePortsFromValue(raw); len(ports) > 0 {
			return ports
		}
	}

	if raw, ok := payload["port_block_ports"]; ok {
		if ports := parsePortsFromValue(raw); len(ports) > 0 {
			return ports
		}
	}

	if portsRaw := payloadValue(payload, "port_block_ports", "ports"); portsRaw != "" {
		parsed, err := parsePorts(portsRaw)
		if err == nil {
			return parsed
		}
	}

	return []int{}
}

type configOverrideFile struct {
	path    string
	content []byte
}

func applyInstanceRuntimeOverrides(payload map[string]any) (map[string]string, error) {
	updates := map[string]string{}
	if payload == nil {
		return updates, nil
	}

	installPath := payloadValue(payload, "install_path", "instance_dir", "root_path", "instance_root")
	baseDir := payloadValue(payload, "base_dir")
	if baseDir == "" {
		baseDir = defaultInstanceBaseDir()
	}
	instanceID := payloadValue(payload, "instance_id")
	customerID := payloadValue(payload, "customer_id")
	var instanceDir, userHomeDir string
	var err error
	if home, ok := gameserverHome(baseDir, installPath, buildInstanceUsername(customerID, instanceID)); ok && customerID != "" && instanceID != "" {
		instanceDir = filepath.Clean(installPath)
		userHomeDir = home
		if err := validateGameserverDirectoryPath(userHomeDir, instanceDir); err != nil {
			return updates, err
		}
	} else {
		instanceDir, err = resolveInstanceDir(payload)
		if err != nil {
			return updates, err
		}
		userHomeDir = instanceDir
	}

	if err := ensureManagedMinecraftJava(payload); err != nil {
		return updates, err
	}
	if err := verifySteamWineTools(payload); err != nil {
		return updates, err
	}
	if err := verifyWineSharedRuntime(payload); err != nil {
		return updates, err
	}
	if err := verifySteamWineExecutable(instanceDir, payload); err != nil {
		return updates, err
	}
	startParams := payloadValue(payload, "start_params")
	source, err := readStandaloneOfficialArchive(payload)
	if err != nil {
		return updates, err
	}
	if source != "" {
		installed, err := installedStandaloneOfficialArchive(instanceDir, source)
		if err != nil {
			return updates, err
		}
		if installed.ID != "" {
			startParams = standaloneOfficialArchiveStartup(source, payload)
		}
	}
	var renderedStartParams string
	if startParams != "" {
		values := buildInstanceTemplateValues(userHomeDir, instanceDir, payloadValue(payload, "required_ports"), parsePayloadPorts(payload), payload)
		renderedStartParams, err = renderGameserverCommand(startParams, values)
		if err != nil {
			return updates, fmt.Errorf("start parameters: %w", err)
		}
	}
	if err := ensureMinecraftEula(instanceDir, payload); err != nil {
		return updates, fmt.Errorf("eula: %w", err)
	}

	files := parseConfigOverrideFiles(payload)
	if err := applyWindroseSharedRuntimeConfig(instanceDir, payload, files); err != nil {
		return updates, fmt.Errorf("ServerDescription.json: %w", err)
	}
	if len(files) > 0 {
		for _, entry := range files {
			if isWindroseSharedConfigPath(payload, entry.path) {
				continue
			}
			target, err := sanitizeInstancePath(instanceDir, entry.path)
			if err != nil {
				return updates, err
			}
			if payloadValue(payload, "minecraft_managed") == "true" {
				relative, err := filepath.Rel(instanceDir, target)
				if err != nil {
					return updates, err
				}
				if err := publishMinecraftFile(instanceDir, relative, bytes.NewReader(entry.content), instanceFilesFileMode); err != nil {
					return updates, err
				}
				continue
			}
			if isManagedWineConfigPath(payload, entry.path) {
				if err := publishInstanceFile(instanceDir, entry.path, bytes.NewReader(entry.content), 0o600); err != nil {
					return updates, err
				}
				continue
			}
			if err := os.MkdirAll(filepath.Dir(target), instanceDirMode); err != nil {
				return updates, fmt.Errorf("create config dir: %w", err)
			}
			if err := os.WriteFile(target, entry.content, instanceFilesFileMode); err != nil {
				return updates, fmt.Errorf("write config file %s: %w", target, err)
			}
			if err := chownToInstanceOwner(instanceDir, target); err != nil {
				return updates, err
			}
		}
		updates["config_files_applied"] = strconv.Itoa(len(files))
	}

	if err := ensureMinecraftServerProperties(instanceDir, payload); err != nil {
		return updates, fmt.Errorf("server.properties: %w", err)
	}
	if err := ensureSevenDaysToDiePorts(instanceDir, payload); err != nil {
		return updates, fmt.Errorf("serverconfig.xml: %w", err)
	}
	if err := ensureFiveMConfig(instanceDir, payload); err != nil {
		return updates, fmt.Errorf("server.cfg: %w", err)
	}
	if err := ensureEnshroudedWineConfig(instanceDir, payload); err != nil {
		return updates, err
	}
	if err := ensureVRisingWineConfig(instanceDir, payload); err != nil {
		return updates, err
	}
	if err := ensureBohemiaSharedConfig(instanceDir, payload); err != nil {
		return updates, err
	}

	if payloadValue(payload, "minecraft_managed") == "true" && !isMinecraftBedrockTemplate(payload) {
		if err := validateMinecraftJar(filepath.Join(instanceDir, "server.jar"), payloadValue(payload, "minecraft_java_version")); err != nil {
			return updates, err
		}
	}
	if payloadValue(payload, "minecraft_managed") == "true" {
		if _, err := writeMinecraftPreflightManifest(instanceDir, buildInstanceUsername(payloadValue(payload, "customer_id"), payloadValue(payload, "instance_id")), payload); err != nil {
			return updates, err
		}
	}
	if startParams != "" {
		startScriptPath, err := writeStartScriptInGameDir(gameserverScriptHome(userHomeDir, instanceDir), instanceDir, renderedStartParams)
		if err != nil {
			return updates, err
		}
		updates["start_script_path"] = startScriptPath
	}

	return updates, nil
}

func parseConfigOverrideFiles(payload map[string]any) []configOverrideFile {
	raw, ok := payload["config_files"]
	if !ok || raw == nil {
		return nil
	}

	var entries []any
	switch typed := raw.(type) {
	case []any:
		entries = typed
	case string:
		if typed == "" {
			return nil
		}
		if err := json.Unmarshal([]byte(typed), &entries); err != nil {
			return nil
		}
	default:
		return nil
	}

	files := make([]configOverrideFile, 0, len(entries))
	for _, entry := range entries {
		entryMap, ok := entry.(map[string]any)
		if !ok {
			continue
		}
		path := strings.TrimSpace(payloadString(entryMap["path"]))
		contentEncoded := payloadString(entryMap["content_base64"])
		if path == "" || contentEncoded == "" {
			continue
		}
		content, err := base64.StdEncoding.DecodeString(contentEncoded)
		if err != nil {
			continue
		}
		files = append(files, configOverrideFile{
			path:    path,
			content: content,
		})
	}

	return files
}

func parsePortsFromValue(value any) []int {
	switch typed := value.(type) {
	case []int:
		return typed
	case []any:
		ports := make([]int, 0, len(typed))
		for _, entry := range typed {
			portValue := payloadString(entry)
			if portValue == "" {
				continue
			}
			parsed, err := strconv.Atoi(portValue)
			if err != nil || parsed <= 0 || parsed > 65535 {
				continue
			}
			ports = append(ports, parsed)
		}
		return ports
	case string:
		trimmed := strings.TrimSpace(typed)
		if trimmed == "" {
			return []int{}
		}
		if strings.HasPrefix(trimmed, "[") {
			var parsed []int
			if err := json.Unmarshal([]byte(trimmed), &parsed); err == nil {
				return parsed
			}
		}
		if parsed, err := parsePorts(trimmed); err == nil {
			return parsed
		}
		return []int{}
	default:
		return []int{}
	}
}

func collectServiceDiagnostics(serviceName string) map[string]string {
	return collectServiceDiagnosticsSince(serviceName, time.Now().UTC().Add(-10*time.Minute))
}

func collectServiceDiagnosticsSince(serviceName string, restartAt time.Time) map[string]string {
	diagnostics := map[string]string{}
	statusOutput, err := runCommandOutput("systemctl", "is-active", serviceName)
	if err != nil {
		diagnostics["service_status"] = "unknown"
		diagnostics["service_status_error"] = err.Error()
	} else {
		diagnostics["service_status"] = strings.TrimSpace(statusOutput)
	}
	failedOutput, failedErr := runCommandOutput("systemctl", "is-failed", serviceName)
	if failedErr != nil {
		diagnostics["service_failed"] = "unknown"
		diagnostics["service_failed_error"] = failedErr.Error()
	} else {
		diagnostics["service_failed"] = strings.TrimSpace(failedOutput)
	}
	mainPIDOutput, pidErr := runCommandOutput("systemctl", "show", serviceName, "--property=MainPID", "--value")
	if pidErr != nil {
		diagnostics["main_pid_error"] = pidErr.Error()
	} else {
		diagnostics["main_pid"] = strings.TrimSpace(mainPIDOutput)
	}
	if pid := diagnostics["main_pid"]; pid != "" && pid != "0" {
		psOutput, psErr := runCommandOutput("ps", "-p", pid, "-o", "args=")
		if psErr == nil {
			diagnostics["process_running"] = "true"
			diagnostics["process_command"] = strings.TrimSpace(psOutput)
		} else {
			diagnostics["process_running"] = "false"
			diagnostics["process_error"] = psErr.Error()
		}
	} else {
		diagnostics["process_running"] = "false"
	}

	since := fmt.Sprintf("@%d", restartAt.Unix())
	logOutput, err := runCommandOutput("journalctl", "-u", serviceName, "--since", since, "-n", "200", "--no-pager", "--output=cat")
	if err != nil {
		diagnostics["logs_error"] = err.Error()
	}
	diagnostics["logs_tail"] = trimOutput(logOutput, 4000)
	return diagnostics
}

func checkGameserverStartup(serviceName, jobID string, logSender JobLogSender) error {
	startedAt := time.Now().UTC()
	if err := ensureServiceActive(serviceName, startedAt); err != nil {
		return err
	}
	streamServiceLogs(jobID, logSender, serviceName, 10*time.Second)
	return ensureServiceActive(serviceName, startedAt)
}

func streamServiceLogs(jobID string, logSender JobLogSender, serviceName string, duration time.Duration) {
	if logSender == nil || jobID == "" || serviceName == "" || duration <= 0 {
		return
	}

	ctx, cancel := context.WithTimeout(context.Background(), duration)
	defer cancel()

	cmd := exec.CommandContext(ctx, "journalctl", "-u", serviceName, "-n", "0", "-f", "--no-pager", "--output=cat")
	stdout, err := cmd.StdoutPipe()
	if err != nil {
		logSender.Send(jobID, []string{fmt.Sprintf("journalctl stdout error: %v", err)}, nil)
		return
	}
	stderr, err := cmd.StderrPipe()
	if err != nil {
		logSender.Send(jobID, []string{fmt.Sprintf("journalctl stderr error: %v", err)}, nil)
		return
	}
	if err := cmd.Start(); err != nil {
		logSender.Send(jobID, []string{fmt.Sprintf("journalctl start error: %v", err)}, nil)
		return
	}

	var wg sync.WaitGroup
	sendLine := func(line string) {
		if line == "" {
			return
		}
		logSender.Send(jobID, []string{line}, nil)
	}

	readPipe := func(reader io.Reader, prefix string) {
		defer wg.Done()
		scanner := bufio.NewScanner(reader)
		scanner.Buffer(make([]byte, 0, 64*1024), 1024*1024)
		scanner.Split(splitLogLines)
		for scanner.Scan() {
			text := strings.TrimSpace(scanner.Text())
			if text == "" {
				continue
			}
			sendLine(prefix + text)
		}
		if scanErr := scanner.Err(); scanErr != nil && ctx.Err() == nil {
			sendLine(fmt.Sprintf("journalctl read error: %v", scanErr))
		}
	}

	wg.Add(2)
	go readPipe(stdout, "")
	go readPipe(stderr, "[stderr] ")
	wg.Wait()

	if err := cmd.Wait(); err != nil && ctx.Err() == nil {
		logSender.Send(jobID, []string{fmt.Sprintf("journalctl error: %v", err)}, nil)
	}
}

func mergeDiagnostics(output map[string]string, diagnostics map[string]string) map[string]string {
	if len(diagnostics) == 0 {
		return output
	}
	for key, value := range diagnostics {
		if value == "" {
			continue
		}
		output[key] = value
	}
	return output
}

func runCommandOutput(name string, args ...string) (string, error) {
	cmd := exec.Command(name, args...)
	output, err := StreamCommand(cmd, "", nil)
	if err != nil {
		return output, fmt.Errorf("%s %s failed: %w (%s)", name, strings.Join(args, " "), err, strings.TrimSpace(output))
	}
	return output, nil
}

func runCommandAsUser(username, command string) error {
	return runCommand("runuser", "-u", username, "--", "/bin/sh", "-c", command)
}

func runCommandOutputAsUserWithLogs(username, command, jobID string, logSender JobLogSender) (string, error) {
	cmd := buildRunUserCommand(username, command)
	output, err := StreamCommand(cmd, jobID, logSender)
	if err != nil {
		return output, fmt.Errorf("command failed: %w", err)
	}
	return output, nil
}

func buildRunUserCommand(username, command string) *exec.Cmd {
	if shouldForceTTY(command) {
		return exec.Command("runuser", "-u", username, "--", "script", "-q", "-f", "-c", command, "/dev/null")
	}
	return exec.Command("runuser", "-u", username, "--", "stdbuf", "-oL", "-eL", "/bin/sh", "-c", command)
}

func trimOutput(value string, max int) string {
	value = strings.TrimSpace(value)
	if max <= 0 || len(value) <= max {
		return value
	}
	return value[len(value)-max:]
}

func splitLogLines(data []byte, atEOF bool) (advance int, token []byte, err error) {
	if atEOF && len(data) == 0 {
		return 0, nil, nil
	}
	for i, b := range data {
		if b == '\n' || b == '\r' {
			end := i
			advance = i + 1
			if b == '\r' && len(data) > i+1 && data[i+1] == '\n' {
				advance = i + 2
			}
			return advance, data[:end], nil
		}
	}
	if atEOF {
		return len(data), data, nil
	}
	return 0, nil, nil
}

func parsePositiveInt(value, key string) (int, error) {
	parsed, err := strconv.Atoi(value)
	if err != nil || parsed <= 0 {
		return 0, fmt.Errorf("%s must be a positive integer", key)
	}
	return parsed, nil
}

func parsePayloadBool(value string, defaultValue bool) bool {
	if value == "" {
		return defaultValue
	}
	switch strings.ToLower(strings.TrimSpace(value)) {
	case "1", "true", "yes", "on":
		return true
	case "0", "false", "no", "off":
		return false
	default:
		return defaultValue
	}
}

func ensureServiceActive(serviceName string, restartAt time.Time) error {
	_ = runCommand("systemctl", "reset-failed", serviceName)
	var lastErr error
	healthy := false
	for attempt := 1; attempt <= 6; attempt++ {
		diag := collectServiceDiagnosticsSince(serviceName, restartAt)
		log.Printf("post_update_healthcheck restart_timestamp=%s healthcheck_timestamp=%s service_name=%s service_state=%s service_failed=%s main_pid=%s process_running=%s process_command=%q",
			restartAt.Format(time.RFC3339), time.Now().UTC().Format(time.RFC3339), serviceName, diag["service_status"], diag["service_failed"], diag["main_pid"], diag["process_running"], diag["process_command"])
		status := diag["service_status"]
		processRunning := diag["process_running"] == "true"
		if status == "active" && processRunning {
			// Type=simple may be active briefly before the wrapper exits.
			// Require a second observation before reporting startup success.
			if healthy {
				return nil
			}
			healthy = true
			lastErr = fmt.Errorf("service %s has not remained healthy yet", serviceName)
			if attempt < 6 {
				time.Sleep(time.Second)
				continue
			}
		} else {
			healthy = false
			lastErr = fmt.Errorf("service %s not healthy (state=%s process_running=%t)", serviceName, status, processRunning)
		}
		if attempt < 6 {
			time.Sleep(5 * time.Second)
		}
	}
	diag := collectServiceDiagnosticsSince(serviceName, restartAt)
	return fmt.Errorf("%w; diagnostics=%v", lastErr, diag)
}

func copyDir(source, target string) error {
	entries, err := os.ReadDir(source)
	if err != nil {
		if os.IsNotExist(err) {
			return nil
		}
		return fmt.Errorf("read dir %s: %w", source, err)
	}
	if err := os.MkdirAll(target, instanceDirMode); err != nil {
		return fmt.Errorf("create dir %s: %w", target, err)
	}
	for _, entry := range entries {
		srcPath := filepath.Join(source, entry.Name())
		dstPath := filepath.Join(target, entry.Name())
		info, err := entry.Info()
		if err != nil {
			return fmt.Errorf("stat %s: %w", srcPath, err)
		}
		if entry.IsDir() {
			if err := copyDir(srcPath, dstPath); err != nil {
				return err
			}
			continue
		}
		if err := copyFile(srcPath, dstPath, info.Mode()); err != nil {
			return err
		}
	}
	return nil
}

func copyFile(source, target string, mode os.FileMode) (err error) {
	srcFile, err := os.Open(source)
	if err != nil {
		return fmt.Errorf("open %s: %w", source, err)
	}
	defer func() {
		if closeErr := srcFile.Close(); closeErr != nil && err == nil {
			err = fmt.Errorf("close %s: %w", source, closeErr)
		}
	}()

	dstFile, err := os.OpenFile(target, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, mode)
	if err != nil {
		return fmt.Errorf("open %s: %w", target, err)
	}
	defer func() {
		if closeErr := dstFile.Close(); closeErr != nil && err == nil {
			err = fmt.Errorf("close %s: %w", target, closeErr)
		}
	}()

	if _, err := io.Copy(dstFile, srcFile); err != nil {
		return fmt.Errorf("copy %s: %w", source, err)
	}
	return nil
}

func chownRecursive(path string, uid, gid int) error {
	entries, err := os.ReadDir(path)
	if err != nil {
		if os.IsNotExist(err) {
			return nil
		}
		return fmt.Errorf("read dir %s: %w", path, err)
	}
	for _, entry := range entries {
		entryPath := filepath.Join(path, entry.Name())
		if err := os.Chown(entryPath, uid, gid); err != nil {
			return fmt.Errorf("chown %s: %w", entryPath, err)
		}
		if entry.IsDir() {
			if err := chownRecursive(entryPath, uid, gid); err != nil {
				return err
			}
		}
	}
	return nil
}

func defaultInstanceBaseDir() string {
	baseDir := strings.TrimSpace(os.Getenv("EASYWI_INSTANCE_BASE_DIR"))
	if baseDir != "" {
		return baseDir
	}
	return "/home"
}
