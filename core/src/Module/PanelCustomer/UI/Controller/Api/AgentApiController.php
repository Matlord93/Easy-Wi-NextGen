<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\UI\Controller\Api;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Config\ScalarValue;
use App\Repository\EntityQueryResult;

use App\Module\Core\Application\AgentMetricsIngestionService;
use App\Module\Core\Application\AgentJwtVerifier;
use App\Module\Core\Application\AgentSignatureVerifier;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Application\FirewallStateManager;
use App\Module\Core\Application\GdprAnonymizer;
use App\Module\Core\Application\InstanceFilesystemResolver;
use App\Module\Core\Application\JobLogger;
use App\Module\Core\Application\NodeDiskProtectionService;
use App\Module\Core\Application\NotificationService;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Certificate;
use App\Module\Core\Domain\Entity\DdosPolicy;
use App\Module\Core\Domain\Entity\DdosStatus;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\InstanceMetricSample;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\JobResult;
use App\Module\Core\Domain\Entity\MailLog;
use App\Module\Core\Domain\Entity\MetricSample;
use App\Module\Core\Domain\Entity\SecurityEvent;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Enum\BackupStatus;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\JobResultStatus;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Module\Gameserver\Application\GameServerPathResolver;
use App\Module\Gameserver\Application\GameserverDepotCache;
use App\Module\Gameserver\Application\GameserverGameSwitcher;
use App\Module\Gameserver\Application\GameserverRuntimeJobs;
use App\Module\Gameserver\Application\InstanceJobPayloadBuilder;
use App\Module\Gameserver\Application\Query\QueryResultNormalizer;
use App\Repository\AgentRepositoryInterface;
use App\Repository\BackupDefinitionRepository;
use App\Repository\BackupRepository;
use App\Repository\BackupTargetRepository;
use App\Repository\DatabaseRepositoryInterface;
use App\Repository\DdosPolicyRepository;
use App\Repository\DdosStatusRepository;
use App\Repository\DomainRepositoryInterface;
use App\Repository\GdprDeletionRequestRepository;
use App\Repository\InstanceMetricSampleRepository;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\InstanceScheduleRepository;
use App\Repository\InstanceSftpCredentialRepositoryInterface;
use App\Repository\JobRepositoryInterface;
use App\Repository\PublicServerRepository;
use App\Repository\SecurityPolicyRevisionRepository;
use App\Repository\Ts3InstanceRepository;
use App\Repository\Ts6InstanceRepository;
use App\Repository\UserRepositoryInterface;
use App\Repository\VoiceInstanceRepository;
use App\Repository\WebspaceRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AgentApiController
{
    private const DEFAULT_JOB_LOCK_TTL = '+10 minutes';
    private const KVM_SETUP_JOB_LOCK_TTL = '+15 minutes';
    private const BACKUP_JOB_LOCK_TTL = '+12 hours';
    private const GAME_SWITCH_JOB_LOCK_TTL = '+30 minutes';
    private const INSTANCE_METRIC_SAMPLES_PER_DAY = 288;

    /**
     * Backup jobs create or apply external filesystem state and must not be
     * dispatched a second time just because archive creation stayed quiet
     * longer than the default lock window.
     *
     * @var array<int, string>
     */
    private const NON_RETRYABLE_AFTER_START_JOB_TYPES = [
        'instance.backup.create',
        'instance.backup.restore',
        'webspace.backup',
    ];

    /**
     * Jobs that are explicitly supported on Windows agents.
     *
     * @var array<int, string>
     */
    private const WINDOWS_ALLOWED_JOB_TYPES = [
        'agent.update',
        'agent.self_update',
        'agent.diagnostics',
        'instance.backup.create',
        'instance.backup.restore',
        'role.ensure_base',
        'security.ensure_base',
        'web.ensure_base',
        'instance.config.apply',
        'instance.sftp.credentials.reset',
        'windows.service.start',
        'windows.service.stop',
        'windows.service.restart',
    ];

    public function __construct(
        private readonly AgentRepositoryInterface $agentRepository,
        private readonly JobRepositoryInterface $jobRepository,
        private readonly DomainRepositoryInterface $domainRepository,
        private readonly DatabaseRepositoryInterface $databaseRepository,
        private readonly InstanceRepositoryInterface $instanceRepository,
        private readonly InstanceJobPayloadBuilder $instanceJobPayloadBuilder,
        private readonly InstanceScheduleRepository $instanceScheduleRepository,
        private readonly InstanceMetricSampleRepository $instanceMetricSampleRepository,
        private readonly InstanceSftpCredentialRepositoryInterface $instanceSftpCredentialRepository,
        private readonly PublicServerRepository $publicServerRepository,
        private readonly Ts3InstanceRepository $ts3InstanceRepository,
        private readonly Ts6InstanceRepository $ts6InstanceRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly VoiceInstanceRepository $voiceInstanceRepository,
        private readonly WebspaceRepository $webspaceRepository,
        private readonly GdprDeletionRequestRepository $gdprDeletionRequestRepository,
        private readonly BackupDefinitionRepository $backupDefinitionRepository,
        private readonly BackupRepository $backupRepository,
        private readonly BackupTargetRepository $backupTargetRepository,
        private readonly DdosPolicyRepository $ddosPolicyRepository,
        private readonly DdosStatusRepository $ddosStatusRepository,
        private readonly SecurityPolicyRevisionRepository $policyRevisionRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly AppSettingsServiceInterface $appSettingsService,
        private readonly EncryptionServiceInterface $encryptionService,
        private readonly AgentSignatureVerifier $signatureVerifier,
        private readonly AgentJwtVerifier $jwtVerifier,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly AgentMetricsIngestionService $metricsIngestionService,
        private readonly FirewallStateManager $firewallStateManager,
        private readonly GdprAnonymizer $gdprAnonymizer,
        private readonly NotificationService $notificationService,
        private readonly NodeDiskProtectionService $nodeDiskProtectionService,
        private readonly object $filesystemResolver,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly JobLogger $jobLogger,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%app.windows_nodes_enabled%')]
        private readonly bool $windowsNodesEnabled,
    ) {
    }

    #[Route(path: '/agent/heartbeat', name: 'agent_heartbeat', methods: ['POST'])]
    #[Route(path: '/api/v1/agent/heartbeat', name: 'agent_heartbeat_v1', methods: ['POST'])]
    public function heartbeat(Request $request): JsonResponse
    {
        $agent = $this->requireAgent($request);
        if ($agent instanceof JsonResponse) {
            return $agent;
        }

        if ($this->isDecommissionedAgent($agent)) {
            $this->auditLogger->log(null, 'agent.heartbeat_rejected', [
                'agent_id' => $agent->getId(),
                'reason' => 'agent_decommissioned',
            ]);

            return new JsonResponse([
                'error' => 'agent_decommissioned',
            ], JsonResponse::HTTP_FORBIDDEN);
        }

        try {
            $payload = $request->toArray();
        } catch (\JsonException $exception) {
            throw new BadRequestHttpException($this->translator->trans('error_invalid_json_payload'), $exception);
        }

        $version = (string) ($payload['version'] ?? '');
        $stats = JsonArray::orEmpty($payload['stats'] ?? null);
        $roles = array_filter(JsonArray::orEmpty($payload['roles'] ?? null), 'is_string');
        $metadata = JsonArray::fromValue($payload['metadata'] ?? null);
        $status = isset($payload['status']) ? (string) $payload['status'] : null;
        $ip = $this->resolveAgentIpFromRequest($request);

        if ($this->isWindowsStats($stats) && !$this->windowsNodesEnabled) {
            throw new ServiceUnavailableHttpException(null, 'Windows nodes are currently disabled.');
        }

        $agent->recordHeartbeat($stats, $version, $ip, $roles, $metadata, $status);
        $this->entityManager->persist($agent);
        $ingested = $this->metricsIngestionService->ingestBatch($agent, [JsonMap::fromValue($stats['metrics'] ?? null) ?? []]);
        if ($ingested > 0) {
            $this->auditLogger->log(null, 'agent.metrics.batch_recorded', [
                'agent_id' => $agent->getId(),
                'ingested' => $ingested,
            ]);
        }
        $this->ingestInstanceMetrics($stats['metrics']['instance_metrics'] ?? null);
        $agent->setStatus($this->metricsIngestionService->resolveStatus($agent, 120));
        $this->auditLogger->log(null, 'agent.heartbeat', [
            'agent_id' => $agent->getId(),
            'version' => $version,
            'ip' => $ip,
            'roles' => $agent->getRoles(),
            'status' => $agent->getStatus(),
        ]);
        $this->entityManager->flush();

        return new JsonResponse(['status' => 'ok']);
    }

    private function resolveAgentIpFromRequest(Request $request): ?string
    {
        $forwardedFor = trim((string) $request->headers->get('X-Forwarded-For'));
        if ($forwardedFor !== '') {
            foreach (explode(',', $forwardedFor) as $candidate) {
                $candidate = trim($candidate);
                if ($candidate !== '') {
                    return $candidate;
                }
            }
        }

        $realIp = trim((string) $request->headers->get('X-Real-IP'));
        if ($realIp !== '') {
            return $realIp;
        }

        $ip = trim((string) $request->getClientIp());
        return $ip !== '' ? $ip : null;
    }


    #[Route(path: '/agent/metrics-batch', name: 'agent_metrics_batch', methods: ['POST'])]
    #[Route(path: '/api/v1/agent/metrics-batch', name: 'agent_metrics_batch_v1', methods: ['POST'])]
    public function ingestMetricsBatch(Request $request): JsonResponse
    {
        $agent = $this->requireAgent($request);
        if ($agent instanceof JsonResponse) {
            return $agent;
        }

        if ($this->isDecommissionedAgent($agent)) {
            return new JsonResponse(['error' => 'agent_decommissioned'], JsonResponse::HTTP_FORBIDDEN);
        }

        $raw = $request->getContent();
        if (strtolower((string) $request->headers->get('Content-Encoding')) === 'gzip') {
            $decoded = @gzdecode($raw);
            if (!is_string($decoded)) {
                throw new BadRequestHttpException('Invalid gzip payload.');
            }
            $raw = $decoded;
        }

        try {
            $payload = JsonArray::fromValue(json_decode($raw, true, 512, JSON_THROW_ON_ERROR)) ?? [];
        } catch (\JsonException $exception) {
            throw new BadRequestHttpException($this->translator->trans('error_invalid_json_payload'), $exception);
        }

        $samples = JsonArray::orEmpty($payload['samples'] ?? null);
        if (count($samples) > 1000) {
            $samples = array_slice($samples, 0, 1000);
        }

        $ingested = $this->metricsIngestionService->ingestBatch($agent, array_values(array_filter(array_map(static fn (mixed $sample): ?array => JsonMap::fromValue($sample), $samples), static fn (?array $sample): bool => $sample !== null)));
        $this->auditLogger->log(null, 'agent.metrics.batch_recorded', ['agent_id' => $agent->getId(), 'ingested' => $ingested]);
        $this->entityManager->flush();

        return new JsonResponse(['status' => 'ok', 'ingested' => $ingested]);
    }


    #[Route(path: '/agent/mail/logs-batch', methods: ['POST'])]
    #[Route(path: '/api/v1/agent/mail/logs-batch', methods: ['POST'])]
    public function ingestMailLogsBatch(Request $request): JsonResponse
    {
        $agent = $this->requireAgent($request);
        if ($agent instanceof JsonResponse) {
            return $agent;
        }

        if ($this->isDecommissionedAgent($agent)) {
            return new JsonResponse(['error' => 'agent_decommissioned'], JsonResponse::HTTP_FORBIDDEN);
        }

        try {
            $payload = $request->toArray();
        } catch (\JsonException $exception) {
            throw new BadRequestHttpException($this->translator->trans('error_invalid_json_payload'), $exception);
        }

        $events = JsonArray::orEmpty($payload['events'] ?? null);
        $events = array_slice($events, 0, 1000);

        $persisted = 0;
        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }

            $domainName = strtolower(trim((string) ($event['domain'] ?? '')));
            if ($domainName === '') {
                continue;
            }

            $domain = $this->domainRepository->findOneBy(['name' => $domainName]);
            if ($domain === null) {
                continue;
            }

            $user = null;
            $userId = is_numeric($event['user_id'] ?? null) ? (int) $event['user_id'] : null;
            if ($userId !== null) {
                $foundUser = $this->userRepository->find($userId);
                if ($foundUser !== null) {
                    $user = $foundUser;
                }
            }

            $message = trim((string) ($event['message'] ?? 'mail event'));
            $mailLog = new MailLog(
                $domain,
                (string) ($event['level'] ?? 'info'),
                (string) ($event['source'] ?? 'agent'),
                (string) ($event['event_type'] ?? 'policy'),
                $message !== '' ? $message : 'mail event',
                JsonMap::fromValue($event['payload'] ?? null) ?? [],
                $user,
            );
            $this->entityManager->persist($mailLog);
            ++$persisted;
        }

        if ($persisted > 0) {
            $this->entityManager->flush();
        }

        return new JsonResponse(['status' => 'ok', 'persisted' => $persisted]);
    }


    #[Route(path: '/agent/jobs', name: 'agent_jobs', methods: ['GET'])]
    #[Route(path: '/api/v1/agent/jobs', name: 'agent_jobs_v1', methods: ['GET'])]
    public function jobs(Request $request): JsonResponse
    {
        $agent = $this->requireAgent($request);
        if ($agent instanceof JsonResponse) {
            return $agent;
        }

        if ($this->isDecommissionedAgent($agent)) {
            $cancelled = $this->cancelPendingJobsForDecommissionedAgent($agent, 'dispatch');

            return new JsonResponse([
                'error' => 'agent_decommissioned',
                'cancelled_jobs' => $cancelled,
            ], JsonResponse::HTTP_FORBIDDEN);
        }

        return $this->runJobDispatchWithDeadlockRetry($agent);
    }

    private function buildJobsResponse(Agent $agent): JsonResponse
    {
        $now = new DateTimeImmutable();
        $this->expireStaleJobs($now);

        $jobs = $this->jobRepository->findQueuedForDispatchForUpdate($agent->getId());
        $totalQueued = count($jobs);
        $jobPayloads = [];
        $updateJobTypes = ['sniper.update', 'agent.update', 'agent.self_update'];
        $nonBlockingJobTypes = ['instance.logs.tail', 'webspace.logs.tail'];
        $maxUpdateJobsPerAgent = 2;
        $runningUpdateJobs = $this->jobRepository->countRunningByAgentAndTypes($agent->getId(), $updateJobTypes);
        $maxConcurrency = $agent->getJobConcurrency();
        $runningJobs = $this->jobRepository->countRunningByAgentExcludingTypes($agent->getId(), $nonBlockingJobTypes);
        $availableSlots = max(0, $maxConcurrency - $runningJobs);
        $isWindowsAgent = $this->isWindowsAgent($agent);
        $backoffSeconds = 30;
        $rejections = [
            'not_queued' => 0,
            'agent_mismatch' => 0,
            'depot_capability_missing' => 0,
            'slots_full' => 0,
            'update_limit' => 0,
            'windows_unsupported' => 0,
            'backoff' => 0,
        ];

        if ($isWindowsAgent && !$this->windowsNodesEnabled) {
            throw new ServiceUnavailableHttpException(null, 'Windows nodes are currently disabled.');
        }

        if ($availableSlots === 0) {
            $this->logger->info('agent.jobs.poll', [
                'agent_id' => $agent->getId(),
                'queued_jobs' => $totalQueued,
                'available_slots' => 0,
                'rejections' => $rejections,
            ]);
            return new JsonResponse([
                'jobs' => [],
                'max_concurrency' => $maxConcurrency,
            ]);
        }

        $dispatched = 0;
        foreach ($jobs as $job) {
            if ($dispatched >= $availableSlots) {
                $rejections['slots_full'] += max(0, $totalQueued - $dispatched);
                break;
            }
            if ($job->getStatus() !== JobStatus::Queued) {
                $rejections['not_queued']++;
                continue;
            }

            $lastAttemptAt = $job->getLastAttemptAt();
            if ($job->getAttempts() > 0 && $lastAttemptAt !== null) {
                $retryAt = $lastAttemptAt->modify(sprintf('+%d seconds', $backoffSeconds));
                if ($retryAt > $now) {
                    $rejections['backoff']++;
                    continue;
                }
            }

            $payload = $this->resolveDispatchPayload($job);
            $payload = $this->resolveBackupTargetPayload($job->getType(), $payload);
            $fields = JsonMap::strings($payload);
            $targetAgentId = $fields['agent_id'] ?? '';
            if ($targetAgentId !== '' && $targetAgentId !== $agent->getId()) {
                $rejections['agent_mismatch']++;
                continue;
            }
            $depotRecipe = JsonArray::orEmpty($payload[GameserverDepotCache::PAYLOAD_KEY] ?? null);
            $depotAppId = GameserverDepotCache::recipeIdentity($depotRecipe);
            $depotIssue = ($depotRecipe['require_reflink'] ?? false) === true
                ? $this->mandatoryDepotDispatchIssue($agent, $depotAppId, $fields)
                : null;
            if ($depotIssue !== null) {
                $rejections['depot_capability_missing']++;
                if ($job->getLastErrorCode() !== 'gameserver_depot_capability_missing' || $job->getLastError() !== $depotIssue) {
                    $job->recordFailure('gameserver_depot_capability_missing', $depotIssue);
                    $this->jobLogger->log($job, 'Dispatch paused. '.$depotIssue, 0);
                }
                continue;
            }
            if ($job->getLastErrorCode() === 'gameserver_depot_capability_missing') {
                $job->recordFailure(null, null);
            }
            if (!$this->allowsKvmRoleSetup($job, $agent)) {
                $job->transitionTo(JobStatus::Cancelled);
                $this->jobLogger->log($job, 'KVM host setup requires the assigned KVM role.', 100);
                continue;
            }

            $runtimeInstance = $this->findRuntimeGameserverInstance($job, $payload);
            if ($runtimeInstance?->getStatus() === InstanceStatus::Suspended) {
                $job->transitionTo(JobStatus::Cancelled);
                $this->jobLogger->log($job, 'The gameserver is suspended.', 100);
                continue;
            }

            if (in_array($job->getType(), $updateJobTypes, true) && $runningUpdateJobs >= $maxUpdateJobsPerAgent) {
                $rejections['update_limit']++;
                continue;
            }

            if (!$this->canDispatchJobToAgent($job->getType(), $agent)) {
                $rejections['windows_unsupported']++;
                continue;
            }

            if ($job->getType() === 'instance.restart') {
                unset($payload[GameserverDepotCache::NATIVE_RESTART_KEY]);
                $currentDepotAppId = $this->currentNativeDepotAppForJob($agent, $runtimeInstance, $payload);
                if ($currentDepotAppId !== null) {
                    $payload[GameserverDepotCache::NATIVE_RESTART_KEY] = $currentDepotAppId;
                }
            }
            if ($job->getType() === 'sniper.update' && ($depotRecipe['require_reflink'] ?? false) === true
                && GameserverDepotCache::isNativeSharedIdentity($depotAppId)
                && $this->currentNativeDepotAppForJob($agent, $runtimeInstance, $payload) !== $depotAppId) {
                $job->transitionTo(JobStatus::Cancelled);
                $this->jobLogger->log($job, 'The shared gameserver update no longer matches the current native installation profile.', 100);
                continue;
            }

            $lockToken = bin2hex(random_bytes(16));
            $job->lock($agent->getId(), $lockToken, $this->resolveJobLockExpiresAt($job, $now));
            $job->claim($agent->getId(), $now);
            $job->transitionTo(JobStatus::Claimed);
            $this->jobLogger->log($job, 'Job claimed.', 5);

            $this->eventDispatcher->dispatch(
                new \App\Extension\Event\JobBeforeDispatchEvent($job, $agent),
                'extension.job.before_dispatch',
            );

            $jobPayloads[] = [
                'id' => $job->getId(),
                'type' => $job->getType(),
                'payload' => $payload,
                'created_at' => $job->getCreatedAt()->format(DATE_RFC3339),
            ];

            $this->auditLogger->log(null, 'agent.job_assigned', [
                'agent_id' => $agent->getId(),
                'job_id' => $job->getId(),
            ]);

            if (in_array($job->getType(), $updateJobTypes, true)) {
                $runningUpdateJobs++;
            }

            $dispatched++;
        }

        $this->entityManager->flush();

        $this->logger->info('agent.jobs.poll', [
            'agent_id' => $agent->getId(),
            'queued_jobs' => $totalQueued,
            'assigned_jobs' => $dispatched,
            'available_slots' => $availableSlots,
            'rejections' => $rejections,
        ]);

        return new JsonResponse([
            'jobs' => $jobPayloads,
            'max_concurrency' => $maxConcurrency,
        ]);
    }

    /** @param array<string, string> $fields */
    private function mandatoryDepotDispatchIssue(Agent $agent, string $appId, array $fields): ?string
    {
        $baseDirectory = $fields['base_dir'] ?? '';
        $installPath = $fields['install_path'] ?? '';
        if ($installPath === '') {
            $installPath = $fields['instance_dir'] ?? null;
        }

        return match (true) {
            !GameserverDepotCache::supportsSharedProfile($agent, $appId, $baseDirectory) => 'The assigned agent must support verified shared game storage. Update the agent before retrying.',
            !GameserverDepotCache::supportsInstallationDirectories($agent, $baseDirectory, $installPath) => 'The assigned agent has not verified Shared Storage for the installation directory. Check the configured storage paths on the node.',
            default => null,
        };
    }

    private function allowsKvmRoleSetup(Job $job, Agent $agent): bool
    {
        if (!$this->isKvmRoleSetup($job)) {
            return true;
        }

        return ($job->getPayload()['agent_id'] ?? '') === $agent->getId() && $agent->hasKvmRole();
    }

    private function isKvmRoleSetup(Job $job): bool
    {
        return 'role.ensure_base' === $job->getType() && 0 === strcasecmp(JsonMap::strings($job->getPayload())['role'] ?? '', 'KVM');
    }

    private function runJobDispatchWithDeadlockRetry(Agent $agent): JsonResponse
    {
        $agentId = $agent->getId();
        $attempts = 0;
        $maxAttempts = 3;

        do {
            ++$attempts;
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                $managedAgent = $this->agentRepository->find($agentId);
                if (!$managedAgent instanceof Agent) {
                    $connection->rollBack();

                    return new JsonResponse(['error' => 'agent_not_found'], JsonResponse::HTTP_UNAUTHORIZED);
                }

                $response = $this->buildJobsResponse($managedAgent);
                $connection->commit();

                return $response;
            } catch (RetryableException $exception) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }

                $this->entityManager->clear();

                if ($attempts >= $maxAttempts) {
                    $this->logger->warning('agent.jobs.deadlock_retry_exhausted', [
                        'agent_id' => $agentId,
                        'attempts' => $attempts,
                        'exception' => $exception::class,
                    ]);

                    throw $exception;
                }

                $this->logger->notice('agent.jobs.deadlock_retry', [
                    'agent_id' => $agentId,
                    'attempt' => $attempts,
                    'exception' => $exception::class,
                ]);
                usleep(50_000 * $attempts);
            } catch (\Throwable $exception) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }

                throw $exception;
            }
        } while (true);
    }

    #[Route(path: '/agent/jobs/{id}/start', name: 'agent_job_start', methods: ['POST'])]
    #[Route(path: '/api/v1/agent/jobs/{id}/start', name: 'agent_job_start_v1', methods: ['POST'])]
    public function jobStart(Request $request, string $id): JsonResponse
    {
        $agent = $this->requireAgent($request);
        if ($agent instanceof JsonResponse) {
            return $agent;
        }
        $job = $this->jobRepository->find($id);

        if ($job === null) {
            throw new NotFoundHttpException('Job not found.');
        }

        if ($this->isDecommissionedAgent($agent)) {
            $this->markJobFailedForDecommissionedAgent($job, $agent, 'start');

            return new JsonResponse(['error' => 'agent_decommissioned'], JsonResponse::HTTP_FORBIDDEN);
        }

        if (!$this->allowsKvmRoleSetup($job, $agent)) {
            if ($job->getLockedBy() === $agent->getId() && JobStatus::Claimed === $job->getStatus()) {
                $job->transitionTo(JobStatus::Cancelled);
                $job->clearLock();
                $this->jobLogger->log($job, 'KVM host setup requires the assigned KVM role.', 100);
                $this->entityManager->flush();
            }

            return new JsonResponse(['error' => 'kvm_role_required'], JsonResponse::HTTP_FORBIDDEN);
        }

        if ($job->getStatus()->isTerminal()) {
            if ($job->getClaimedBy() !== $agent->getId()) {
                throw new ConflictHttpException('Job is already completed by another agent.');
            }

            return new JsonResponse(['status' => 'ok']);
        }

        if (!in_array($job->getStatus(), [JobStatus::Claimed, JobStatus::Running], true)) {
            throw new ConflictHttpException('Job is not claimed.');
        }

        if ($job->getLockedBy() !== $agent->getId()) {
            throw new ConflictHttpException('Job is not locked by this agent.');
        }

        if ($job->getStatus() === JobStatus::Claimed) {
            if ($this->findRuntimeGameserverInstance($job, $job->getPayload())?->getStatus() === InstanceStatus::Suspended) {
                $job->transitionTo(JobStatus::Cancelled);
                $job->clearLock();
                $this->jobLogger->log($job, 'The gameserver is suspended.', 100);
                $this->entityManager->flush();

                return new JsonResponse(['error' => 'instance_suspended'], JsonResponse::HTTP_CONFLICT);
            }
            $job->transitionTo(JobStatus::Running);
            $this->jobLogger->log($job, 'Job started.', 10);
            $this->entityManager->flush();
        }

        return new JsonResponse(['status' => 'ok']);
    }

    #[Route(path: '/agent/jobs/{id}/result', name: 'agent_job_result', methods: ['POST'])]
    #[Route(path: '/api/v1/agent/jobs/{id}/result', name: 'agent_job_result_v1', methods: ['POST'])]
    public function jobResult(Request $request, string $id): JsonResponse
    {
        $agent = $this->requireAgent($request);
        if ($agent instanceof JsonResponse) {
            return $agent;
        }
        $job = $this->jobRepository->find($id);

        if ($job === null) {
            throw new NotFoundHttpException('Job not found.');
        }

        if ($this->isDecommissionedAgent($agent)) {
            $this->markJobFailedForDecommissionedAgent($job, $agent, 'result');

            return new JsonResponse(['error' => 'agent_decommissioned'], JsonResponse::HTTP_FORBIDDEN);
        }

        if (!in_array($job->getStatus(), [JobStatus::Claimed, JobStatus::Running], true)) {
            throw new ConflictHttpException('Job is not running.');
        }

        if ($job->getLockedBy() !== $agent->getId()) {
            throw new ConflictHttpException('Job is not locked by this agent.');
        }

        try {
            $payload = $request->toArray();
        } catch (\JsonException $exception) {
            throw new BadRequestHttpException($this->translator->trans('error_invalid_json_payload'), $exception);
        }

        $jobId = (string) ($payload['job_id'] ?? '');
        if ($jobId !== $job->getId()) {
            throw new BadRequestHttpException('Job id does not match.');
        }

        $status = (string) ($payload['status'] ?? '');
        $resultStatus = match ($status) {
            'success' => JobResultStatus::Succeeded,
            'succeeded' => JobResultStatus::Succeeded,
            'failed' => JobResultStatus::Failed,
            'cancelled' => JobResultStatus::Cancelled,
            default => throw new BadRequestHttpException('Invalid job status.'),
        };

        $completedAt = $this->parseCompletedAt($payload['completed_at'] ?? null);
        $output = JsonArray::orEmpty($payload['output'] ?? null);
        $databaseCredential = is_string($output['one_time_credential'] ?? null)
            ? trim((string) $output['one_time_credential'])
            : null;
        if ($databaseCredential === '') {
            $databaseCredential = null;
        }
        unset($output['one_time_credential']);

        if ($job->getType() === GameserverGameSwitcher::JOB_TYPE && $resultStatus === JobResultStatus::Succeeded) {
            if (!$this->activateSwitchedGame($job, $agent->getId(), $output, $completedAt)) {
                $resultStatus = JobResultStatus::Failed;
                $output['message'] = 'The completed game switch did not match the assigned server and target.';
            } elseif (($output['cleanup_state'] ?? null) !== 'complete') {
                $resultStatus = JobResultStatus::Failed;
                $output['error_code'] = 'GAME_SWITCH_CLEANUP_FAILED';
                $output['message'] = $this->translator->trans('customer_game_switch_cleanup_failed', domain: 'portal');
            }
        }

        $this->applyInstanceSftpCredentialUpdatesFromJob($job, $resultStatus, $agent->getId(), $output, $completedAt);
        $jobResult = new JobResult($job, $resultStatus, $output, $completedAt);
        $this->applyJobFailureContext($job, $resultStatus, $output);
        $job->transitionTo(match ($resultStatus) {
            JobResultStatus::Succeeded => JobStatus::Succeeded,
            JobResultStatus::Failed => JobStatus::Failed,
            JobResultStatus::Cancelled => JobStatus::Cancelled,
        });
        $this->appendJobLogsFromOutput($job, $output);
        $this->jobLogger->log($job, sprintf('Job %s.', $resultStatus->value), 100);

        $lockToken = $job->getLockToken();
        if ($lockToken !== null) {
            $job->unlock($lockToken);
        }
        $job->clearClaim();

        $this->entityManager->persist($jobResult);
        $this->applyDomainUpdatesFromJob($job, $resultStatus, $agent->getId(), $output);
        $this->applyDatabaseUpdatesFromJob($job, $resultStatus, $agent->getId(), $output, $databaseCredential);
        $firewallState = null;
        if ($resultStatus === JobResultStatus::Succeeded) {
            $firewallState = $this->firewallStateManager->applyFirewallJobResult($job, $agent, $output);
        }
        $this->applyDdosStatusFromJob($job, $resultStatus, $agent, $output, $completedAt);
        $this->applyDdosPolicyFromJob($job, $resultStatus, $agent, $output, $completedAt);
        $this->applyFail2banStatusFromJob($job, $resultStatus, $agent, $output, $completedAt);
        $this->applyFail2banPolicyFromJob($job, $resultStatus, $agent, $output, $completedAt);
        $this->applySecurityEventsFromJob($job, $resultStatus, $agent, $output, $completedAt);
        $this->applyPolicyRevisionStatusFromJob($job, $resultStatus, $completedAt);
        $this->applyTs3UpdatesFromJob($job, $resultStatus, $agent->getId(), $output);
        $this->applyTs6UpdatesFromJob($job, $resultStatus, $agent->getId(), $output);
        $this->applyInstanceUpdatesFromJob($job, $resultStatus, $agent->getId(), $output, $completedAt);
        $this->applyInstanceConfigApplyResult($job, $resultStatus, $agent->getId(), $output, $completedAt);
        $this->applyScheduledRestartScheduleResult($job, $resultStatus, $completedAt);
        $this->applyDiskUpdatesFromJob($job, $resultStatus, $agent->getId(), $output, $completedAt);
        $this->applyPublicServerUpdatesFromJob($job, $resultStatus, $agent->getId(), $output, $completedAt);
        $this->applyInstanceQueryUpdatesFromJob($job, $resultStatus, $agent->getId(), $output, $completedAt);
        $this->applyVoiceUpdatesFromJob($job, $resultStatus, $agent->getId(), $output, $completedAt);
        $this->applyWebspaceUpdatesFromJob($job, $resultStatus, $agent->getId(), $output, $completedAt);
        $this->applyGdprAnonymizationFromJob($job, $resultStatus, $agent->getId());
        $this->applyBackupUpdatesFromJob($job, $resultStatus, $agent->getId(), $output, $completedAt);
        $this->eventDispatcher->dispatch(
            new \App\Extension\Event\JobAfterResultEvent($job, $jobResult, $agent),
            'extension.job.after_result',
        );
        if ($resultStatus !== JobResultStatus::Succeeded || !in_array($job->getType(), ['instance.disk.scan', 'node.disk.stat'], true)) {
            $this->auditLogger->log(null, 'agent.job.completed', [
                'agent_id' => $agent->getId(),
                'job_id' => $job->getId(),
                'status' => $resultStatus->value,
            ]);
            $this->notificationService->notifyAdmins(
                sprintf('job.completed.%s', $job->getId()),
                sprintf('Job %s completed', $job->getId()),
                sprintf('%s · %s', $job->getType(), $resultStatus->value),
                'jobs',
                '/admin/jobs',
            );
        }
        $this->entityManager->flush();

        $response = new JsonResponse(['status' => 'ok']);
        if ($firewallState !== null) {
            $response->headers->set('X-Firewall-State-Id', (string) $firewallState->getId());
        }
        return $response;
    }

    #[Route(path: '/agent/jobs/{id}/logs', name: 'agent_job_logs', methods: ['POST'])]
    #[Route(path: '/api/v1/agent/jobs/{id}/logs', name: 'agent_job_logs_v1', methods: ['POST'])]
    public function jobLogs(Request $request, string $id): JsonResponse
    {
        $agent = $this->requireAgent($request);
        if ($agent instanceof JsonResponse) {
            return $agent;
        }
        $job = $this->jobRepository->find($id);

        if ($job === null) {
            throw new NotFoundHttpException('Job not found.');
        }

        if ($this->isDecommissionedAgent($agent)) {
            $this->markJobFailedForDecommissionedAgent($job, $agent, 'logs');

            return new JsonResponse(['error' => 'agent_decommissioned'], JsonResponse::HTTP_FORBIDDEN);
        }

        if (!in_array($job->getStatus(), [JobStatus::Claimed, JobStatus::Running], true)) {
            throw new ConflictHttpException('Job is not running.');
        }

        if ($job->getLockedBy() !== $agent->getId()) {
            throw new ConflictHttpException('Job is not locked by this agent.');
        }

        try {
            $payload = $request->toArray();
        } catch (\JsonException $exception) {
            throw new BadRequestHttpException($this->translator->trans('error_invalid_json_payload'), $exception);
        }

        $jobId = (string) ($payload['job_id'] ?? '');
        if ($jobId !== $job->getId()) {
            throw new BadRequestHttpException('Job id does not match.');
        }

        if ($job->getLockExpiresAt() === null || $job->getLockExpiresAt() <= new DateTimeImmutable()) {
            throw new ConflictHttpException('Job lock expired.');
        }

        if ($job->getStatus() === JobStatus::Claimed) {
            $job->transitionTo(JobStatus::Running);
            $this->jobLogger->log($job, 'Job started.', 10);
        }

        $job->extendLock($this->resolveJobLockExpiresAt($job, new DateTimeImmutable()));

        $progress = $this->normalizeProgress($payload['progress'] ?? null);
        $lines = $this->normalizeLogLines($payload);

        if ($lines === []) {
            $this->entityManager->flush();

            return new JsonResponse(['status' => 'ok']);
        }

        foreach ($lines as $line) {
            $this->jobLogger->log($job, $line, $progress);
        }

        $this->entityManager->flush();

        return new JsonResponse(['status' => 'ok']);
    }

    private function appendJobLogsFromOutput(\App\Module\Core\Domain\Entity\Job $job, array $output): void
    {
        $candidates = [];
        $keys = ['logs_tail', 'install_log', 'log_text', 'output', 'message', 'error'];
        foreach ($keys as $key) {
            if (isset($output[$key]) && is_string($output[$key]) && trim($output[$key]) !== '') {
                $candidates[] = $output[$key];
            }
        }
        foreach (['stdout' => 'STDOUT', 'stderr' => 'STDERR'] as $key => $label) {
            if (isset($output[$key]) && is_string($output[$key]) && trim($output[$key]) !== '') {
                $candidates[] = sprintf('--- %s ---%s%s', $label, PHP_EOL, $output[$key]);
            }
        }
        if (isset($output['logs']) && is_array($output['logs'])) {
            foreach (array_filter($output['logs'], 'is_string') as $entry) {
                if (trim($entry) !== '') {
                    $candidates[] = $entry;
                }
            }
        }

        if ($candidates === []) {
            return;
        }

        $lines = [];
        foreach ($candidates as $text) {
            $split = preg_split('/\r\n|\r|\n/', trim($text)) ?: [];
            foreach ($split as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $lines[] = $line;
            }
        }

        $lines = array_slice($lines, -200);
        foreach ($lines as $line) {
            $this->jobLogger->log($job, $line, null);
        }
    }

    /**
     * @return list<string>
     */
    private function normalizeLogLines(array $payload): array
    {
        $candidates = [];
        $message = JsonMap::strings($payload)['message'] ?? null;
        if (is_string($message) && trim($message) !== '') {
            $candidates[] = $message;
        }

        foreach (['stdout' => 'STDOUT', 'stderr' => 'STDERR'] as $key => $label) {
            if (isset($payload[$key]) && is_string($payload[$key]) && trim($payload[$key]) !== '') {
                $candidates[] = sprintf('--- %s ---%s%s', $label, PHP_EOL, $payload[$key]);
            }
        }

        if (isset($payload['logs']) && is_array($payload['logs'])) {
            foreach (array_filter($payload['logs'], 'is_string') as $entry) {
                if (trim($entry) !== '') {
                    $candidates[] = $entry;
                }
            }
        }

        if ($candidates === []) {
            return [];
        }

        $lines = [];
        foreach ($candidates as $text) {
            $split = preg_split('/\r\n|\r|\n/', trim($text)) ?: [];
            foreach ($split as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $lines[] = $line;
            }
        }

        return array_slice($lines, 0, 200);
    }

    private function normalizeProgress(mixed $progress): ?int
    {
        if (!is_numeric($progress)) {
            return null;
        }

        $value = (int) $progress;

        return max(0, min(100, $value));
    }

    private function requireAgent(Request $request): \App\Module\Core\Domain\Entity\Agent|JsonResponse
    {
        $rawAgentHeader = $request->headers->get('X-Agent-ID');
        $agentId = AgentSignatureVerifier::normalizeAgentIdHeaderValue($rawAgentHeader);
        if ($agentId === '') {
            return $this->unauthorizedAgentResponse('missing_agent_id');
        }

        $agent = $this->agentRepository->find($agentId);
        if ($agent === null) {
            $this->logger->warning('Agent not found for request.', [
                'agent_id' => $agentId,
                'agent_id_header' => $rawAgentHeader,
                'method' => $request->getMethod(),
                'path' => $request->getPathInfo(),
                'client_ip' => $request->getClientIp(),
            ]);

            return $this->unauthorizedAgentResponse('unknown_agent');
        }

        try {
            $secret = $this->encryptionService->decrypt($agent->getSecretPayload());
        } catch (\RuntimeException $exception) {
            $this->logger->error('Failed to decrypt agent secret for authenticated request.', [
                'agent_id' => $agentId,
                'method' => $request->getMethod(),
                'path' => $request->getPathInfo(),
                'client_ip' => $request->getClientIp(),
                'error' => $exception->getMessage(),
            ]);

            return $this->unauthorizedAgentResponse('invalid_agent_credentials');
        }

        try {
            $this->jwtVerifier->verify($request, $agentId, $secret);
            $this->signatureVerifier->verify($request, $agentId, $secret);
        } catch (UnauthorizedHttpException $exception) {
            $this->auditLogger->log(null, 'agent.auth_failed', [
                'agent_id' => $agentId,
                'reason' => $exception->getMessage(),
                'path' => $request->getPathInfo(),
                'method' => $request->getMethod(),
            ]);
            return $this->unauthorizedAgentResponse($exception->getMessage());
        }


        return $agent;
    }

    private function unauthorizedAgentResponse(string $reason): JsonResponse
    {
        return new JsonResponse([
            'error' => $reason,
        ], JsonResponse::HTTP_UNAUTHORIZED);
    }

    private function expireStaleJobs(DateTimeImmutable $now): void
    {
        $staleJobs = $this->jobRepository->findRunningWithExpiredLock($now);
        if ($staleJobs === []) {
            return;
        }

        foreach ($staleJobs as $job) {
            if (!in_array($job->getStatus(), [JobStatus::Running, JobStatus::Claimed], true)) {
                continue;
            }
            $job->clearLock();
            $job->clearClaim();
            if ($this->shouldRequeueExpiredJob($job)) {
                $job->transitionTo(JobStatus::Queued);
                $this->jobLogger->log($job, 'Job lock expired; re-queued for retry.', 0);
                continue;
            }
            $job->transitionTo(JobStatus::Failed);
            $job->recordFailure('job_timeout', 'Job lock expired.');
            $message = $this->isNonRetryableAfterStartJobType($job->getType())
                ? 'Job lock expired; marked failed without retry.'
                : 'Job lock expired; retries exhausted.';
            $this->jobLogger->log($job, $message, 100);
        }

        $this->entityManager->flush();
    }

    private function resolveJobLockExpiresAt(Job $job, DateTimeImmutable $now): DateTimeImmutable
    {
        if ($this->isKvmRoleSetup($job)) {
            return $now->modify(self::KVM_SETUP_JOB_LOCK_TTL);
        }
        if ($job->getType() === GameserverGameSwitcher::JOB_TYPE) {
            // The agent can replay a completed switch from its durable receipt.
            return $now->modify(self::GAME_SWITCH_JOB_LOCK_TTL);
        }

        return $now->modify($this->isNonRetryableAfterStartJobType($job->getType())
            ? self::BACKUP_JOB_LOCK_TTL
            : self::DEFAULT_JOB_LOCK_TTL);
    }

    private function shouldRequeueExpiredJob(Job $job): bool
    {
        if ($job->getStatus() === JobStatus::Running && $this->isNonRetryableAfterStartJobType($job->getType())) {
            return false;
        }

        return $job->getAttempts() < $job->getMaxAttempts();
    }

    private function isNonRetryableAfterStartJobType(string $jobType): bool
    {
        return in_array($jobType, self::NON_RETRYABLE_AFTER_START_JOB_TYPES, true);
    }

    private function applyJobFailureContext(\App\Module\Core\Domain\Entity\Job $job, JobResultStatus $status, array $output): void
    {
        if ($status !== JobResultStatus::Failed) {
            return;
        }

        $errorCode = is_string($output['error_code'] ?? null) ? (string) $output['error_code'] : null;
        $message = null;
        foreach (['message', 'stderr', 'error'] as $key) {
            $value = JsonMap::strings($output)[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $message = trim($value);
                break;
            }
        }

        if ($message !== null) {
            $message = $this->truncateError($message);
        }

        $job->recordFailure($errorCode, $message);
    }

    private function truncateError(string $message): string
    {
        $message = trim($message);
        if (strlen($message) <= 8192) {
            return $message;
        }

        return substr($message, 0, 8192);
    }

    private function isWindowsStats(array $stats): bool
    {
        $os = $stats['os'] ?? null;
        if (!is_string($os)) {
            return false;
        }
        return strtolower($os) === 'windows';
    }

    private function isWindowsAgent(\App\Module\Core\Domain\Entity\Agent $agent): bool
    {
        $stats = $agent->getLastHeartbeatStats();
        if (!is_array($stats)) {
            return false;
        }
        return $this->isWindowsStats($stats);
    }

    /** @param array<array-key, mixed> $payload */
    private function findRuntimeGameserverInstance(Job $job, array $payload): ?Instance
    {
        if (!in_array($job->getType(), GameserverRuntimeJobs::REQUIRING_ACTIVE_SERVICE, true)) {
            return null;
        }

        $instanceId = (int) ScalarValue::text($payload['instance_id'] ?? null);

        return $instanceId > 0 ? $this->instanceRepository->find($instanceId) : null;
    }

    /** @param array<array-key, mixed> $payload */
    private function currentNativeDepotAppForJob(Agent $agent, ?Instance $instance, array $payload): ?string
    {
        if ($instance === null || !GameserverDepotCache::usesNativeSharedProfile($instance)) {
            return null;
        }

        $profile = $this->instanceJobPayloadBuilder->buildDepotRefreshPayload($instance);
        if ($profile !== null && $profile['agent_id'] === $agent->getId()
            && $profile['customer_id'] === ScalarValue::text($payload['customer_id'] ?? null)
            && $profile['install_path'] === ($payload['install_path'] ?? null)
            && $profile['base_dir'] === ($payload['base_dir'] ?? null)) {
            return GameserverDepotCache::recipeIdentity($profile['game_depot_cache']);
        }

        return null;
    }

    private function canDispatchJobToAgent(string $jobType, \App\Module\Core\Domain\Entity\Agent $agent): bool
    {
        $jobType = trim($jobType);
        if ($jobType === '') {
            return true;
        }

        if ($this->isWindowsAgent($agent)) {
            return in_array($jobType, self::WINDOWS_ALLOWED_JOB_TYPES, true);
        }

        if (str_starts_with($jobType, "windows.service.")) {
            return false;
        }

        $metadata = $agent->getMetadata();
        if (!is_array($metadata)) {
            return true;
        }

        $capabilities = $metadata['capabilities'] ?? null;
        if (!is_array($capabilities) || $capabilities === []) {
            return true;
        }

        $normalizedCapabilities = array_values(array_filter(array_map(static fn (mixed $value): string => trim((string) $value), $capabilities)));

        if ($normalizedCapabilities === []) {
            return true;
        }

        return in_array($jobType, $normalizedCapabilities, true);
    }


    /**
     * @return array<array-key, mixed>
     */
    private function resolveDispatchPayload(Job $job): array
    {
        $payload = $job->getPayload();
        if (array_key_exists(GameserverDepotCache::PAYLOAD_KEY, $payload)) {
            $mode = strtolower(trim(ScalarValue::text($payload['gameserver_storage_mode'] ?? null)));
            $recipe = JsonArray::orEmpty($payload[GameserverDepotCache::PAYLOAD_KEY]);
            if ($mode !== 'shared' && ($mode !== '' || ($recipe['require_reflink'] ?? false) !== true)) {
                // Older queued Auto jobs must also use the standalone installer on older agents.
                unset($payload[GameserverDepotCache::PAYLOAD_KEY]);
                if ($mode === 'dedicated' || !filter_var($payload['shared_enabled'] ?? $payload['use_shared_storage'] ?? false, FILTER_VALIDATE_BOOL)) {
                    $payload['shared_runtime_mode'] = 'none';
                }
            }
        }
        if ($job->getType() !== 'instance.sftp.credentials.reset') {
            return $payload;
        }

        $secret = $this->decryptJobSecret($payload['one_time_password_secret'] ?? null);
        if ($secret !== null && $secret !== '') {
            $payload['one_time_password'] = $secret;
        }
        unset($payload['one_time_password_secret'], $payload['password'], $payload['sftp_password']);

        return $payload;
    }

    private function decryptJobSecret(mixed $secretPayload): ?string
    {
        if (!is_array($secretPayload)) {
            return null;
        }

        $fields = JsonMap::strings($secretPayload);
        if (!isset($fields['key_id'], $fields['nonce'], $fields['ciphertext'])) {
            return null;
        }
        try {
            $secret = $this->encryptionService->decrypt([
                'key_id' => $fields['key_id'],
                'nonce' => $fields['nonce'],
                'ciphertext' => $fields['ciphertext'],
            ]);
        } catch (\Throwable) {
            return null;
        }

        $secret = trim($secret);

        return $secret !== '' ? $secret : null;
    }

    private function isDecommissionedAgent(Agent $agent): bool
    {
        return $agent->getStatus() === Agent::STATUS_DECOMMISSIONED;
    }

    private function cancelPendingJobsForDecommissionedAgent(Agent $agent, string $context): int
    {
        $jobs = EntityQueryResult::all($this->jobRepository->createQueryBuilder('job')
            ->where('job.payload LIKE :agentPayload')
            ->andWhere('job.status IN (:statuses)')
            ->setParameter('agentPayload', '%"agent_id":"' . $agent->getId() . '"%')
            ->setParameter('statuses', [JobStatus::Queued, JobStatus::Claimed, JobStatus::Running])
            ->getQuery(), Job::class);

        $cancelled = 0;
        foreach ($jobs as $job) {

            if (!in_array($job->getStatus(), [JobStatus::Queued, JobStatus::Claimed, JobStatus::Running], true)) {
                continue;
            }

            $job->clearLock();
            $job->clearClaim();
            $job->transitionTo(JobStatus::Cancelled);
            $job->recordFailure('agent_decommissioned', sprintf('Agent decommissioned; dispatch blocked during %s.', $context));
            $this->jobLogger->log($job, 'Cancelled because node is decommissioned.', 100);
            $cancelled++;

            $this->auditLogger->log(null, 'agent.job_cancelled_decommissioned', [
                'agent_id' => $agent->getId(),
                'job_id' => $job->getId(),
                'context' => $context,
            ]);
        }

        if ($cancelled > 0) {
            $this->entityManager->flush();
        }

        return $cancelled;
    }

    private function markJobFailedForDecommissionedAgent(Job $job, Agent $agent, string $context): void
    {
        if (!in_array($job->getStatus(), [JobStatus::Claimed, JobStatus::Running], true)) {
            return;
        }

        $job->clearLock();
        $job->clearClaim();
        $job->transitionTo(JobStatus::Failed);
        $job->recordFailure('agent_decommissioned', sprintf('Agent decommissioned; execution blocked during %s.', $context));
        $this->jobLogger->log($job, 'Failed because node is decommissioned.', 100);
        $this->auditLogger->log(null, 'agent.job_failed_decommissioned', [
            'agent_id' => $agent->getId(),
            'job_id' => $job->getId(),
            'context' => $context,
        ]);
        $this->entityManager->flush();
    }

    private function parseCompletedAt(mixed $value): DateTimeImmutable
    {
        if (is_string($value) && $value !== '') {
            try {
                return new DateTimeImmutable($value);
            } catch (\Exception) {
                throw new BadRequestHttpException('Invalid completed_at timestamp.');
            }
        }

        return new DateTimeImmutable();
    }



    private function parseMetricTimestamp(mixed $value): \DateTimeImmutable
    {
        if (is_string($value) && $value !== '') {
            try {
                return new \DateTimeImmutable($value);
            } catch (\Exception) {
            }
        }

        return new \DateTimeImmutable();
    }





    private function ingestInstanceMetrics(mixed $payload): void
    {
        if (!is_array($payload)) {
            return;
        }

        $samples = JsonArray::orEmpty($payload['samples'] ?? null);
        $settings = $this->appSettingsService->getSettings();
        $retentionSetting = $settings[AppSettingsService::KEY_METRICS_INSTANCE_RETENTION_DAYS] ?? null;
        $retentionDays = is_numeric($retentionSetting)
            ? max(1, min(intdiv(PHP_INT_MAX, self::INSTANCE_METRIC_SAMPLES_PER_DAY), (int) $retentionSetting))
            : 1;
        $resolvedInstances = [];
        $instanceIds = [];

        foreach (array_keys($samples) as $sampleKey) {
            $sample = JsonArray::fromValue($samples[$sampleKey]);
            if (!is_array($sample) || !is_numeric($sample['instance_id'] ?? null)) {
                continue;
            }

            $instanceId = (int) $sample['instance_id'];
            if ($instanceId <= 0 || isset($resolvedInstances[$instanceId])) {
                continue;
            }

            $instance = $this->instanceRepository->find($instanceId);
            if ($instance === null) {
                continue;
            }

            $resolvedInstances[$instanceId] = $instance;
            $instanceIds[] = $instanceId;
        }

        $latestCollectedMap = $this->instanceMetricSampleRepository->findLatestCollectedAtByInstanceIds($instanceIds);

        foreach (array_keys($samples) as $sampleKey) {
            $sample = JsonArray::fromValue($samples[$sampleKey]);
            if (!is_array($sample)) {
                continue;
            }

            $instanceId = self::numericValue($sample['instance_id'] ?? null);
            if (!is_numeric($instanceId)) {
                continue;
            }
            $instanceId = (int) $instanceId;
            $instance = $resolvedInstances[$instanceId] ?? null;
            if ($instance === null) {
                continue;
            }

            $collectedAt = $this->parseMetricTimestamp($sample['collected_at'] ?? null);

            $lastCollectedAt = $latestCollectedMap[$instanceId] ?? null;
            if ($lastCollectedAt instanceof \DateTimeImmutable && $collectedAt < $lastCollectedAt->modify('+5 minutes')) {
                continue;
            }

            $metricSample = new InstanceMetricSample(
                $instance,
                is_numeric($sample['cpu_percent'] ?? null) ? (float) $sample['cpu_percent'] : null,
                is_numeric($sample['mem_current_bytes'] ?? null) ? (int) $sample['mem_current_bytes'] : null,
                is_numeric($sample['tasks_current'] ?? null) ? (int) $sample['tasks_current'] : null,
                $collectedAt,
                is_string($sample['error_code'] ?? null) ? (string) $sample['error_code'] : null,
            );
            $this->entityManager->persist($metricSample);
            $latestCollectedMap[$instanceId] = $collectedAt;
        }

        foreach ($resolvedInstances as $instance) {
            $this->instanceMetricSampleRepository->deleteExcessForInstance($instance, self::INSTANCE_METRIC_SAMPLES_PER_DAY * $retentionDays);
        }
    }



    private function applyWebspaceUpdatesFromJob(\App\Module\Core\Domain\Entity\Job $job, JobResultStatus $resultStatus, string $agentId, array $output, DateTimeImmutable $completedAt): void
    {
        if (!in_array($job->getType(), ['webspace.create', 'webspace.provision', 'webspace.apply', 'webspace.domain.apply'], true)) {
            return;
        }

        $payload = $job->getPayload();
        $webspaceId = (int) ($payload['webspace_id'] ?? 0);
        if ($webspaceId <= 0) {
            return;
        }

        $webspace = $this->webspaceRepository->find($webspaceId);
        if ($webspace === null || $webspace->getNode()->getId() !== $agentId) {
            return;
        }

        if ($resultStatus === JobResultStatus::Succeeded) {
            $agentApplyStatus = is_string($output['apply_status'] ?? null) ? trim((string) $output['apply_status']) : 'succeeded';
            $normalizedApplyStatus = in_array($agentApplyStatus, ['succeeded', 'success'], true) ? 'succeeded' : $agentApplyStatus;

            if (in_array($job->getType(), ['webspace.create', 'webspace.provision'], true)) {
                $webspace->setApplyStatus($normalizedApplyStatus);
                $webspace->setApplyRequired(true);
                $webspace->setApplyError(null, null);
            } else {
                $webspace->markApplied(hash('sha256', implode('|', [
                    $webspace->getRuntime(),
                    $webspace->getPath(),
                    $webspace->getDocroot(),
                    $webspace->getDomain(),
                    $completedAt->format(DATE_RFC3339),
                ])));
                $webspace->setApplyStatus($normalizedApplyStatus);
            }

            if ($job->getType() === 'webspace.domain.apply') {
                $domainId = (int) ($payload['domain_id'] ?? 0);
                if ($domainId > 0) {
                    $domain = $this->domainRepository->find($domainId);
                    if ($domain !== null) {
                        $domain->markApplied();
                    }
                }
            }

            return;
        }

        $errorCode = is_string($output['error_code'] ?? null) ? (string) $output['error_code'] : 'webspace_apply_failed';
        $errorMessage = is_string($output['error_message'] ?? ($output['message'] ?? null)) ? trim((string) ($output['error_message'] ?? $output['message'])) : 'Apply failed.';
        $webspace->setApplyStatus('failed');
        $webspace->setApplyRequired(true);
        $webspace->setApplyError(substr($errorCode, 0, 64), substr($errorMessage, 0, 500));

        if ($job->getType() === 'webspace.domain.apply') {
            $domainId = (int) ($payload['domain_id'] ?? 0);
            if ($domainId > 0) {
                $domain = $this->domainRepository->find($domainId);
                if ($domain !== null) {
                    $domain->setApplyStatus('failed');
                    $domain->setApplyError(substr($errorCode, 0, 64), substr($errorMessage, 0, 500));
                }
            }
        }
    }
    private function applyDatabaseUpdatesFromJob(\App\Module\Core\Domain\Entity\Job $job, JobResultStatus $resultStatus, string $agentId, array $output, ?string $databaseCredential): void
    {
        if (!in_array($job->getType(), ['database.create', 'database.rotate_password', 'database.delete'], true)) {
            return;
        }

        $payload = $job->getPayload();
        $databaseId = (int) ($payload['database_id'] ?? 0);
        if ($databaseId <= 0) {
            return;
        }

        $database = $this->databaseRepository->find($databaseId);
        if ($database === null) {
            return;
        }

        if ($database->getNode()?->getAgent()->getId() !== $agentId) {
            return;
        }

        if ($resultStatus === JobResultStatus::Succeeded) {
            if ($job->getType() === 'database.delete') {
                $this->entityManager->remove($database);
                return;
            }

            $database->setStatus($job->getType() === 'database.rotate_password' ? 'rotation_succeeded' : 'provisioned');
            $database->setLastError(null, null);
            if (is_string($databaseCredential) && $databaseCredential !== '') {
                $encrypted = $this->encryptionService->encrypt($databaseCredential);
                $database->setEncryptedPassword($encrypted);
                $database->setEncryptedOneTimeCredential($encrypted);
            }
            if ($job->getType() === 'database.rotate_password') {
                $database->markRotated();
            }

            return;
        }

        if ($job->getType() === 'database.delete') {
            $database->setStatus('delete_failed');
        } elseif ($job->getType() === 'database.rotate_password') {
            $database->setStatus('rotation_failed');
        } else {
            $database->setStatus('failed');
        }

        $errorCode = is_string($output['error_code'] ?? null) ? (string) $output['error_code'] : 'db_action_failed';
        $message = is_string($output['error_message'] ?? null) ? trim((string) $output['error_message']) : 'Database operation failed.';
        $database->setLastError(substr($errorCode, 0, 120), substr($message, 0, 500));
    }
    private function applyDdosStatusFromJob(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        \App\Module\Core\Domain\Entity\Agent $agent,
        array $output,
        DateTimeImmutable $completedAt,
    ): void {
        if ($job->getType() !== 'ddos.status.check') {
            return;
        }

        if ($resultStatus !== JobResultStatus::Succeeded) {
            return;
        }

        $attackActive = $this->parseDdosBool($output['attack_active'] ?? null) ?? false;
        $packetsPerSecond = $this->parseDdosInt($output['pps'] ?? null);
        $connectionCount = $this->parseDdosInt($output['conn_count'] ?? null);
        $ports = $this->parseDdosPorts($output['ports'] ?? null);
        $protocols = $this->parseDdosProtocols($output['protocols'] ?? null);
        $portStats = $this->parseDdosPortStats($output['port_stats'] ?? null);

        $mode = is_string($output['mode'] ?? null) ? trim((string) $output['mode']) : null;
        if ($mode === '') {
            $mode = null;
        }

        $reportedAt = $this->parseDdosTimestamp($output['reported_at'] ?? $output['checked_at'] ?? null, $completedAt);

        $status = $this->ddosStatusRepository->findOneBy(['node' => $agent]);
        if ($status === null) {
            $status = new DdosStatus(
                $agent,
                $attackActive,
                $packetsPerSecond,
                $connectionCount,
                $ports,
                $protocols,
                $mode,
                $reportedAt,
                $portStats,
            );
        } else {
            $status->updateStatus(
                $attackActive,
                $packetsPerSecond,
                $connectionCount,
                $ports,
                $protocols,
                $mode,
                $reportedAt,
                $portStats,
            );
        }

        $this->entityManager->persist($status);
        $this->auditLogger->log(null, 'ddos.status.reported', [
            'agent_id' => $agent->getId(),
            'attack_active' => $attackActive,
            'pps' => $packetsPerSecond,
            'conn_count' => $connectionCount,
            'ports' => $ports,
            'protocols' => $protocols,
            'mode' => $mode,
            'port_stats' => $portStats,
            'reported_at' => $reportedAt->format(DATE_RFC3339),
        ]);

        foreach ($portStats as $portStat) {
            if (($portStat['attack_active'] ?? false) !== true) {
                continue;
            }

            $this->entityManager->persist(new SecurityEvent(
                $agent,
                'blocked',
                'ddos',
                'port_attack_active',
                null,
                'port:' . (string) $portStat['port'],
                ($portStat['syn_recv'] ?? 0),
                $reportedAt,
            ));
        }

        if ($attackActive) {
            $event = new SecurityEvent(
                $agent,
                'blocked',
                'ddos',
                'attack_active',
                null,
                null,
                $connectionCount,
                $reportedAt,
            );
            $this->entityManager->persist($event);
        }
    }

    private function applyDdosPolicyFromJob(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        \App\Module\Core\Domain\Entity\Agent $agent,
        array $output,
        DateTimeImmutable $completedAt,
    ): void {
        if ($job->getType() !== 'ddos.policy.apply') {
            return;
        }

        if ($resultStatus !== JobResultStatus::Succeeded) {
            return;
        }

        $payload = $job->getPayload();
        $ports = $this->parseDdosPorts($output['ports'] ?? $payload['ports'] ?? null);
        $protocols = $this->parseDdosProtocols($output['protocols'] ?? $payload['protocols'] ?? null);

        $mode = is_string($output['mode'] ?? null) ? trim((string) $output['mode']) : null;
        if ($mode === null || $mode === '') {
            $mode = is_string($payload['mode'] ?? null) ? trim((string) $payload['mode']) : null;
        }
        if ($mode === '') {
            $mode = null;
        }

        $enabled = $this->parseDdosBool($output['enabled'] ?? $output['active'] ?? null);
        if ($enabled === null) {
            $enabled = $mode !== 'off';
        }

        $appliedAt = $this->parseDdosTimestamp($output['applied_at'] ?? null, $completedAt);

        $policy = $this->ddosPolicyRepository->findOneBy(['node' => $agent]);
        if ($policy === null) {
            $policy = new DdosPolicy($agent, $ports, $protocols, $mode, $enabled, $appliedAt);
        } else {
            $policy->updatePolicy($ports, $protocols, $mode, $enabled, $appliedAt);
        }

        $this->entityManager->persist($policy);
        $this->auditLogger->log(null, 'ddos.policy.applied', [
            'agent_id' => $agent->getId(),
            'mode' => $mode,
            'enabled' => $enabled,
            'ports' => $ports,
            'protocols' => $protocols,
            'applied_at' => $appliedAt->format(DATE_RFC3339),
        ]);
    }

    private function applyFail2banStatusFromJob(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        \App\Module\Core\Domain\Entity\Agent $agent,
        array $output,
        DateTimeImmutable $completedAt,
    ): void {
        if ($job->getType() !== 'fail2ban.status.check') {
            return;
        }

        if ($resultStatus !== JobResultStatus::Succeeded) {
            return;
        }

        $jails = $output['jails'] ?? null;
        if (is_string($jails) && $jails !== '') {
            $decoded = JsonArray::decode($jails);
            $jails = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($jails)) {
            return;
        }

        foreach ($jails as $jail) {
            if (!is_array($jail)) {
                continue;
            }

            $name = is_string($jail['name'] ?? null) ? (string) $jail['name'] : null;
            $banned = self::numericValue($jail['banned'] ?? null);
            $banned = is_numeric($banned) ? (int) $banned : null;
            $bannedIps = array_filter(JsonArray::orEmpty($jail['banned_ips'] ?? null), 'is_string');

            foreach ($bannedIps as $ip) {
                if (trim($ip) === '') {
                    continue;
                }

                $event = new SecurityEvent(
                    $agent,
                    'blocked',
                    'fail2ban',
                    $name === null ? null : sprintf('jail:%s', $name),
                    $ip,
                    $name,
                    1,
                    $completedAt,
                );
                $this->entityManager->persist($event);
            }

            if ($banned !== null) {
                $event = new SecurityEvent(
                    $agent,
                    'blocked',
                    'fail2ban',
                    $name === null ? null : sprintf('jail:%s', $name),
                    null,
                    $name,
                    $banned,
                    $completedAt,
                );
                $this->entityManager->persist($event);
            }
        }

        $this->auditLogger->log(null, 'fail2ban.status.reported', [
            'agent_id' => $agent->getId(),
            'reported_at' => $completedAt->format(DATE_RFC3339),
        ]);
    }

    private function applyFail2banPolicyFromJob(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        \App\Module\Core\Domain\Entity\Agent $agent,
        array $output,
        DateTimeImmutable $completedAt,
    ): void {
        if ($job->getType() !== 'fail2ban.policy.apply') {
            return;
        }

        if ($resultStatus !== JobResultStatus::Succeeded) {
            return;
        }

        $payload = $job->getPayload();
        $policy = JsonArray::orEmpty($payload['policy'] ?? null);
        $this->auditLogger->log(null, 'fail2ban.policy.applied', [
            'agent_id' => $agent->getId(),
            'policy' => $policy,
            'applied_at' => $completedAt->format(DATE_RFC3339),
        ]);
    }

    private function applySecurityEventsFromJob(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        \App\Module\Core\Domain\Entity\Agent $agent,
        array $output,
        DateTimeImmutable $completedAt,
    ): void {
        if ($job->getType() !== 'security.events.collect' || $resultStatus !== JobResultStatus::Succeeded) {
            return;
        }

        $schema = is_string($output['schema'] ?? null) ? trim((string) $output['schema']) : 'security.events.v1';
        if ($schema !== 'security.events.v1') {
            return;
        }

        $rawEvents = $output['events'] ?? null;
        if (!is_string($rawEvents) || $rawEvents === '') {
            return;
        }
        if (strlen($rawEvents) > 262144) {
            return;
        }

        $events = JsonArray::decode($rawEvents);
        if (!is_array($events)) {
            return;
        }

        $ttlRaw = trim(JsonMap::strings($output)['retention_ttl'] ?? '24h');
        $expiresAt = $this->resolveSecurityEventExpiry($completedAt, $ttlRaw);
        $this->cleanupExpiredSecurityEvents();

        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }
            $direction = JsonMap::strings($event)['direction'] ?? 'blocked';
            $direction = in_array($direction, ['blocked', 'allowed'], true) ? $direction : 'blocked';
            $source = is_string($event['source'] ?? null) ? mb_substr(trim((string) $event['source']), 0, 32) : 'firewall';
            $reason = is_string($event['reason'] ?? null) ? mb_substr(trim((string) $event['reason']), 0, 120) : null;
            $ip = is_string($event['ip'] ?? null) ? mb_substr(trim((string) $event['ip']), 0, 64) : null;
            $rule = is_string($event['rule'] ?? null) ? mb_substr(trim((string) $event['rule']), 0, 120) : null;
            $count = self::positiveCount($event['count'] ?? null);
            $dedupKey = hash('sha256', implode('|', [$agent->getId(), $direction, $source, $ip ?? '', $rule ?? '', $completedAt->format(DATE_RFC3339)]));
            if ($this->entityManager->getRepository(SecurityEvent::class)->findOneBy(['dedupKey' => $dedupKey]) !== null) {
                continue;
            }

            $this->entityManager->persist(new SecurityEvent(
                $agent,
                $direction,
                $source,
                $reason,
                $ip,
                $rule,
                $count,
                $completedAt,
                $dedupKey,
                $expiresAt,
            ));
        }
    }

    private function resolveSecurityEventExpiry(DateTimeImmutable $base, string $ttlRaw): DateTimeImmutable
    {
        $ttlRaw = strtolower($ttlRaw);
        if (!preg_match('/^(\d+)([smhd])$/', $ttlRaw, $match)) {
            return $base->modify('+24 hours');
        }

        $value = max(1, (int) $match[1]);
        $unit = $match[2];
        $maxSeconds = 30 * 24 * 60 * 60;
        $seconds = match ($unit) {
            's' => $value,
            'm' => $value * 60,
            'h' => $value * 3600,
            default => $value * 86400,
        };

        return $base->modify(sprintf('+%d seconds', min($seconds, $maxSeconds)));
    }

    private function cleanupExpiredSecurityEvents(): void
    {
        $this->entityManager->createQuery('DELETE FROM App\Module\Core\Domain\Entity\SecurityEvent e WHERE e.expiresAt < :now')
            ->setParameter('now', new DateTimeImmutable())
            ->execute();
    }

    private const POLICY_REVISION_JOB_TYPES = [
        'ddos.policy.apply',
        'firewall.open_ports',
        'firewall.close_ports',
        'fail2ban.policy.apply',
        'core.ssh.policy.apply',
    ];

    private function applyPolicyRevisionStatusFromJob(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        DateTimeImmutable $completedAt,
    ): void {
        if (!in_array($job->getType(), self::POLICY_REVISION_JOB_TYPES, true)) {
            return;
        }

        $payload = $job->getPayload();
        $revisionId = $payload['policy_revision_id'] ?? null;
        if (!is_int($revisionId) && !is_string($revisionId)) {
            return;
        }

        $revision = $this->policyRevisionRepository->find((int) $revisionId);
        if ($revision === null) {
            return;
        }

        if ($resultStatus === JobResultStatus::Succeeded) {
            $revision->markApplied($completedAt);
        } elseif ($resultStatus === JobResultStatus::Failed) {
            $revision->markFailed();
        }
    }

    private function parseDdosTimestamp(mixed $value, DateTimeImmutable $fallback): DateTimeImmutable
    {
        if (is_string($value) && $value !== '') {
            try {
                return new DateTimeImmutable($value);
            } catch (\Exception) {
            }
        }

        return $fallback;
    }

    private function parseDdosBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1;
        }

        if (is_string($value) || is_numeric($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }

        return null;
    }

    private function parseDdosInt(mixed $value): ?int
    {
        if (!is_numeric($value)) {
            return null;
        }

        return (int) $value;
    }

    /**
     * @return int[]
     */
    private function parseDdosPorts(mixed $value): array
    {
        if (is_string($value) && $value !== '') {
            $decoded = JsonArray::decode($value);
            if (is_array($decoded)) {
                $value = $decoded;
            } else {
                $entries = array_map('trim', explode(',', $value));
                $parsed = [];
                foreach ($entries as $entry) {
                    if ($entry === '' || !ctype_digit($entry)) {
                        continue;
                    }
                    $parsed[] = (int) $entry;
                }
                $value = $parsed;
            }
        }

        if (!is_array($value)) {
            return [];
        }

        $ports = [];
        foreach ($value as $port) {
            if (!is_numeric($port)) {
                continue;
            }

            $portValue = (int) $port;
            if ($portValue <= 0 || $portValue > 65535) {
                continue;
            }

            $ports[] = $portValue;
        }

        $ports = array_values(array_unique($ports));
        sort($ports);
        return $ports;
    }

    /**
     * @return array<int, array{port: int, syn_recv: int, attack_active: bool}>
     */
    private function parseDdosPortStats(mixed $value): array
    {
        if (is_string($value) && $value !== '') {
            $decoded = JsonArray::decode($value);
            if (is_array($decoded)) {
                $value = $decoded;
            }
        }

        if (!is_array($value)) {
            return [];
        }

        $stats = [];
        foreach ($value as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $port = $entry['port'] ?? null;
            if (!is_numeric($port)) {
                continue;
            }

            $port = (int) $port;
            if ($port <= 0 || $port > 65535) {
                continue;
            }

            $stats[] = [
                'port' => $port,
                'syn_recv' => is_numeric($entry['syn_recv'] ?? null) ? max(0, (int) $entry['syn_recv']) : 0,
                'attack_active' => $this->parseDdosBool($entry['attack_active'] ?? null) ?? false,
            ];
        }

        usort($stats, static fn (array $left, array $right): int => $left['port'] <=> $right['port']);

        return $stats;
    }

    /** @param array<array-key, mixed> $output */
    private function activateSwitchedGame(Job $job, string $agentId, array $output, DateTimeImmutable $completedAt): bool
    {
        $payload = JsonMap::strings($job->getPayload());
        $result = JsonMap::strings($output);
        $instance = $this->instanceRepository->find((int) ($payload['instance_id'] ?? 0));
        $targetId = (int) ($payload['template_id'] ?? 0);
        if ($instance === null || $targetId < 1 || $instance->getNode()->getId() !== $agentId
            || $instance->getTemplate()->getId() !== (int) ($payload['source_template_id'] ?? 0)
            || $instance->getGameSwitchRoot() !== ($payload['game_switch_root'] ?? null)
            || $instance->getInstallPath() !== ($payload['source_install_path'] ?? null)
            || (int) ($result['template_id'] ?? 0) !== $targetId
            || !isset($result['install_path']) || $result['install_path'] !== ($payload['install_path'] ?? null)) {
            return false;
        }

        $template = $this->entityManager->find(Template::class, $targetId);
        if ($template === null) {
            return false;
        }

        $instance->activateGame($template, $result['install_path']);
        $instance->setStartScriptPath($result['start_script_path'] ?? null);
        $instance->setCurrentBuildId($result['build_id'] ?? null);
        $instance->setCurrentVersion($result['version'] ?? null);
        $instance->setInstalledBuildId($result['build_id'] ?? null);
        $instance->setInstalledVersion($result['version'] ?? null);
        $instance->setInstalledChannel($this->resolveMinecraftInstalledChannel($instance));
        $instance->setInstalledJavaVersion($result['java_version'] ?? null);
        $instance->setInstalledAt($completedAt);
        if ($instance->getStatus() !== InstanceStatus::Suspended) {
            $instance->setStatus(InstanceStatus::Stopped);
        }
        $instance->setQueryStatusCache([
            'status' => 'offline',
            'runtime_status' => 'offline',
            'invalidated_at' => (new DateTimeImmutable())->format(DATE_RFC3339_EXTENDED),
        ]);
        $instance->setQueryCheckedAt($completedAt);
        $instance->setDiskLastScannedAt(null);
        $instance->setDiskExclusiveBytes(null);
        $instance->setDiskMeasuredWithReflink(false);
        if ($instance->getStatus() !== InstanceStatus::Suspended) {
            $this->queueSwitchedGameSftpRebind($instance, $result['install_path']);
        }

        return true;
    }

    /**
     * @return string[]
     */
    private function parseDdosProtocols(mixed $value): array
    {
        if (is_string($value) && $value !== '') {
            $decoded = JsonArray::decode($value);
            if (is_array($decoded)) {
                $value = $decoded;
            } else {
                $value = array_map('trim', explode(',', $value));
            }
        }

        if (!is_array($value)) {
            return [];
        }

        $protocols = [];
        foreach ($value as $protocol) {
            if (!is_string($protocol)) {
                continue;
            }

            $normalized = strtolower(trim($protocol));
            if (!in_array($normalized, ['tcp', 'udp'], true)) {
                continue;
            }

            $protocols[] = $normalized;
        }

        $protocols = array_values(array_unique($protocols));
        sort($protocols);
        return $protocols;
    }

    private function applyDomainUpdatesFromJob(\App\Module\Core\Domain\Entity\Job $job, JobResultStatus $resultStatus, string $agentId, array $output): void
    {
        $payload = $job->getPayload();
        $domain = null;
        $domainId = self::identifier($payload['domain_id'] ?? null);
        if (is_int($domainId) || is_string($domainId)) {
            $domain = $this->domainRepository->find((int) $domainId);
        }
        if ($domain === null && $job->getType() === 'domain.ssl.issue') {
            $domainName = is_string($payload['domain'] ?? null) ? trim((string) $payload['domain']) : '';
            if ($domainName !== '') {
                $domain = $this->domainRepository->findOneBy(['name' => $domainName]);
            }
        }
        if ($domain === null) {
            return;
        }

        if (!in_array($job->getType(), ['domain.ssl.issue', 'domain.ssl.renew'], true)) {
            return;
        }

        if ($resultStatus === JobResultStatus::Failed || $resultStatus === JobResultStatus::Cancelled) {
            $certificate = $this->entityManager->getRepository(Certificate::class)->findOneBy(['domain' => $domain], ['id' => 'DESC']);
            if (!$certificate instanceof Certificate) {
                $certificate = new Certificate($domain);
            }
            $certificate->setStatus('failed');
            $errorMessage = is_string($output['error_message'] ?? ($output['message'] ?? null)) ? trim((string) ($output['error_message'] ?? $output['message'])) : 'TLS issuance failed.';
            $certificate->setLastError(substr($errorMessage, 0, 1000));
            $this->entityManager->persist($certificate);
            return;
        }

        $expiresAt = $this->parseSslExpiry($output['expires_at'] ?? null);
        if ($expiresAt === null) {
            return;
        }

        $certificate = $this->entityManager->getRepository(Certificate::class)->findOneBy(['domain' => $domain], ['id' => 'DESC']);
        if (!$certificate instanceof Certificate) {
            $certificate = new Certificate($domain);
        }
        $certificate->setStatus('active');
        $certificate->setExpiresAt($expiresAt);
        $certificate->setLastError(null);
        $this->entityManager->persist($certificate);

        $previousExpiry = $domain->getSslExpiresAt();
        $domain->setSslExpiresAt($expiresAt);
        $this->entityManager->persist($domain);

        $webspace = $domain->getWebspace();
        if ($webspace !== null) {
            $applyJob = new Job('webspace.domain.apply', [
                'agent_id' => $webspace->getNode()->getId(),
                'webspace_id' => (string) $webspace->getId(),
                'domain_id' => (string) $domain->getId(),
                'domain' => $domain->getName(),
                'action' => 'add',
                'runtime' => $webspace->getRuntime(),
                'web_root' => $webspace->getPath(),
                'docroot' => $webspace->getDocroot(),
                'target_path' => ($domain->getTargetPath() ?? ''),
                'php_fpm_listen' => sprintf('/run/easywi/php-fpm/%s.sock', $webspace->getSystemUsername()),
                'nginx_vhost_path' => sprintf('/etc/easywi/web/nginx/vhosts/%s.conf', $domain->getName()),
                'nginx_include_path' => sprintf('/etc/easywi/web/nginx/includes/%s.conf', $webspace->getSystemUsername()),
                'ssl_enabled' => '1',
                'redirect_https' => $domain->isRedirectHttps() ? '1' : '0',
                'redirect_www' => $domain->isRedirectWww() ? '1' : '0',
                'ssl_certificate' => is_string($output['fullchain_path'] ?? null) ? (string) $output['fullchain_path'] : '',
                'ssl_certificate_key' => is_string($output['privkey_path'] ?? null) ? (string) $output['privkey_path'] : '',
            ]);
            $this->entityManager->persist($applyJob);
        }
        $this->auditLogger->log(null, 'domain.ssl_issued', [
            'domain_id' => $domain->getId(),
            'job_id' => $job->getId(),
            'agent_id' => $agentId,
            'ssl_expires_at' => $expiresAt->format(DATE_RFC3339),
            'previous_ssl_expires_at' => $previousExpiry?->format(DATE_RFC3339),
            'cert_path' => is_string($output['cert_path'] ?? null) ? $output['cert_path'] : null,
            'fullchain_path' => is_string($output['fullchain_path'] ?? null) ? $output['fullchain_path'] : null,
        ]);
    }

    private function applyTs3UpdatesFromJob(\App\Module\Core\Domain\Entity\Job $job, JobResultStatus $resultStatus, string $agentId, array $output): void
    {
        $payload = $job->getPayload();
        $instanceId = $payload['ts3_instance_id'] ?? $payload['instance_id'] ?? null;
        if (!is_int($instanceId) && !is_string($instanceId)) {
            return;
        }

        $instance = $this->ts3InstanceRepository->find((int) $instanceId);
        if ($instance === null) {
            return;
        }

        // Jobs are queued as 'ts3.instance.create' or 'ts3.instance.action' (with action in payload).
        $jobType = $job->getType();
        $action = is_string($payload['action'] ?? null) ? strtolower(trim((string) $payload['action'])) : '';
        $effectiveAction = match ($jobType) {
            'ts3.instance.create' => 'create',
            'ts3.instance.action' => $action,
            default => '',
        };

        if ($effectiveAction === '') {
            return;
        }

        $lifecycleActions = ['create', 'start', 'restart', 'update', 'restore', 'stop'];

        $newStatus = null;
        if ($resultStatus === JobResultStatus::Failed) {
            if (in_array($effectiveAction, $lifecycleActions, true)) {
                $newStatus = \App\Module\Core\Domain\Enum\Ts3InstanceStatus::Error;
            }
        } elseif ($resultStatus === JobResultStatus::Succeeded) {
            $newStatus = match ($effectiveAction) {
                'create', 'start', 'restart', 'update', 'restore' => \App\Module\Core\Domain\Enum\Ts3InstanceStatus::Running,
                'stop' => \App\Module\Core\Domain\Enum\Ts3InstanceStatus::Stopped,
                default => null,
            };
        }

        if ($newStatus === null || $instance->getStatus() === $newStatus) {
            return;
        }

        $previousStatus = $instance->getStatus()->value;
        $instance->setStatus($newStatus);
        $this->entityManager->persist($instance);
        $this->auditLogger->log(null, 'ts3.instance_status_updated', [
            'instance_id' => $instance->getId(),
            'job_id' => $job->getId(),
            'agent_id' => $agentId,
            'previous_status' => $previousStatus,
            'status' => $newStatus->value,
            'output' => $output,
        ]);
    }

    private function applyTs6UpdatesFromJob(\App\Module\Core\Domain\Entity\Job $job, JobResultStatus $resultStatus, string $agentId, array $output): void
    {
        $payload = $job->getPayload();
        $instanceId = $payload['ts6_instance_id'] ?? $payload['instance_id'] ?? null;
        if (!is_int($instanceId) && !is_string($instanceId)) {
            return;
        }

        $instance = $this->ts6InstanceRepository->find((int) $instanceId);
        if ($instance === null) {
            return;
        }

        // Jobs are queued as 'ts6.instance.create' or 'ts6.instance.action' (with action in payload).
        $jobType = $job->getType();
        $action = is_string($payload['action'] ?? null) ? strtolower(trim((string) $payload['action'])) : '';
        $effectiveAction = match ($jobType) {
            'ts6.instance.create' => 'create',
            'ts6.instance.action' => $action,
            default => '',
        };

        if ($effectiveAction === '') {
            return;
        }

        $lifecycleActions = ['create', 'start', 'restart', 'update', 'restore', 'stop'];

        $newStatus = null;
        if ($resultStatus === JobResultStatus::Failed) {
            if (in_array($effectiveAction, $lifecycleActions, true)) {
                $newStatus = \App\Module\Core\Domain\Enum\Ts6InstanceStatus::Error;
            }
        } elseif ($resultStatus === JobResultStatus::Succeeded) {
            $newStatus = match ($effectiveAction) {
                'create', 'start', 'restart', 'update', 'restore' => \App\Module\Core\Domain\Enum\Ts6InstanceStatus::Running,
                'stop' => \App\Module\Core\Domain\Enum\Ts6InstanceStatus::Stopped,
                default => null,
            };
        }

        if ($newStatus === null || $instance->getStatus() === $newStatus) {
            return;
        }

        $previousStatus = $instance->getStatus()->value;
        $instance->setStatus($newStatus);
        $this->entityManager->persist($instance);
        $this->auditLogger->log(null, 'ts6.instance_status_updated', [
            'instance_id' => $instance->getId(),
            'job_id' => $job->getId(),
            'agent_id' => $agentId,
            'previous_status' => $previousStatus,
            'status' => $newStatus->value,
            'output' => $output,
        ]);
    }


    private function applyScheduledRestartScheduleResult(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        DateTimeImmutable $completedAt,
    ): void {
        if ($job->getType() !== 'instance.restart') {
            return;
        }

        $payload = $job->getPayload();
        if ((string) ($payload['reason'] ?? '') !== 'scheduled_restart') {
            return;
        }

        $scheduleId = $payload['schedule_id'] ?? null;
        if (!is_int($scheduleId) && !is_string($scheduleId)) {
            return;
        }

        $schedule = $this->instanceScheduleRepository->find((int) $scheduleId);
        if (!$schedule instanceof \App\Module\Core\Domain\Entity\InstanceSchedule) {
            return;
        }

        if ($resultStatus === JobResultStatus::Succeeded) {
            $schedule->markRun($completedAt, 'succeeded');
        } else {
            $schedule->markScheduleResult($resultStatus->value, $job->getLastErrorCode());
        }

        $this->entityManager->persist($schedule);
        $this->logger->info($resultStatus === JobResultStatus::Succeeded ? 'gameserver.restart_job_completed' : 'gameserver.restart_job_failed', [
            'schedule_id' => $schedule->getId(),
            'instance_id' => $schedule->getInstance()->getId(),
            'job_id' => $job->getId(),
            'status' => $resultStatus->value,
        ]);

        $this->auditLogger->log(null, 'instance.restart.schedule_completed', [
            'schedule_id' => $schedule->getId(),
            'instance_id' => $schedule->getInstance()->getId(),
            'customer_id' => $schedule->getCustomer()->getId(),
            'job_id' => $job->getId(),
            'status' => $resultStatus->value,
        ]);
    }

    private function applyInstanceUpdatesFromJob(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        string $agentId,
        array $output,
        DateTimeImmutable $completedAt,
    ): void {
        if ($job->getType() === 'sniper.depot.refresh') {
            return; // A cache-only refresh cannot change the active instance.
        }
        $payload = $job->getPayload();
        $instanceId = $payload['instance_id'] ?? null;
        if (!is_int($instanceId) && !is_string($instanceId)) {
            return;
        }

        $instance = $this->instanceRepository->find((int) $instanceId);
        if ($instance === null) {
            return;
        }

        if ($instance->getNode()->getId() !== $agentId) {
            return;
        }

        if ($resultStatus === JobResultStatus::Succeeded && in_array($job->getType(), ['instance.addon.install', 'instance.addon.update', 'instance.addon.remove'], true)) {
            $fields = JsonMap::strings($payload);
            $addonId = (int) ScalarValue::text($payload['plugin_id'] ?? null);
            $version = $fields['plugin_version'] ?? '';
            if ($addonId > 0 && ($job->getType() === 'instance.addon.remove' || $version !== '')) {
                $instance->recordAddonInstallation($addonId, $job->getType() === 'instance.addon.remove' ? null : $version);
            }
        }

        if ($instance->getStatus() === InstanceStatus::Suspended) {
            return;
        }

        $newStatus = null;
        if ($resultStatus === JobResultStatus::Failed) {
            if ($instance->getStorageMode() === \App\Module\Gameserver\Domain\Enum\GameserverStorageMode::Shared
                && in_array($job->getType(), ['instance.restart', 'sniper.update'], true)) {
                $newStatus = match ($output['game_depot_runtime_status'] ?? null) {
                    'running' => InstanceStatus::Running,
                    'stopped' => InstanceStatus::Stopped,
                    default => InstanceStatus::Error,
                };
            } elseif (in_array($job->getType(), ['instance.create', 'instance.start', 'instance.restart', 'instance.stop', 'instance.reinstall', 'sniper.install'], true)) {
                $newStatus = \App\Module\Core\Domain\Enum\InstanceStatus::Error;
            }
        } elseif ($resultStatus === JobResultStatus::Succeeded) {
            $newStatus = match ($job->getType()) {
                'instance.create', 'instance.start', 'instance.restart' => \App\Module\Core\Domain\Enum\InstanceStatus::Running,
                'instance.stop', 'instance.reinstall', 'sniper.install' => \App\Module\Core\Domain\Enum\InstanceStatus::Stopped,
                'sniper.update' => $this->resolvePostUpdateInstanceStatus($job, $output),
                default => null,
            };
        }

        if ($newStatus !== null && $instance->getStatus() !== $newStatus) {
            $previousStatus = $instance->getStatus()->value;
            $instance->setStatus($newStatus);
            $this->entityManager->persist($instance);
            $this->auditLogger->log(null, 'instance.status_updated', [
                'instance_id' => $instance->getId(),
                'job_id' => $job->getId(),
                'agent_id' => $agentId,
                'previous_status' => $previousStatus,
                'status' => $newStatus->value,
                'output' => $output,
            ]);
        }

        if ($resultStatus === JobResultStatus::Succeeded && in_array($job->getType(), ['instance.create', 'instance.start', 'instance.restart', 'instance.stop', 'instance.reinstall', 'sniper.install', 'sniper.update'], true)) {
            $invalidatedAt = (new DateTimeImmutable())->format(DATE_RFC3339_EXTENDED);
            if ($newStatus === \App\Module\Core\Domain\Enum\InstanceStatus::Running) {
                $instance->setQueryStatusCache(['status' => 'running', 'invalidated_at' => $invalidatedAt]);
                $instance->setQueryCheckedAt(null);
            } elseif ($newStatus === \App\Module\Core\Domain\Enum\InstanceStatus::Stopped) {
                $instance->setQueryStatusCache([
                    'status' => 'offline',
                    'runtime_status' => 'offline',
                    'invalidated_at' => $invalidatedAt,
                ]);
                $instance->setQueryCheckedAt($completedAt);
            }
            $this->entityManager->persist($instance);
        }

        if ($resultStatus !== JobResultStatus::Succeeded) {
            return;
        }

        if ($job->getType() === 'instance.reinstall') {
            $instance->resetAddonInstallations();
        }

        if (in_array($job->getType(), ['instance.create', 'instance.start', 'instance.restart', 'instance.reinstall'], true)) {
            $this->queueAutoAccessProvisionIfNeeded($instance, $job);
        }

        if (is_string($output['start_script_path'] ?? null)) {
            $instance->setStartScriptPath(JsonMap::strings($output)['start_script_path'] ?? null);
            $this->entityManager->persist($instance);
        }

        $depotRestart = $job->getType() === 'instance.restart'
            && $instance->getStorageMode() === \App\Module\Gameserver\Domain\Enum\GameserverStorageMode::Shared
            && ($output['game_depot_mode'] ?? null) === 'reflink'
            && preg_match('/^[0-9]{1,32}$/D', JsonMap::strings($output)['build_id'] ?? '') === 1;
        if (!$depotRestart && !in_array($job->getType(), ['sniper.install', 'sniper.update', 'instance.create', 'instance.reinstall'], true)) {
            return;
        }

        $buildId = is_string($output['build_id'] ?? null) ? (string) $output['build_id'] : null;
        $version = is_string($output['version'] ?? null) ? (string) $output['version'] : ($depotRestart ? $instance->getCurrentVersion() : null);

        if ($buildId === null && $version === null) {
            return;
        }

        $instance->setPreviousBuildId($instance->getCurrentBuildId());
        $instance->setPreviousVersion($instance->getCurrentVersion());
        $instance->setCurrentBuildId($buildId);
        $instance->setCurrentVersion($version);
        $instance->setInstalledBuildId($buildId);
        $instance->setInstalledVersion($version);
        $instance->setInstalledChannel($this->resolveMinecraftInstalledChannel($instance));
        $javaVersion = is_string($output['java_version'] ?? null) ? (string) $output['java_version'] : null;
        if ($javaVersion === null) {
            $javaBin = (string) (($job->getPayload()['JAVA_BIN'] ?? $job->getPayload()['java_bin'] ?? ''));
            $javaVersion = preg_match('/(8|16|17|21|25)$/', $javaBin, $matches) ? $matches[1] : null;
        }
        $instance->setInstalledJavaVersion($javaVersion);
        $instance->setInstalledAt($completedAt);
        $this->entityManager->persist($instance);

        $this->auditLogger->log(null, 'instance.build.updated', [
            'instance_id' => $instance->getId(),
            'job_id' => $job->getId(),
            'build_id' => $buildId,
            'version' => $version,
            'completed_at' => $completedAt->format(DATE_RFC3339),
        ]);
    }


    private function resolveMinecraftInstalledChannel(\App\Module\Core\Domain\Entity\Instance $instance): ?string
    {
        $resolver = $instance->getTemplate()->getInstallResolver();
        $type = ScalarValue::text($resolver['type'] ?? '');
        return match ($type) {
            'minecraft_vanilla' => 'vanilla',
            'papermc_paper' => 'paper',
            'minecraft_spigot' => 'spigot',
            'minecraft_bungeecord' => 'bungeecord',
            'minecraft_bedrock' => 'bedrock',
            default => null,
        };
    }

    private function resolvePostUpdateInstanceStatus(\App\Module\Core\Domain\Entity\Job $job, array $output): \App\Module\Core\Domain\Enum\InstanceStatus
    {
        $runtimeStatus = strtolower(trim((string) ($output['status'] ?? '')));
        if (in_array($runtimeStatus, ['online', 'running', 'up', 'started', 'success'], true)) {
            return \App\Module\Core\Domain\Enum\InstanceStatus::Running;
        }
        if (in_array($runtimeStatus, ['offline', 'stopped', 'down'], true)) {
            return \App\Module\Core\Domain\Enum\InstanceStatus::Stopped;
        }

        foreach (['running', 'online', 'started'] as $flag) {
            $parsed = filter_var($output[$flag] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed === true) {
                return \App\Module\Core\Domain\Enum\InstanceStatus::Running;
            }
            if ($parsed === false) {
                return \App\Module\Core\Domain\Enum\InstanceStatus::Stopped;
            }
        }

        $payloadAutostart = filter_var($job->getPayload()['autostart'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $payloadAutostart === true
            ? \App\Module\Core\Domain\Enum\InstanceStatus::Running
            : \App\Module\Core\Domain\Enum\InstanceStatus::Stopped;
    }


    private function applyInstanceConfigApplyResult(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        string $agentId,
        array $output,
        DateTimeImmutable $completedAt,
    ): void {
        if ($job->getType() !== 'instance.config.apply') {
            return;
        }

        $payload = $job->getPayload();
        $instanceId = $payload['instance_id'] ?? null;
        if (!is_int($instanceId) && !is_string($instanceId)) {
            return;
        }

        $instance = $this->instanceRepository->find((int) $instanceId);
        if (!$instance instanceof Instance || $instance->getNode()->getId() !== $agentId) {
            return;
        }

        $paths = [];
        $files = JsonArray::orEmpty($payload['files'] ?? null);
        foreach (array_keys($files) as $fileKey) {
            $file = JsonArray::fromValue($files[$fileKey]);
            if (is_array($file) && is_string($file['path'] ?? null) && trim((string) $file['path']) !== '') {
                $paths[] = trim((string) $file['path']);
            }
        }
        if ($paths === [] && is_string($payload['file_path'] ?? null)) {
            $paths[] = trim((string) $payload['file_path']);
        }

        $overrides = $instance->getConfigOverrides();
        $errorCode = is_string($output['error_code'] ?? null) ? (string) $output['error_code'] : $job->getLastErrorCode();
        $errorMessage = is_string($output['message'] ?? null) ? (string) $output['message'] : ($job->getLastError() ?? null);
        foreach ($paths as $path) {
            if ($path === '') {
                continue;
            }
            $entry = $overrides[$path] ?? null;
            if ($entry === null) {
                continue;
            }
            $entry['last_apply_status'] = $resultStatus === JobResultStatus::Succeeded ? 'succeeded' : 'failed';
            $entry['last_applied_at'] = $completedAt->format(DATE_RFC3339);
            if ($resultStatus === JobResultStatus::Succeeded) {
                $entry['last_apply_error_code'] = null;
                $entry['last_apply_error_message'] = null;
            } else {
                $entry['last_apply_error_code'] = $errorCode;
                $entry['last_apply_error_message'] = $errorMessage;
            }
            $overrides[$path] = $entry;
        }

        $instance->setConfigOverrides($overrides);
        $this->entityManager->persist($instance);
    }

    private function applyInstanceSftpCredentialUpdatesFromJob(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        string $agentId,
        array &$output,
        DateTimeImmutable $completedAt,
    ): void {
        if ($job->getType() !== 'instance.sftp.credentials.reset') {
            return;
        }

        $payload = $job->getPayload();
        $instanceId = $payload['instance_id'] ?? null;
        if (!is_int($instanceId) && !is_string($instanceId)) {
            return;
        }

        $instance = $this->instanceRepository->find((int) $instanceId);
        if ($instance === null || $instance->getNode()->getId() !== $agentId) {
            return;
        }

        $password = $this->decryptJobSecret($payload['one_time_password_secret'] ?? null) ?? '';

        $credential = $this->instanceSftpCredentialRepository->findOneByInstance($instance);
        if ($credential === null) {
            $credential = new \App\Module\Core\Domain\Entity\InstanceSftpCredential(
                $instance,
                (string) ($output['username'] ?? sprintf('sftp%d', EntityIdentifier::require($instance->getId()))),
                $this->encryptionService->encrypt($password !== '' ? $password : bin2hex(random_bytes(18))),
            );
        } elseif ($password !== '') {
            $credential->setEncryptedPassword($this->encryptionService->encrypt($password));
        }

        if ($resultStatus !== JobResultStatus::Succeeded) {
            $credential->markProvisioningFailed(
                is_string($output['error_code'] ?? null) ? (string) $output['error_code'] : $job->getLastErrorCode(),
                is_string($output['message'] ?? null) ? (string) $output['message'] : ($job->getLastError() ?? 'SFTP provisioning failed.'),
            );
            $this->entityManager->persist($credential);

            return;
        }

        $backend = is_string($output['backend'] ?? null) ? (string) $output['backend'] : 'NONE';
        $host = is_string($output['host'] ?? null) ? (string) $output['host'] : null;
        $port = is_numeric($output['port'] ?? null) ? (int) $output['port'] : null;
        $rootPath = is_string($output['root_path'] ?? null) ? (string) $output['root_path'] : null;
        $credential->setBackend($backend);
        $credential->setHost($host);
        $credential->setPort($port);
        $credential->setRootPath($rootPath);
        $credential->setLastError(null, null);

        if (($payload['rotate'] ?? null) === false) {
            $credential->markProvisioned($credential->getRotatedAt() ?? $completedAt);
            $this->entityManager->persist($credential);

            return;
        }

        $expiresAt = $this->resolveSftpPasswordRevealExpiresAt($payload, $completedAt);

        $credential->markProvisioned($completedAt);
        $credential->setExpiresAt($expiresAt);
        $credential->setRevealedAt(null);
        $this->entityManager->persist($credential);

        $this->auditLogger->log(null, 'instance.sftp.credentials.rotated', [
            'instance_id' => $instance->getId(),
            'customer_id' => $instance->getCustomer()->getId(),
            'job_id' => $job->getId(),
            'credential_id' => $credential->getId(),
            'rotated_at' => $completedAt->format(DATE_RFC3339),
            'expires_at' => $expiresAt->format(DATE_RFC3339),
        ]);

    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function resolveSftpPasswordRevealExpiresAt(array $payload, DateTimeImmutable $completedAt): DateTimeImmutable
    {
        $fallbackExpiresAt = $completedAt->modify('+15 minutes');
        $expiresRaw = is_string($payload['expires_at'] ?? null) ? trim((string) $payload['expires_at']) : '';
        if ($expiresRaw === '') {
            return $fallbackExpiresAt;
        }

        try {
            $expiresAt = new DateTimeImmutable($expiresRaw);
        } catch (\Exception) {
            return $fallbackExpiresAt;
        }

        if ($expiresAt <= $completedAt) {
            return $fallbackExpiresAt;
        }

        return $expiresAt;
    }

    private function resolveInstanceBaseDir(Instance $instance): string
    {
        $baseDir = trim(($instance->getInstanceBaseDir() ?? ''));
        if ($baseDir !== '') {
            return rtrim($baseDir, '/\\');
        }

        $resolved = dirname($this->resolveInstanceDir($instance));

        return $resolved !== '' ? $resolved : '/srv';
    }

    private function resolveAgentOsType(Instance $instance): string
    {
        $stats = $instance->getNode()->getLastHeartbeatStats();
        $os = is_array($stats) && is_string($stats['os'] ?? null) ? strtolower((string) $stats['os']) : '';
        if ($os === 'windows') {
            return 'windows';
        }

        $metadata = $instance->getNode()->getMetadata();
        $metaOs = is_array($metadata) && is_string($metadata['os_type'] ?? null) ? strtolower((string) $metadata['os_type']) : '';

        return $metaOs !== '' ? $metaOs : 'linux';
    }

    private function queueSwitchedGameSftpRebind(Instance $instance, string $root): void
    {
        $credential = $this->instanceSftpCredentialRepository->findOneByInstance($instance);
        if ($credential === null || !$credential->isProvisioned() || $credential->getRootPath() === $root) {
            return;
        }

        $credential->markProvisioningPending();
        $this->entityManager->persist(new Job('instance.sftp.credentials.reset', [
            'instance_id' => (string) $instance->getId(),
            'customer_id' => (string) $instance->getCustomer()->getId(),
            'agent_id' => $instance->getNode()->getId(),
            'credential_id' => $credential->getId(),
            'username' => $credential->getUsername(),
            'one_time_password_secret' => $credential->getEncryptedPassword(),
            'install_path' => $root,
            'base_dir' => $this->resolveInstanceBaseDir($instance),
            'root_path' => $root,
            'preferred_backend' => 'PROFTPD_SFTP',
            'os_type' => 'linux',
            'rotate' => false,
        ]));
    }

    private function queueAutoAccessProvisionIfNeeded(Instance $instance, Job $sourceJob): void
    {
        $existingCredential = $this->instanceSftpCredentialRepository->findOneByInstance($instance);
        if ($existingCredential !== null) {
            return;
        }

        $activeReset = $this->jobRepository->findLatestByTypeAndInstanceId('instance.sftp.credentials.reset', EntityIdentifier::require($instance->getId()));
        if ($activeReset !== null && in_array($activeReset->getStatus(), [JobStatus::Queued, JobStatus::Claimed, JobStatus::Running], true)) {
            return;
        }

        $password = bin2hex(random_bytes(18));
        $expiresAt = (new DateTimeImmutable('+15 minutes'))->setTimezone(new \DateTimeZone('UTC'));
        $credential = new \App\Module\Core\Domain\Entity\InstanceSftpCredential(
            $instance,
            sprintf('gs_%d_%d', EntityIdentifier::require($instance->getId()), EntityIdentifier::require($instance->getCustomer()->getId())),
            $this->encryptionService->encrypt($password),
        );
        $credential->setExpiresAt($expiresAt);
        $credential->setRevealedAt(null);
        $credential->setBackend('NONE');
        $credential->setRootPath($this->resolveInstanceDir($instance));
        $credential->markProvisioningPending();
        $this->entityManager->persist($credential);
        $this->entityManager->flush();

        $job = new Job('instance.sftp.credentials.reset', [
            'instance_id' => (string) $instance->getId(),
            'customer_id' => (string) $instance->getCustomer()->getId(),
            'agent_id' => $instance->getNode()->getId(),
            'node_id' => $instance->getNode()->getId(),
            'credential_id' => $credential->getId(),
            'username' => $credential->getUsername(),
            'one_time_password_secret' => $this->encryptionService->encrypt($password),
            'install_path' => $this->resolveInstanceDir($instance),
            'base_dir' => $this->resolveInstanceBaseDir($instance),
            'root_path' => $this->resolveInstanceDir($instance),
            'preferred_backend' => $this->resolveAgentOsType($instance) === 'windows' ? 'WINDOWS_OPENSSH_SFTP' : 'PROFTPD_SFTP',
            'rotate' => true,
            'expires_at' => $expiresAt->format(DATE_RFC3339),
            'os_type' => $this->resolveAgentOsType($instance),
        ]);
        $this->entityManager->persist($job);

        $this->auditLogger->log(null, 'instance.access.auto_provision_queued', [
            'instance_id' => $instance->getId(),
            'source_job_id' => $sourceJob->getId(),
            'job_id' => $job->getId(),
            'username' => $credential->getUsername(),
            'backend' => $credential->getBackend(),
        ]);
    }

    private function applyDiskUpdatesFromJob(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        string $agentId,
        array $output,
        DateTimeImmutable $completedAt,
    ): void {
        if ($job->getType() === 'instance.disk.scan') {
            $payload = $job->getPayload();
            $instanceId = $payload['instance_id'] ?? null;
            if (!is_int($instanceId) && !is_string($instanceId)) {
                return;
            }

            $instance = $this->instanceRepository->find((int) $instanceId);
            if ($instance === null || $instance->getNode()->getId() !== $agentId) {
                return;
            }

            $lastScan = $instance->getDiskLastScannedAt();
            if ($lastScan !== null && $completedAt <= $lastScan) {
                return;
            }
            $requestedPath = JsonMap::strings($payload)['instance_dir'] ?? '';
            try {
                $currentPath = $instance->getGameSwitchRoot() ?? $this->resolveInstanceDir($instance);
            } catch (\RuntimeException) {
                return;
            }
            if ($requestedPath === '' || rtrim($requestedPath, '/') !== rtrim($currentPath, '/')) {
                return;
            }

            $usedBytes = self::diskScanBytes($output['used_bytes'] ?? null);
            if ($resultStatus === JobResultStatus::Succeeded && $usedBytes !== null) {
                $mode = self::identifier($output['disk_usage_mode'] ?? null);
                if ($mode === 'reflink' || $mode === 'dedicated') {
                    $instance->setDiskMeasuredWithReflink($mode === 'reflink');
                }
                $instance->setDiskUsedBytes($usedBytes);
                $instance->setDiskExclusiveBytes($mode === 'reflink' ? self::diskScanBytes($output['exclusive_bytes'] ?? null) : null);
                $instance->setDiskLastScannedAt($completedAt);
                $instance->setDiskScanError(null);
                $this->entityManager->persist($instance);
            } else {
                $message = $resultStatus === JobResultStatus::Succeeded
                    ? 'Invalid disk scan result.'
                    : (JsonMap::strings($output)['message'] ?? 'Disk scan failed.');
                $instance->setDiskLastScannedAt($completedAt);
                $instance->setDiskScanError($message);
                $this->entityManager->persist($instance);

                $this->auditLogger->log(null, 'instance.disk.scan_failed', [
                    'instance_id' => $instance->getId(),
                    'node_id' => $instance->getNode()->getId(),
                    'job_id' => $job->getId(),
                    'message' => $message,
                ]);
            }

            return;
        }

        if ($job->getType() !== 'node.disk.stat') {
            return;
        }

        $payload = JsonMap::strings($job->getPayload());
        $nodeId = $payload['node_id'] ?? $payload['agent_id'] ?? null;
        if ($nodeId !== $agentId) {
            return;
        }

        $node = $this->agentRepository->find($agentId);
        if ($node === null) {
            return;
        }

        if ($resultStatus !== JobResultStatus::Succeeded) {
            $metadata = $node->getMetadata() ?? [];
            $diskStat = JsonMap::fromValue($metadata['disk_stat'] ?? null) ?? [];
            $diskStat['last_attempt_at'] = $completedAt->format(DATE_RFC3339);
            $metadata['disk_stat'] = $diskStat;
            $node->setMetadata($metadata);
            $this->auditLogger->log(null, 'node.disk.stat_failed', [
                'node_id' => $node->getId(),
                'job_id' => $job->getId(),
                'message' => $output['message'] ?? 'Disk stat failed.',
            ]);
            return;
        }

        $freeBytes = is_numeric($output['free_bytes'] ?? null) ? (int) $output['free_bytes'] : null;
        $freePercent = is_numeric($output['free_percent'] ?? null) ? (float) $output['free_percent'] : null;
        if ($freeBytes === null || $freePercent === null) {
            return;
        }

        $states = $this->nodeDiskProtectionService->updateDiskStat($node, $freeBytes, $freePercent, $completedAt);
        $this->entityManager->persist($node);

        if ($node->getNodeDiskProtectionOverrideUntil() !== null && $freePercent >= $node->getNodeDiskProtectionThresholdPercent()) {
            $node->setNodeDiskProtectionOverrideUntil(null);
            $this->entityManager->persist($node);
            $this->auditLogger->log(null, 'node.disk.protection_override_cleared', [
                'node_id' => $node->getId(),
                'free_percent' => $freePercent,
            ]);
        }

        if ($states['previous'] !== $states['current']) {
            $this->auditLogger->log(null, 'node.disk.protection_state_changed', [
                'node_id' => $node->getId(),
                'previous' => $states['previous'],
                'current' => $states['current'],
                'free_percent' => $freePercent,
                'free_bytes' => $freeBytes,
            ]);
        }
    }

    private function parseSslExpiry(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    private function applyPublicServerUpdatesFromJob(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        string $agentId,
        array $output,
        DateTimeImmutable $completedAt,
    ): void {
        if ($job->getType() !== 'server.status.check') {
            return;
        }

        $payload = $job->getPayload();
        $serverId = $payload['server_id'] ?? null;
        if (!is_int($serverId) && !is_string($serverId)) {
            return;
        }

        $server = $this->publicServerRepository->find((int) $serverId);
        if ($server === null) {
            return;
        }

        $status = match ($resultStatus) {
            JobResultStatus::Succeeded => is_string($output['status'] ?? null) ? strtolower((string) $output['status']) : 'online',
            JobResultStatus::Failed => 'offline',
            JobResultStatus::Cancelled => 'unknown',
        };
        $online = in_array($status, ['running', 'up', 'alive', 'ok', 'online', 'success', 'reachable'], true);

        $statusCache = $server->getStatusCache();
        $statusCache['online'] = $online;
        $statusCache['status'] = $online ? 'online' : 'offline';
        $statusCache['players'] = is_numeric($output['players'] ?? null) ? (int) $output['players'] : null;
        $statusCache['max_players'] = is_numeric($output['max_players'] ?? null) ? (int) $output['max_players'] : null;
        $statusCache['map'] = JsonMap::strings($output)['map'] ?? null;
        $statusCache['name'] = JsonMap::strings($output)['name'] ?? null;
        $statusCache['last_error'] = $online ? null : $this->normalizePublicServerStatusError($output);
        $statusCache['query_duration_ms'] = is_numeric($output['query_duration_ms'] ?? $output['duration_ms'] ?? null) ? (int) ($output['query_duration_ms'] ?? $output['duration_ms']) : null;
        $statusCache['last_checked_at'] = $completedAt->format(DATE_RFC3339);
        $statusCache['checked_at'] = $statusCache['last_checked_at'];

        $server->setStatusCache($statusCache);
        $server->setLastCheckedAt($completedAt);
        $this->entityManager->persist($server);

        $this->auditLogger->log(null, 'public_server.status_checked', [
            'server_id' => $server->getId(),
            'job_id' => $job->getId(),
            'agent_id' => $agentId,
            'status' => $status,
        ]);
    }


    private function normalizePublicServerStatusError(array $output): string
    {
        foreach (['last_error', 'error', 'message', 'reason'] as $key) {
            $text = JsonMap::strings($output)[$key] ?? '';
            if (trim($text) !== '') {
                return mb_substr(trim($text), 0, 240);
            }
        }

        return 'Query fehlgeschlagen oder Server nicht erreichbar.';
    }

    private function applyInstanceQueryUpdatesFromJob(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        string $agentId,
        array $output,
        DateTimeImmutable $completedAt,
    ): void {
        if ($job->getType() !== 'instance.query.check') {
            return;
        }

        $payload = $job->getPayload();
        $instanceId = $payload['instance_id'] ?? null;
        if (!is_int($instanceId) && !is_string($instanceId)) {
            return;
        }

        $instance = $this->instanceRepository->find((int) $instanceId);
        if ($instance === null || $instance->getNode()->getId() !== $agentId || $instance->getQueryCheckedAt() > $completedAt) {
            return;
        }

        $cache = $instance->getQueryStatusCache();
        $invalidatedAt = JsonMap::strings($cache)['invalidated_at'] ?? '';
        if ($invalidatedAt !== '' && $job->getCreatedAt() < new DateTimeImmutable($invalidatedAt)) {
            return;
        }

        $runtimeProbe = ($payload['runtime_status_check'] ?? false) === true;
        $runtimeStatus = $resultStatus !== JobResultStatus::Cancelled && $runtimeProbe
            ? JsonMap::strings($output)['runtime_status'] ?? null
            : null;
        if (!in_array($runtimeStatus, ['running', 'offline', 'starting', 'lan', 'crashed'], true)) {
            $runtimeStatus = null;
        }

        $rawStatus = is_string($output['status'] ?? null) ? strtolower((string) $output['status']) : null;
        $status = match ($resultStatus) {
            JobResultStatus::Succeeded => match ($rawStatus) {
                'online', 'running', 'up' => 'running',
                'starting', 'booting' => 'starting',
                'offline', 'stopped', 'down' => 'offline',
                default => 'unknown',
            },
            JobResultStatus::Failed => 'unknown',
            JobResultStatus::Cancelled => 'unknown',
        };

        if (!in_array($runtimeStatus, ['offline', 'crashed', 'starting'], true)) {
            $fallback = $this->resolveA2sFallbackAttempt($resultStatus, $payload, $output);
            if ($fallback !== null) {
                $this->queueA2sFallbackAttempt($instance, $payload, $completedAt, $fallback['primary'], $fallback['port']);
                return;
            }
        }

        $cache['status'] = $status;
        $cache['runtime_status'] = $runtimeStatus;
        $cache['runtime_checked_at'] = $runtimeProbe ? $completedAt->format(DATE_ATOM) : null;
        $cache['players'] = $resultStatus === JobResultStatus::Succeeded && is_numeric($output['players'] ?? null)
            ? (int) $output['players']
            : null;
        $cache['max_players'] = $resultStatus === JobResultStatus::Succeeded && is_numeric($output['max_players'] ?? null)
            ? (int) $output['max_players']
            : null;
        $cache['message'] = JsonMap::strings($output)['message'] ?? null;
        $cache['map'] = $resultStatus === JobResultStatus::Succeeded && is_string($output['map'] ?? null)
            ? (string) $output['map']
            : null;
        $cache['version'] = $resultStatus === JobResultStatus::Succeeded && is_string($output['version'] ?? null)
            ? (string) $output['version']
            : null;
        $cache['motd'] = $resultStatus === JobResultStatus::Succeeded && is_string($output['motd'] ?? null)
            ? (string) $output['motd']
            : null;
        $cache['latency_ms'] = is_numeric($output['latency_ms'] ?? null) ? (int) $output['latency_ms'] : null;
        $cache['result'] = QueryResultNormalizer::fromAgentOutput(JsonMap::fromValue($output) ?? [], JsonMap::strings($payload)['query_type'] ?? null, $resultStatus);
        $cache['checked_at'] = $completedAt->format(DATE_RFC3339);
        unset($cache['queued_at']);

        $instance->setQueryStatusCache($cache);
        $instance->setQueryCheckedAt($completedAt);
        $this->entityManager->persist($instance);

        $this->auditLogger->log(null, 'instance.query.checked', [
            'instance_id' => $instance->getId(),
            'job_id' => $job->getId(),
            'agent_id' => $agentId,
            'status' => $status,
        ]);
    }


    /**
     * @param array<array-key, mixed> $payload
     * @param array<array-key, mixed> $output
     * @return array{primary: int, port: int}|null
     */
    private function resolveA2sFallbackAttempt(JobResultStatus $resultStatus, array $payload, array $output): ?array
    {
        $queryType = strtolower(JsonMap::strings($payload)['query_type'] ?? '');
        if ($resultStatus === JobResultStatus::Cancelled || !in_array($queryType, ['steam_a2s', 'a2s'], true)
            || ($payload['fallback_attempted'] ?? false) === true || !$this->outputContainsUnreachableError($output)) {
            return null;
        }

        $portRange = ['options' => ['min_range' => 1, 'max_range' => 65535]];
        $primary = filter_var($payload['query_port'] ?? null, FILTER_VALIDATE_INT, $portRange);
        if ($primary === false) {
            return null;
        }

        // An explicitly empty list means no other reserved port is suitable.
        $candidates = array_key_exists('fallback_query_ports', $payload)
            ? JsonArray::orEmpty($payload['fallback_query_ports'])
            : [$payload['game_port'] ?? null];
        foreach (array_keys($candidates) as $index) {
            $port = filter_var($candidates[$index], FILTER_VALIDATE_INT, $portRange);
            if ($port !== false && $port !== $primary) {
                return ['primary' => $primary, 'port' => $port];
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $output
     */
    private function outputContainsUnreachableError(array $output): bool
    {
        $errorCode = strtolower((string) ($output['error_code'] ?? ''));
        if (in_array($errorCode, ['query_unreachable', 'query_timeout'], true)) {
            return true;
        }

        $json = json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $encoded = strtolower($json !== false ? $json : '');

        return str_contains($encoded, 'query_unreachable')
            || str_contains($encoded, 'query_timeout')
            || str_contains($encoded, 'connection refused')
            || str_contains($encoded, 'i/o timeout')
            || str_contains($encoded, 'timed out')
            || str_contains($encoded, 'unreachable');
    }


    /**
     * @param array<array-key, mixed> $payload
     */
    private function queueA2sFallbackAttempt(Instance $instance, array $payload, DateTimeImmutable $completedAt, int $primaryQueryPort, int $fallbackQueryPort): void
    {
        $fallbackPayload = $payload;
        $fallbackPayload['query_port'] = (string) $fallbackQueryPort;
        $fallbackPayload['fallback_attempted'] = true;
        $fallbackPayload['fallback_from_query_port'] = (string) $primaryQueryPort;

        $config = JsonArray::orEmpty($fallbackPayload['config'] ?? null);
        $config['fallback_attempted'] = true;
        $fallbackPayload['config'] = $config;

        $this->entityManager->persist(new Job('instance.query.check', $fallbackPayload));

        $cache = $instance->getQueryStatusCache();
        $cache['queued_at'] = $completedAt->format(DATE_ATOM);
        $instance->setQueryStatusCache($cache);
        $this->entityManager->persist($instance);

        $this->auditLogger->log(null, 'instance.query.retry_queued', [
            'instance_id' => $instance->getId(),
            'query_type' => $payload['query_type'] ?? null,
            'from_port' => $primaryQueryPort,
            'to_port' => $fallbackQueryPort,
        ]);
    }

    private function applyBackupUpdatesFromJob(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        string $agentId,
        array $output,
        DateTimeImmutable $completedAt,
    ): void {
        if (!in_array($job->getType(), ['instance.backup.create', 'instance.backup.restore'], true)) {
            return;
        }

        $payload = $job->getPayload();
        $backupId = self::identifier($payload['backup_id'] ?? null);
        if (!is_int($backupId) && !is_string($backupId)) {
            return;
        }

        $backup = $this->backupRepository->find((int) $backupId);
        if ($backup === null) {
            return;
        }

        if ($job->getType() === 'instance.backup.create') {
            $status = $resultStatus === JobResultStatus::Succeeded ? BackupStatus::Succeeded : BackupStatus::Failed;
            $backup->markStatus($status, $completedAt);

            if ($resultStatus === JobResultStatus::Succeeded) {
                $sizeBytes = is_numeric($output['size_bytes'] ?? null) ? (int) $output['size_bytes'] : null;
                $checksum = is_string($output['sha256'] ?? null) ? trim((string) $output['sha256']) : null;
                $archivePath = is_string($output['backup_path'] ?? null) ? trim((string) $output['backup_path']) : null;

                $backup->setSizeBytes($sizeBytes);
                $backup->setChecksumSha256($checksum !== '' ? $checksum : null);
                $backup->setArchivePath($archivePath !== '' ? $archivePath : null);
                $backup->setError(null, null);

                $this->enforceBackupRetention($backup->getDefinition(), $backup);
            } else {
                $errorCode = is_string($output['error_code'] ?? null) ? (string) $output['error_code'] : 'backup_create_failed';
                $errorMessage = is_string($output['error'] ?? null) ? (string) $output['error'] : 'Backup creation failed.';
                $backup->setError($errorCode, $errorMessage);
            }

            $schedule = $backup->getDefinition()->getSchedule();
            if ($schedule !== null) {
                if ($resultStatus === JobResultStatus::Succeeded) {
                    $schedule->markRun($completedAt, 'succeeded');
                } else {
                    $schedule->markRun($completedAt, 'failed', $backup->getErrorCode());
                }
                $this->entityManager->persist($schedule);
            }

            $this->entityManager->persist($backup);

            $this->auditLogger->log(null, 'instance.backup.completed', [
                'backup_id' => $backup->getId(),
                'definition_id' => $backup->getDefinition()->getId(),
                'job_id' => $job->getId(),
                'agent_id' => $agentId,
                'status' => $status->value,
                'size_bytes' => $backup->getSizeBytes(),
                'checksum_sha256' => $backup->getChecksumSha256(),
                'error_code' => $backup->getErrorCode(),
            ]);

            return;
        }

        $this->auditLogger->log(null, 'instance.backup.restore_completed', [
            'backup_id' => $backup->getId(),
            'definition_id' => $backup->getDefinition()->getId(),
            'job_id' => $job->getId(),
            'agent_id' => $agentId,
            'status' => $resultStatus->value,
            'error_code' => is_string($output['error_code'] ?? null) ? $output['error_code'] : null,
        ]);
    }

    private function enforceBackupRetention(\App\Module\Core\Domain\Entity\BackupDefinition $definition, \App\Module\Core\Domain\Entity\Backup $keepBackup): void
    {
        $schedule = $definition->getSchedule();
        if ($schedule === null) {
            return;
        }

        $backups = $this->backupRepository->findByDefinition($definition);
        $now = new DateTimeImmutable();

        $retentionCount = max(0, $schedule->getRetentionCount());
        $retentionDays = max(0, $schedule->getRetentionDays());
        $cutoff = $retentionDays > 0 ? $now->modify(sprintf('-%d days', $retentionDays)) : null;

        $keptSucceeded = 0;
        foreach ($backups as $entry) {
            if ($entry->getId() === $keepBackup->getId()) {
                $keptSucceeded++;
                continue;
            }

            if ($entry->getStatus() !== BackupStatus::Succeeded) {
                continue;
            }

            $deleteForAge = $cutoff !== null && ($entry->getCompletedAt() ?? $entry->getCreatedAt()) < $cutoff;
            $deleteForCount = $retentionCount > 0 && $keptSucceeded >= $retentionCount;

            if ($deleteForAge || $deleteForCount) {
                $this->entityManager->remove($entry);
                continue;
            }

            $keptSucceeded++;
        }
    }

    /**
     * @param array<array-key,mixed> $payload
     * @return array<array-key,mixed>
     */
    private function resolveBackupTargetPayload(string $jobType, array $payload): array
    {
        if (!in_array($jobType, ['instance.backup.create', 'instance.backup.restore'], true)) {
            return $payload;
        }

        $definition = null;
        if ($jobType === 'instance.backup.create') {
            $definitionId = self::identifier($payload['definition_id'] ?? null);
            if (is_int($definitionId) || is_string($definitionId)) {
                $definition = $this->backupDefinitionRepository->find((int) $definitionId);
            }
        }

        if ($jobType === 'instance.backup.restore') {
            $backupId = self::identifier($payload['backup_id'] ?? null);
            if (is_int($backupId) || is_string($backupId)) {
                $backup = $this->backupRepository->find((int) $backupId);
                $definition = $backup?->getDefinition();
            }
        }

        if (!$definition instanceof \App\Module\Core\Domain\Entity\BackupDefinition) {
            return $payload;
        }

        $target = null;
        $payloadTargetId = self::identifier($payload['backup_target_id'] ?? null);
        if ((is_int($payloadTargetId) || is_string($payloadTargetId)) && (string) $payloadTargetId !== '') {
            $target = $this->backupTargetRepository->find((int) $payloadTargetId);
        }

        if (!$target instanceof \App\Module\Core\Domain\Entity\BackupTarget) {
            $target = $definition->getBackupTarget();
        }

        if ($target === null || !$target->isEnabled()) {
            $payload['backup_target_type'] = 'local';
            return $payload;
        }

        $config = $target->getConfig();
        $payload['backup_target_id'] = (string) $target->getId();
        $payload['backup_target_type'] = $target->getType()->value;
        $payload['backup_target_config'] = $config;

        if (in_array($target->getType()->value, ['webdav', 'nextcloud'], true)) {
            $encrypted = $target->getEncryptedCredentials();
            $secret = [];
            foreach (['password', 'token', 'username'] as $key) {
                $credential = JsonMap::strings($encrypted[$key] ?? null);
                if (is_string($credential['key_id'] ?? null)
                    && is_string($credential['nonce'] ?? null)
                    && is_string($credential['ciphertext'] ?? null)
                ) {
                    $secret[$key] = $this->encryptionService->decrypt([
                        'key_id' => $credential['key_id'],
                        'nonce' => $credential['nonce'],
                        'ciphertext' => $credential['ciphertext'],
                    ]);
                }
            }
            if ($secret !== []) {
                $payload['backup_target_secret'] = $secret;
            }
        }

        return $payload;
    }


    private function applyVoiceUpdatesFromJob(
        \App\Module\Core\Domain\Entity\Job $job,
        JobResultStatus $resultStatus,
        string $agentId,
        array $output,
        DateTimeImmutable $completedAt,
    ): void {
        if (!in_array($job->getType(), ['voice.probe', 'voice.action.start', 'voice.action.stop', 'voice.action.restart'], true)) {
            return;
        }

        $voiceInstanceId = (int) ($job->getPayload()['voice_instance_id'] ?? 0);
        if ($voiceInstanceId <= 0) {
            return;
        }

        $instance = $this->voiceInstanceRepository->find($voiceInstanceId);
        if ($instance === null) {
            return;
        }

        if ($job->getType() === 'voice.probe') {
            $status = $resultStatus === JobResultStatus::Succeeded ? (string) ($output['status'] ?? 'unknown') : 'unknown';
            $instance->updateStatus(
                strtolower($status),
                is_numeric($output['players_online'] ?? null) ? (int) $output['players_online'] : null,
                is_numeric($output['players_max'] ?? null) ? (int) $output['players_max'] : null,
                $resultStatus === JobResultStatus::Failed ? ((string) ($output['message'] ?? 'Probe failed.')) : null,
                $resultStatus === JobResultStatus::Failed ? ((string) ($output['error_code'] ?? 'voice_query_failed')) : null,
                $completedAt,
            );
        } else {
            if ($resultStatus === JobResultStatus::Failed) {
                $instance->updateStatus(
                    $instance->getStatus(),
                    $instance->getPlayersOnline(),
                    $instance->getPlayersMax(),
                    (string) ($output['message'] ?? 'Action failed.'),
                    (string) ($output['error_code'] ?? 'voice_action_failed'),
                    $completedAt,
                );
            }
        }

        $this->entityManager->persist($instance);
        $this->auditLogger->log(null, 'voice.job_applied', [
            'voice_instance_id' => $instance->getId(),
            'job_id' => $job->getId(),
            'agent_id' => $agentId,
            'job_type' => $job->getType(),
            'status' => $resultStatus->value,
        ]);
    }

    private function applyGdprAnonymizationFromJob(\App\Module\Core\Domain\Entity\Job $job, JobResultStatus $resultStatus, string $agentId): void
    {
        if ($job->getType() !== 'gdpr.anonymize_user') {
            return;
        }

        if ($resultStatus !== JobResultStatus::Succeeded) {
            return;
        }

        $payload = $job->getPayload();
        $userId = $payload['user_id'] ?? null;
        if (!is_int($userId) && !is_string($userId)) {
            return;
        }

        $user = $this->userRepository->find((int) $userId);
        if ($user === null) {
            return;
        }

        $this->gdprAnonymizer->anonymize($user);

        $request = $this->gdprDeletionRequestRepository->findByJobId($job->getId());
        if ($request !== null) {
            $request->markCompleted();
            $this->entityManager->persist($request);
        }

        $this->auditLogger->log(null, 'gdpr.user_anonymized', [
            'user_id' => $user->getId(),
            'job_id' => $job->getId(),
            'agent_id' => $agentId,
        ]);
    }

    private function resolveInstanceDir(\App\Module\Core\Domain\Entity\Instance $instance): string
    {
        if ($this->filesystemResolver instanceof GameServerPathResolver) {
            return $this->filesystemResolver->resolveRoot($instance);
        }

        if ($this->filesystemResolver instanceof InstanceFilesystemResolver) {
            // Backward compatibility for stale compiled containers during rolling deploys.
            return $this->filesystemResolver->resolveInstanceDir($instance);
        }

        throw new \RuntimeException('Unsupported filesystem resolver implementation.');
    }


    private static function numericValue(mixed $value): int|float|string|null
    {
        return is_numeric($value) ? $value : null;
    }

    private static function identifier(mixed $value): int|string|null
    {
        return is_int($value) || is_string($value) ? $value : null;
    }

    private static function diskScanBytes(mixed $value): ?int
    {
        $value = self::identifier($value);
        if ($value === null) {
            return null;
        }

        $bytes = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $bytes === false ? null : $bytes;
    }

    private static function positiveCount(mixed $value): int
    {
        return is_int($value) && $value > 0 ? $value : 1;
    }
}
