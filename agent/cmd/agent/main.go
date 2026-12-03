package main

import (
	"context"
	"encoding/json"
	"flag"
	"fmt"
	"os"
	"os/signal"
	"runtime"
	"sort"
	"strings"
	"sync"
	"syscall"
	"time"

	"easywi/agent/internal/api"
	"easywi/agent/internal/config"
	"easywi/agent/internal/jobs"
	"easywi/agent/internal/logging"
	"easywi/agent/internal/metrics"
	"easywi/agent/internal/system"
	"easywi/agent/internal/trace"
	"easywi/agent/internal/vmconsole"
)

var (
	version = "0.0.0-dev"
	commit  = "unknown"
	date    = "unknown"
)

// agentExecutablePath is set at startup and used by buildSystemdExecStart so that
// game server units reference the agent binary itself (via --wrapper) instead of
// requiring a separately-installed easywi-wrapper binary.
var agentExecutablePath string

func init() {
	if path, err := os.Executable(); err == nil {
		agentExecutablePath = path
	}
}

func main() {
	if len(os.Args) > 1 && os.Args[1] == "game-depot" {
		if err := runGameDepotCLI(os.Args[2:]); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if handled := handleMailCLI(os.Args[1:]); handled {
		return
	}
	vmConsoleGateway := flag.Bool("vm-console-gateway", false, "run the panel VM console gateway")
	minecraftPreflight := flag.String("minecraft-preflight", "", "validate Minecraft runtime and restore reserved network settings")
	configPath := flag.String("config", "", "path to agent.conf")
	selfUpdate := flag.Bool("self-update", false, "perform self-update and restart")
	showVersion := flag.Bool("version", false, "print agent version and exit")
	wrapperMode := flag.Bool("wrapper", false, "run as game server console wrapper (internal use)")
	wrapperInstanceID := flag.String("instance-id", "", "instance ID (wrapper mode)")
	wrapperSocketPath := flag.String("command-socket", "", "unix socket path (wrapper mode)")
	flag.Parse()
	if *vmConsoleGateway {
		if err := vmconsole.RunFromEnv(); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}

	if *showVersion {
		fmt.Printf("easywi-agent %s (commit=%s date=%s)\n", version, commit, date)
		return
	}

	if *minecraftPreflight != "" {
		if err := runMinecraftPreflight(*minecraftPreflight); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *wrapperMode {
		runWrapper(*wrapperInstanceID, *wrapperSocketPath, flag.Args())
		return
	}

	cfg, err := config.Load(*configPath)
	if err != nil {
		logger := logging.NewJSONLogger(os.Stdout, "agent", "")
		logger.Error(context.Background(), "agent.startup_failed", "CONFIG_LOAD_FAILED", fmt.Sprintf("load config: %v", err), nil)
		os.Exit(1)
	}
	logger := logging.NewJSONLogger(os.Stdout, "agent", cfg.AgentID)

	if *selfUpdate {
		if err := system.SelfUpdate(context.Background(), system.UpdateOptions{DownloadURL: cfg.UpdateURL, SHA256: cfg.UpdateSHA256}); err != nil {
			logger.Error(context.Background(), "agent.self_update_failed", "SELF_UPDATE_FAILED", fmt.Sprintf("self update failed: %v", err), nil)
			os.Exit(1)
		}
		return
	}

	lock, err := system.AcquireAgentProcessLock()
	if err != nil {
		logger.Error(context.Background(), "agent.lock_failed", "AGENT_ALREADY_RUNNING", fmt.Sprintf("agent process lock failed: %v; if this is an update, stop easywi-agent via systemd before starting the new binary", err), nil)
		os.Exit(1)
	}
	defer func() { _ = lock.Release() }()

	if runtime.GOOS == "linux" && os.Geteuid() == 0 {
		if err := system.EnsureInstalledAgentExecutable(agentExecutablePath); err != nil {
			logger.Error(context.Background(), "agent.binary_permissions_repair_failed", "AGENT_BINARY_PERMISSIONS", err.Error(), nil)
		}
		if err := ensureConsoleRuntimeParents("/run/easywi"); err != nil {
			logger.Error(context.Background(), "agent.runtime_init_failed", "RUNTIME_INIT_FAILED", err.Error(), nil)
			os.Exit(1)
		}
	}

	client, err := api.NewClient(cfg.APIURL, cfg.AgentID, cfg.Secret, version)
	if err != nil {
		logger.Error(context.Background(), "agent.client_init_failed", "CLIENT_INIT_FAILED", fmt.Sprintf("init api client: %v", err), nil)
		os.Exit(1)
	}
	client.RetryPolicy.RequestTimeout = cfg.RequestTimeout
	client.Client = api.NewRetryHTTPClient(client.RetryPolicy)

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	run(ctx, client, cfg, *configPath, logger)
}

func handleMailCLI(args []string) bool {
	if len(args) == 0 || strings.ToLower(strings.TrimSpace(args[0])) != "mail" {
		return false
	}
	if len(args) < 2 {
		fmt.Println("usage: agent mail <install|healthcheck> [--dry-run]")
		os.Exit(2)
	}
	cmd := strings.ToLower(strings.TrimSpace(args[1]))
	switch cmd {
	case "install":
		dryRun := false
		for _, arg := range args[2:] {
			if strings.TrimSpace(arg) == "--dry-run" {
				dryRun = true
			}
		}
		if dryRun {
			fmt.Println("mail install dry-run:")
			fmt.Println("- install packages: postfix + dovecot stack")
			fmt.Println("- create role files + map files")
			fmt.Println("- ensure vmail uid/gid + permissions")
			fmt.Println("- write postfix/dovecot managed config")
			fmt.Println("- build postmap databases")
			fmt.Println("- reload/restart services")
			fmt.Println("- run mail healthcheck report")
			return true
		}
		out, err := ensureBaseForRole("mail")
		if err != nil {
			fmt.Printf("mail install failed: %v\n%s\n", err, out)
			os.Exit(1)
		}
		fmt.Println(out)
		printMailInstallReport()
		return true
	case "healthcheck":
		printMailInstallReport()
		return true
	default:
		fmt.Println("usage: agent mail <install|healthcheck> [--dry-run]")
		os.Exit(2)
	}
	return true
}

func printMailInstallReport() {
	snapshot := getMailHealthSnapshot(true)
	fmt.Println("mail installation report:")
	fmt.Printf("- overall: %s\n", strings.ToUpper(snapshot.Overall))
	for _, c := range snapshot.Checks {
		state := strings.ToUpper(c.Status)
		if strings.TrimSpace(c.Message) != "" {
			fmt.Printf("- %s: %s (%s)\n", c.Key, state, c.Message)
		} else {
			fmt.Printf("- %s: %s\n", c.Key, state)
		}
	}
}

func run(ctx context.Context, client *api.Client, cfg config.Config, configPath string, logger *logging.JSONLogger) {
	heartbeatTicker := time.NewTicker(cfg.HeartbeatInterval)
	pollTicker := time.NewTicker(cfg.PollInterval)
	defer heartbeatTicker.Stop()
	defer pollTicker.Stop()

	maxConcurrency := resolveMaxConcurrency(cfg.MaxConcurrency, 0)
	roles := collectRoles()
	metadata := collectMetadata(cfg)
	storageDiagnosticDirs := gameStorageDiagnosticDirectories(cfg.FileBaseDirs)
	globalJournalStreams = newJournalStreamManager(cfg.MaxJournalStreams, cfg.StreamTTL)
	runner := newJobRunner(maxConcurrency, cfg.MaxJournalStreams)
	agentID := cfg.AgentID
	reinstallReports := newKVMReinstallReports(client.BaseURL.String(), agentID, func(ctx context.Context, jobID string, result orchestratorResult) error {
		return client.FinishAgentJob(ctx, agentID, jobID, result.status, result.logText, result.errorText, result.resultPayload)
	})
	globalInstanceLocks = runner.locks
	lastCredentialRefresh := time.Time{}
	credentialRefreshCooldown := 2 * time.Minute

	startServiceServer(ctx, cfg)
	metricsQueue := make([]map[string]any, 0, 120)

	stats := collectStats(version, roles)
	if metricSnapshot, ok := stats["metrics"].(map[string]any); ok {
		metricsQueue = append(metricsQueue, metricSnapshot)
	}
	if err := client.SendHeartbeat(ctx, stats, roles, metadata, "online"); err != nil {
		logger.Error(ctx, "agent.heartbeat_failed", "HEARTBEAT_FAILED", fmt.Sprintf("heartbeat failed: %v", err), nil)
		if tryRefreshAgentCredentials(ctx, client, &cfg, configPath, err, &lastCredentialRefresh, credentialRefreshCooldown, logger) {
			logger.Info(ctx, "agent.credentials_refreshed", "agent credentials refreshed; retrying heartbeat", nil)
			if retryErr := client.SendHeartbeat(ctx, stats, roles, metadata, "online"); retryErr != nil {
				logger.Error(ctx, "agent.heartbeat_retry_failed", "HEARTBEAT_RETRY_FAILED", fmt.Sprintf("heartbeat retry failed: %v", retryErr), nil)
			}
		}
	} else if len(metricsQueue) > 0 {
		if err := client.SendMetricsBatch(ctx, metricsQueue); err == nil {
			metricsQueue = metricsQueue[:0]
		}
	}

	for {
		select {
		case <-ctx.Done():
			return
		case <-heartbeatTicker.C:
			roles = collectRoles()
			metadata = collectMetadata(cfg)
			stats := collectStats(version, roles)
			if metricSnapshot, ok := stats["metrics"].(map[string]any); ok {
				metricsQueue = append(metricsQueue, metricSnapshot)
				if len(metricsQueue) > 120 {
					metricsQueue = metricsQueue[len(metricsQueue)-120:]
				}
			}
			if err := client.SendHeartbeat(ctx, stats, roles, metadata, "online"); err != nil {
				logger.Error(ctx, "agent.heartbeat_failed", "HEARTBEAT_FAILED", fmt.Sprintf("heartbeat failed: %v", err), nil)
				if tryRefreshAgentCredentials(ctx, client, &cfg, configPath, err, &lastCredentialRefresh, credentialRefreshCooldown, logger) {
					logger.Info(ctx, "agent.credentials_refreshed", "agent credentials refreshed; heartbeat will use the new secret", nil)
				}
			} else if len(metricsQueue) > 0 {
				batch := metricsQueue
				if len(batch) > 50 {
					batch = batch[:50]
				}
				if err := client.SendMetricsBatch(ctx, batch); err == nil {
					metricsQueue = metricsQueue[len(batch):]
				}
			}
		case <-pollTicker.C:
			jobsList, reportedConcurrency, err := client.PollJobs(ctx)
			if err != nil {
				logger.Error(ctx, "agent.poll_jobs_failed", "POLL_JOBS_FAILED", fmt.Sprintf("poll jobs failed: %v", err), nil)
				if tryRefreshAgentCredentials(ctx, client, &cfg, configPath, err, &lastCredentialRefresh, credentialRefreshCooldown, logger) {
					logger.Info(ctx, "agent.credentials_refreshed", "agent credentials refreshed after poll auth failure", nil)
				}
				continue
			}
			maxConcurrency = resolveMaxConcurrency(maxConcurrency, reportedConcurrency)
			logSender := newApiJobLogSender(client)
			for _, job := range jobsList {
				jobCopy := job
				instanceLock, lockMode, isStream := resolveJobScheduling(jobCopy)
				runner.Submit(jobTask{
					job:          jobCopy,
					instanceLock: instanceLock,
					lockMode:     lockMode,
					isStream:     isStream,
					handler: func(job jobs.Job) {
						jobCorrelationID := payloadValue(job.Payload, "correlation_id", "request_id", "trace_id")
						if strings.TrimSpace(job.CorrelationID) != "" {
							jobCorrelationID = job.CorrelationID
						}
						jobCtx := trace.WithIDs(ctx, payloadValue(job.Payload, "request_id"), jobCorrelationID)
						if err := client.StartJob(jobCtx, job.ID); err != nil {
							logger.Error(jobCtx, "agent.start_job_failed", "START_JOB_FAILED", fmt.Sprintf("start job failed: %v", err), map[string]any{"job_id": job.ID})
							return
						}
						stopLeaseRenewal := renewGameDepotJobLease(jobCtx, client, job)
						result, afterSubmit := handleJob(job, withConsoleLogMirroring(job, logSender), storageDiagnosticDirs)
						stopLeaseRenewal()
						if err := client.SubmitJobResult(jobCtx, result); err != nil {
							logger.Error(jobCtx, "agent.submit_job_result_failed", "SUBMIT_JOB_RESULT_FAILED", fmt.Sprintf("submit job result failed: %v", err), map[string]any{"job_id": job.ID})
							return
						}
						if afterSubmit != nil {
							if err := afterSubmit(); err != nil {
								logger.Error(jobCtx, "agent.post_submit_failed", "POST_SUBMIT_FAILED", fmt.Sprintf("post-submit job action failed: %v", err), map[string]any{"job_id": job.ID})
							}
						}
					},
				})
			}

			orchestratorJobs, reportedAgentConcurrency, err := client.PollAgentJobs(ctx, cfg.AgentID, maxConcurrency)
			if err != nil {
				logger.Error(ctx, "agent.poll_orchestrator_jobs_failed", "POLL_ORCHESTRATOR_FAILED", fmt.Sprintf("poll orchestrator jobs failed: %v", err), nil)
				if tryRefreshAgentCredentials(ctx, client, &cfg, configPath, err, &lastCredentialRefresh, credentialRefreshCooldown, logger) {
					logger.Info(ctx, "agent.credentials_refreshed", "agent credentials refreshed after orchestrator poll auth failure", nil)
				}
				continue
			}
			maxConcurrency = resolveMaxConcurrency(cfg.MaxConcurrency, reportedAgentConcurrency)
			runner.SetLimit(maxConcurrency)
			reportCtx, cancelReport := context.WithTimeout(ctx, 4*time.Second)
			if err := reinstallReports.retry(reportCtx); err != nil {
				logger.Error(ctx, "agent.replay_kvm_reinstall_result_failed", "REPLAY_KVM_REINSTALL_RESULT_FAILED", fmt.Sprintf("KVM reinstallation result delivery failed: %v", err), nil)
			}
			cancelReport()
			for _, job := range orchestratorJobs {
				jobCopy := job
				runner.Submit(jobTask{
					job:      jobCopy,
					lockMode: jobLockNone,
					handler: func(job jobs.Job) {
						jobCorrelationID := payloadValue(job.Payload, "correlation_id", "request_id", "trace_id")
						if strings.TrimSpace(job.CorrelationID) != "" {
							jobCorrelationID = job.CorrelationID
						}
						jobCtx := trace.WithIDs(ctx, payloadValue(job.Payload, "request_id"), jobCorrelationID)
						if err := client.StartAgentJob(jobCtx, cfg.AgentID, job.ID); err != nil {
							logger.Error(jobCtx, "agent.start_orchestrator_job_failed", "START_ORCHESTRATOR_JOB_FAILED", fmt.Sprintf("start orchestrator job failed: %v", err), map[string]any{"job_id": job.ID})
							return
						}
						report, reportErr := reinstallReports.track(job)
						var result orchestratorResult
						if reportErr != nil {
							result = kvmFailure(fmt.Sprintf("KVM reinstallation result tracking unavailable: %v", reportErr))
						} else {
							result = handleOrchestratorJob(job)
						}
						snapshotLength := 0
						snapshotPresent := false
						resultPayloadKeys := ""
						if result.resultPayload != nil {
							keys := make([]string, 0, len(result.resultPayload))
							for k := range result.resultPayload {
								keys = append(keys, k)
							}
							sort.Strings(keys)
							resultPayloadKeys = strings.Join(keys, ",")
							if snapshotValue, ok := result.resultPayload["snapshot"].(string); ok {
								snapshotLength = len(strings.TrimSpace(snapshotValue))
								snapshotPresent = snapshotLength > 0
							}
						}
						logger.Info(jobCtx, "agent.finish_orchestrator_job_payload", "finishing orchestrator job", map[string]any{
							"job_id":              job.ID,
							"job_type":            job.Type,
							"result_status":       result.status,
							"result_payload_keys": resultPayloadKeys,
							"snapshot_present":    snapshotPresent,
							"snapshot_length":     snapshotLength,
							"error_text":          result.errorText,
						})
						if err := reinstallReports.finish(jobCtx, report, job.ID, result); err != nil {
							logger.Error(jobCtx, "agent.finish_orchestrator_job_failed", "FINISH_ORCHESTRATOR_JOB_FAILED", fmt.Sprintf("finish orchestrator job failed: %v", err), map[string]any{"job_id": job.ID})
						}
					},
				})
			}
		}
	}
}

func tryRefreshAgentCredentials(ctx context.Context, client *api.Client, cfg *config.Config, configPath string, requestErr error, lastRefresh *time.Time, cooldown time.Duration, logger *logging.JSONLogger) bool {
	if !isAuthFailure(requestErr) {
		return false
	}
	if strings.TrimSpace(cfg.BootstrapToken) == "" {
		logger.Error(ctx, "agent.credentials_refresh_skipped", "BOOTSTRAP_TOKEN_MISSING", "agent auth failed, but bootstrap_token is not configured; cannot auto-refresh credentials", nil)
		return false
	}
	if !lastRefresh.IsZero() && time.Since(*lastRefresh) < cooldown {
		return false
	}

	secret, err := client.RefreshSecretWithBootstrap(ctx, cfg.BootstrapToken, runtime.GOOS)
	*lastRefresh = time.Now()
	if err != nil {
		logger.Error(ctx, "agent.credentials_refresh_failed", "CREDENTIAL_REFRESH_FAILED", fmt.Sprintf("auto-refresh agent credentials failed: %v", err), nil)
		return false
	}

	client.Secret = secret
	cfg.Secret = secret
	if err := config.UpdateSecret(configPath, secret); err != nil {
		logger.Error(ctx, "agent.secret_persist_failed", "SECRET_PERSIST_FAILED", fmt.Sprintf("warning: refreshed secret but failed to persist to config: %v", err), nil)
	} else {
		logger.Info(ctx, "agent.secret_persisted", "agent secret refreshed and persisted to config", nil)
	}

	return true
}

func isAuthFailure(err error) bool {
	if err == nil {
		return false
	}
	msg := strings.ToLower(err.Error())
	return strings.Contains(msg, "api error 401") || strings.Contains(msg, "unauthorized")
}

func resolveMaxConcurrency(configured int, reported int) int {
	if configured < 1 {
		configured = 1
	}
	if reported <= 0 {
		return configured
	}
	if reported < configured {
		return reported
	}
	return configured
}

type jobLockMode int

const (
	jobLockNone jobLockMode = iota
	jobLockRead
	jobLockWrite
)

type jobTask struct {
	job          jobs.Job
	instanceLock string
	lockMode     jobLockMode
	isStream     bool
	handler      func(jobs.Job)
}

type jobRunner struct {
	tasks         chan jobTask
	stopWorker    chan struct{}
	locks         *instanceLockManager
	streamLimiter chan struct{}
	maxStreamJobs int
	mu            sync.Mutex
	limit         int
}

var scheduledInstanceLocks = newInstanceLockManager()

func newJobRunner(limit int, maxStreamJobs int) *jobRunner {
	if maxStreamJobs < 1 {
		maxStreamJobs = 1
	}
	runner := &jobRunner{
		tasks:         make(chan jobTask, 200),
		stopWorker:    make(chan struct{}, 200),
		locks:         scheduledInstanceLocks,
		streamLimiter: make(chan struct{}, maxStreamJobs),
		maxStreamJobs: maxStreamJobs,
	}
	runner.SetLimit(limit)
	return runner
}

func (r *jobRunner) SetLimit(limit int) {
	if limit < 1 {
		limit = 1
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	if limit == r.limit {
		return
	}
	if limit > r.limit {
		for i := r.limit; i < limit; i++ {
			go r.worker()
		}
	} else {
		for i := limit; i < r.limit; i++ {
			r.stopWorker <- struct{}{}
		}
	}
	r.limit = limit
}

func (r *jobRunner) Submit(task jobTask) {
	if task.handler == nil {
		return
	}
	r.tasks <- task
}

func (r *jobRunner) worker() {
	for {
		select {
		case task := <-r.tasks:
			r.execute(task)
		case <-r.stopWorker:
			return
		}
	}
}

func (r *jobRunner) execute(task jobTask) {
	run := func() {
		task.handler(task.job)
	}
	if task.isStream {
		r.streamLimiter <- struct{}{}
		defer func() { <-r.streamLimiter }()
	}
	switch task.lockMode {
	case jobLockRead:
		r.locks.WithReadLock(task.instanceLock, run)
	case jobLockWrite:
		r.locks.WithWriteLock(task.instanceLock, run)
	default:
		run()
	}
}

type instanceLockManager struct {
	mu    sync.Mutex
	locks map[string]*instanceRWLock
}

type instanceRWLock struct {
	mu             sync.Mutex
	cond           *sync.Cond
	activeReaders  int
	activeWriter   bool
	pendingWriters int
}

func newInstanceLockManager() *instanceLockManager {
	return &instanceLockManager{locks: map[string]*instanceRWLock{}}
}

func newInstanceRWLock() *instanceRWLock {
	lock := &instanceRWLock{}
	lock.cond = sync.NewCond(&lock.mu)
	return lock
}

func (m *instanceLockManager) getLock(key string) *instanceRWLock {
	m.mu.Lock()
	defer m.mu.Unlock()
	lock, ok := m.locks[key]
	if !ok {
		lock = newInstanceRWLock()
		m.locks[key] = lock
	}
	return lock
}

func (m *instanceLockManager) WithReadLock(key string, fn func()) {
	if key == "" {
		fn()
		return
	}
	lock := m.getLock(key)
	lock.mu.Lock()
	for lock.activeWriter || lock.pendingWriters > 0 {
		lock.cond.Wait()
	}
	lock.activeReaders++
	lock.mu.Unlock()

	defer func() {
		lock.mu.Lock()
		lock.activeReaders--
		if lock.activeReaders == 0 {
			lock.cond.Broadcast()
		}
		lock.mu.Unlock()
	}()
	fn()
}

func (m *instanceLockManager) WithWriteLock(key string, fn func()) {
	if key == "" {
		fn()
		return
	}
	lock := m.getLock(key)
	lock.mu.Lock()
	lock.pendingWriters++
	for lock.activeWriter || lock.activeReaders > 0 {
		lock.cond.Wait()
	}
	lock.pendingWriters--
	lock.activeWriter = true
	lock.mu.Unlock()

	defer func() {
		lock.mu.Lock()
		lock.activeWriter = false
		lock.cond.Broadcast()
		lock.mu.Unlock()
	}()
	fn()
}

func resolveJobScheduling(job jobs.Job) (instanceLock string, lockMode jobLockMode, isStream bool) {
	instanceID := ""
	if job.Payload != nil {
		if value, ok := job.Payload["instance_id"]; ok {
			instanceID = strings.TrimSpace(payloadString(value))
		}
	}
	if instanceID != "" {
		instanceLock = "instance:" + instanceID
	}

	jobType, _ := normalizeJobType(job.Type)
	if jobType == "agent.update" || jobType == "agent.self_update" {
		return "agent:self-update", jobLockWrite, false
	}
	switch jobType {
	case "sniper.install", "sniper.update", "sniper.rollback":
		return instanceLock, jobLockWrite, false
	}
	if strings.HasPrefix(jobType, "instance.") {
		switch jobType {
		case "instance.start", "instance.stop", "instance.restart", "instance.create", "instance.delete", "instance.config.apply", "instance.reinstall", gameSwitchJobType, "instance.backup.restore", "instance.backup.delete", "instance.files.write", "instance.files.delete", "instance.files.mkdir":
			return instanceLock, jobLockWrite, false
		case "instance.logs.tail":
			return instanceLock, jobLockRead, true
		default:
			return instanceLock, jobLockRead, false
		}
	}

	return "", jobLockNone, false
}

var globalJournalStreams = newJournalStreamManager(4, 75*time.Second)
var globalInstanceLocks = newInstanceLockManager()

var jobTypeAliases = map[string]string{
	"database.rotate_password": "database.password.rotate",
	"instance.files.listing":   "instance.files.list",
	"instance.files.download":  "instance.files.read",
	"instance.files.upload":    "instance.files.write",
	"webspace.files.listing":   "webspace.files.list",
	"webspace.files.download":  "webspace.files.read",
	"webspace.files.upload":    "webspace.files.write",
}

func normalizeJobType(jobType string) (string, bool) {
	canonical, ok := jobTypeAliases[jobType]
	if !ok {
		return jobType, false
	}
	return canonical, true
}

func collectStats(version string, roles []string) map[string]any {
	stats := map[string]any{
		"version":         version,
		"go_version":      runtime.Version(),
		"os":              runtime.GOOS,
		"arch":            runtime.GOARCH,
		"roles":           roles,
		"os_provider":     detectOSProvider(),
		"services":        collectServiceStatus(roles),
		"reboot_required": isRebootRequired(),
		"metrics":         metrics.Collect(),
	}
	if snapshot, err := mailMetricsCollector.Collect(context.Background()); err == nil {
		if snapshot.Meta != nil {
			if mail, ok := snapshot.Meta["mail"]; ok {
				stats["mail"] = mail
			}
			if warnings, ok := snapshot.Meta["warnings"]; ok {
				stats["mail_warnings"] = warnings
			}
		}
	}
	if usage := collectKVMUsage(); usage != nil {
		stats["kvm_usage"] = usage
	}
	return stats
}

func handleJob(job jobs.Job, logSender JobLogSender, storageDiagnosticDirs []string) (jobs.Result, func() error) {
	jobType, _ := normalizeJobType(job.Type)
	if err := ensureJobSupportedByPlatform(jobType); err != nil {
		return failureResult(job.ID, err)
	}

	switch jobType {
	case "agent.update":
		return handleAgentUpdate(job)
	case "agent.self_update":
		return handleAgentUpdate(job)
	case "agent.diagnostics":
		return handleAgentDiagnostics(job)
	case "os.update":
		return handleOSUpdate(job)
	case "os.reboot":
		return handleOSReboot(job)
	case "server.update.check":
		return handleServerUpdateCheck(job)
	case "server.update.run":
		return handleServerUpdateRun(job)
	case "role.ensure_base":
		return handleRoleEnsureBase(job)
	case "security.ensure_base":
		return handleSecurityEnsureBase(job)
	case "game.ensure_base":
		return handleGameEnsureBase(job)
	case "web.ensure_base":
		return handleWebEnsureBase(job)
	case "web.stack_reload":
		return handleWebStackReload(job)
	case "mail.ensure_base":
		return handleMailEnsureBase(job)
	case "dns.ensure_base":
		return handleDnsEnsureBase(job)
	case "db.ensure_base":
		return handleDbEnsureBase(job)
	case "webspace.create":
		return handleWebspaceCreate(job)
	case "webspace.update":
		return handleWebspaceUpdate(job)
	case "webspace.apply":
		return handleWebspaceApply(job)
	case "webspace.provision":
		return handleWebspaceCreate(job)
	case "webspace.backup":
		return handleWebspaceBackup(job)
	case "webspace.restore":
		return handleWebspaceRestore(job)
	case "webspace.logs.tail":
		return handleWebspaceLogsTail(job)
	case "webspace.cron.update":
		return handleWebspaceCronUpdate(job)
	case "webspace.git.deploy":
		return handleWebspaceGitDeploy(job)
	case "webspace.composer.install":
		return handleWebspaceComposerInstall(job)
	case "webspace.domain.apply":
		return handleWebspaceDomainApply(job)
	case "domain.add":
		return handleDomainAdd(job)
	case "domain.ssl.issue":
		return handleDomainSSLIssue(job)
	case "domain.ssl.renew":
		return handleDomainSSLRenew(job)
	case "domain.ssl.revoke":
		return handleDomainSSLRevoke(job)
	case "roundcube.install":
		return handleRoundcubeInstall(job)
	case "roundcube.deploy":
		return handleRoundcubeDeploy(job)
	case "mail.domain.create":
		return handleMailDomainCreate(job)
	case "mail.dkim.rotate":
		return handleMailDkimRotate(job)
	case "mail.dns.validate":
		return handleMailDNSValidate(job)
	case "database.create":
		return handleDatabaseCreate(job)
	case "database.password.reset":
		return handleDatabasePasswordReset(job)
	case "database.password.rotate":
		return handleDatabasePasswordRotate(job)
	case "database.user.create":
		return handleDatabaseUserCreate(job)
	case "database.grant.apply":
		return handleDatabaseGrantApply(job)
	case "database.delete":
		return handleDatabaseDelete(job)
	case "voice.probe":
		return handleVoiceProbe(job)
	case "voice.action.start":
		return handleVoiceAction(job, "start")
	case "voice.action.stop":
		return handleVoiceAction(job, "stop")
	case "voice.action.restart":
		return handleVoiceAction(job, "restart")
	case "mail.alias.create":
		return handleMailAliasCreate(job)
	case "mail.alias.update":
		return handleMailAliasUpdate(job)
	case "mail.alias.delete":
		return handleMailAliasDelete(job)
	case "mail.alias.enable":
		return handleMailAliasEnable(job)
	case "mail.alias.disable":
		return handleMailAliasDisable(job)
	case "mailbox.create":
		return handleMailboxCreate(job)
	case "mailbox.password.reset":
		return handleMailboxPasswordReset(job)
	case "mailbox.quota.update":
		return handleMailboxQuotaUpdate(job)
	case "mailbox.enable":
		return handleMailboxEnable(job)
	case "mailbox.disable":
		return handleMailboxDisable(job)
	case "mailbox.delete":
		return handleMailboxDelete(job)
	case "mailbox.policy.update":
		return handleMailboxPolicyUpdate(job)
	case "dns.zone.create":
		return handleDNSZoneCreate(job)
	case "dns.record.create":
		return handleDNSRecordCreate(job)
	case "dns.record.update":
		return handleDNSRecordUpdate(job)
	case "dns.record.delete":
		return handleDNSRecordDelete(job)
	case "mariadb.db.create":
		return handleMariaDBDatabaseCreate(job)
	case "mariadb.user.create":
		return handleMariaDBUserCreate(job)
	case "mariadb.grant.apply":
		return handleMariaDBGrantApply(job)
	case "postgres.db.create":
		return handlePostgresDatabaseCreate(job)
	case "postgres.role.create":
		return handlePostgresRoleCreate(job)
	case "postgres.grant.apply":
		return handlePostgresGrantApply(job)
	case "instance.create":
		return handleInstanceCreate(job, logSender)
	case "instance.start":
		return handleInstanceStart(job, logSender)
	case "instance.stop":
		return handleInstanceStop(job, logSender)
	case "instance.restart":
		return handleInstanceRestart(job, logSender)
	case "instance.delete":
		return handleInstanceDelete(job)
	case "instance.logs.tail":
		return handleInstanceLogsTail(job, logSender)
	case "instance.console.command":
		return handleInstanceConsoleCommand(job, logSender)
	case "instance.reinstall":
		return handleInstanceReinstall(job, logSender)
	case gameSwitchJobType:
		return handleInstanceGameSwitch(job, logSender)
	case "instance.backup.create":
		return handleInstanceBackupCreate(job)
	case "instance.backup.delete":
		return handleInstanceBackupDelete(job)
	case "instance.backup.restore":
		return handleInstanceBackupRestore(job)
	case "instance.addon.install":
		return handleInstanceAddonInstall(job)
	case "instance.addon.update":
		return handleInstanceAddonUpdate(job)
	case "instance.addon.remove":
		return handleInstanceAddonRemove(job)
	case "instance.disk.scan":
		return handleInstanceDiskScan(job)
	case "instance.disk.top":
		return handleInstanceDiskTop(job)
	case "instance.files.list":
		return handleInstanceFilesList(job)
	case "instance.files.read":
		return handleInstanceFileRead(job)
	case "instance.files.write":
		return handleInstanceFileWrite(job)
	case "instance.files.delete":
		return handleInstanceFileDelete(job)
	case "instance.files.mkdir":
		return handleInstanceFileMkdir(job)
	case "instance.sftp.credentials.reset":
		return handleInstanceSftpCredentialsReset(job)
	case "webspace.sftp.credentials.reset":
		return handleWebspaceSftpCredentialsReset(job)
	case "instance.config.apply":
		return handleInstanceConfigApply(job)
	case "instance.watchdog.check":
		return handleInstanceWatchdogCheck(job, logSender)
	case "core.ssh.policy.apply":
		return handleCoreSshPolicyApply(job)
	case "instance.query.check":
		return handleInstanceQueryCheck(job)
	case "instance.sftp.access.enable":
		return handleInstanceSftpAccessEnable(job)
	case "instance.sftp.access.reset_password":
		return handleInstanceSftpAccessResetPassword(job)
	case "instance.sftp.access.keys":
		return handleInstanceSftpAccessKeys(job)
	case "instance.sftp.access.disable":
		return handleInstanceSftpAccessDisable(job)
	case "sniper.install":
		return handleSniperInstall(job, logSender)
	case "sniper.update":
		return handleSniperUpdate(job, logSender)
	case "sniper.shared_update":
		return handleSniperSharedUpdate(job, logSender)
	case "sniper.depot.refresh":
		return handleGameDepotRefresh(job, logSender)
	case "gameserver.storage.diagnostics":
		return handleGameStorageDiagnostics(job, storageDiagnosticDirs)
	case "node.disk.stat":
		return handleNodeDiskStat(job)
	case "webspace.files.list":
		return handleWebspaceFilesList(job)
	case "webspace.files.read":
		return handleWebspaceFileRead(job)
	case "webspace.files.write":
		return handleWebspaceFileWrite(job)
	case "webspace.files.delete":
		return handleWebspaceFileDelete(job)
	case "webspace.delete":
		return handleWebspaceDelete(job)
	case "webspace.files.mkdir":
		return handleWebspaceFileMkdir(job)
	case "windows.service.start":
		return handleWindowsServiceStart(job)
	case "windows.service.stop":
		return handleWindowsServiceStop(job)
	case "windows.service.restart":
		return handleWindowsServiceRestart(job)
	case "firewall.open_ports":
		return handleFirewallOpen(job.ID, job.Payload)
	case "firewall.close_ports":
		return handleFirewallClose(job.ID, job.Payload)
	case "fail2ban.policy.apply":
		return handleFail2banPolicyApply(job)
	case "fail2ban.status.check":
		return handleFail2banStatusCheck(job)
	case "ddos.policy.apply":
		return handleDdosPolicyApply(job)
	case "ddos.status.check":
		return handleDdosStatusCheck(job)
	case "security.ruleset.apply":
		return handleSecurityRuleSetApply(job)
	case "security.ruleset.rollback":
		return handleSecurityRuleSetRollback(job)
	case "security.events.collect":
		return handleSecurityEventsCollect(job)
	case "ts3.create":
		return handleTs3Create(job, logSender)
	case "ts3.start":
		return handleTs3Start(job)
	case "ts3.stop":
		return handleTs3Stop(job)
	case "ts3.restart":
		return handleTs3Restart(job)
	case "ts3.update":
		return handleTs3Update(job)
	case "ts3.backup":
		return handleTs3Backup(job)
	case "ts3.restore":
		return handleTs3Restore(job)
	case "ts3.token.reset":
		return handleTs3TokenReset(job)
	case "ts3.slots.set":
		return handleTs3SlotsSet(job)
	case "ts3.logs.export":
		return handleTs3LogsExport(job)
	case "server.reboot.check_required":
		return handleServerRebootCheckRequired(job)
	case "server.reboot.run":
		return handleServerRebootRun(job)
	case "gdpr.anonymize_user":
		return handleGdprAnonymizeUser(job)
	case "server.status.check":
		return handleServerStatusCheck(job)
	default:
		return jobs.Result{
			JobID:     job.ID,
			Status:    "failed",
			Output:    map[string]string{"message": "job received; executor not configured"},
			Completed: time.Now().UTC(),
		}, nil
	}
}

func handleAgentUpdate(job jobs.Job) (jobs.Result, func() error) {
	downloadURL := payloadValue(job.Payload, "download_url", "artifact_url", "url")
	checksumsURL := payloadValue(job.Payload, "checksums_url", "checksum_url", "checksums")
	signatureURL := payloadValue(job.Payload, "signature_url", "checksums_signature_url", "checksum_signature_url")
	assetName := payloadValue(job.Payload, "asset_name")

	if downloadURL == "" || checksumsURL == "" {
		return jobs.Result{
			JobID:     job.ID,
			Status:    "failed",
			Output:    map[string]string{"message": "missing download_url or checksums_url"},
			Completed: time.Now().UTC(),
		}, nil
	}

	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Minute)
	defer cancel()
	updatePlan, err := system.ApplyUpdateFromChecksums(ctx, system.UpdateFromChecksumsOptions{
		DownloadURL:  downloadURL,
		ChecksumsURL: checksumsURL,
		SignatureURL: signatureURL,
		AssetName:    assetName,
	})
	if err != nil {
		return jobs.Result{
			JobID:     job.ID,
			Status:    "failed",
			Output:    map[string]string{"message": err.Error()},
			Completed: time.Now().UTC(),
		}, nil
	}

	result := jobs.Result{
		JobID:     job.ID,
		Status:    "success",
		Output:    map[string]string{"message": "update verified; restarting agent"},
		Completed: time.Now().UTC(),
	}

	return result, func() error {
		if runtime.GOOS == "windows" && updatePlan.UpdatePath != "" {
			return system.ApplyWindowsUpdate(updatePlan)
		}
		return system.RestartOrExit(updatePlan.BinaryPath)
	}
}

func payloadValue(payload map[string]any, keys ...string) string {
	for _, key := range keys {
		if value, ok := payload[key]; ok {
			if stringValue := payloadString(value); stringValue != "" {
				return stringValue
			}
		}
	}
	return ""
}

func payloadString(value any) string {
	switch typed := value.(type) {
	case nil:
		return ""
	case string:
		return typed
	case []byte:
		return string(typed)
	case fmt.Stringer:
		return typed.String()
	case float64, float32, int, int64, int32, uint, uint64, uint32, bool:
		return fmt.Sprint(typed)
	default:
		encoded, err := json.Marshal(typed)
		if err != nil {
			return ""
		}
		return string(encoded)
	}
}
