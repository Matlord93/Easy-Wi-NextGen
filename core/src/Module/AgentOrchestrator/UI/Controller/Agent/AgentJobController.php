<?php

declare(strict_types=1);

namespace App\Module\AgentOrchestrator\UI\Controller\Agent;

use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Module\Voice\Application\ViewerSnapshotNormalizer;
use App\Module\Musicbot\Application\MusicbotPayloadLogSummarizer;
use App\Module\AgentOrchestrator\Application\AgentJobResultApplier;
use App\Module\AgentOrchestrator\Domain\Entity\AgentJob;
use App\Module\AgentOrchestrator\Domain\Enum\AgentJobStatus;
use App\Module\Core\Application\AgentSignatureVerifier;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Repository\AgentJobRepository;
use App\Repository\AgentRepositoryInterface;
use DateInterval;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;

#[Route(path: '/agent')]
final class AgentJobController
{
    private const STALE_JOB_INTERVAL = 'PT15M';

    public function __construct(
        private readonly AgentRepositoryInterface $agentRepository,
        private readonly AgentJobRepository $jobRepository,
        private readonly AgentSignatureVerifier $signatureVerifier,
        private readonly EncryptionServiceInterface $encryptionService,
        private readonly EntityManagerInterface $entityManager,
        private readonly CacheInterface $cache,
        private readonly AgentJobResultApplier $resultApplier,
        private readonly LoggerInterface $logger,
        private readonly \App\Module\Core\Application\JobHistoryPolicy $history,
    ) {
    }

    #[Route(path: '/{nodeId}/jobs', name: 'agent_jobs_poll', methods: ['GET'])]
    public function pollJobs(Request $request, string $nodeId): JsonResponse
    {
        $agent = $this->requireAgent($request, $nodeId);
        $now = new \DateTimeImmutable();
        $this->expireStaleJobs($now);

        $limit = (int) $request->query->get('limit', 1);
        $maxConcurrency = $agent->getJobConcurrency();
        $runningJobs = $this->jobRepository->countRunningForNode($agent->getId());
        $availableSlots = max(0, $maxConcurrency - $runningJobs);
        if ($availableSlots <= 0) {
            return new JsonResponse([
                'jobs' => [],
                'max_concurrency' => $maxConcurrency,
            ]);
        }

        $effectiveLimit = min(max(1, $limit), $availableSlots);
        $jobs = $this->jobRepository->findQueuedForNode($agent->getId(), $effectiveLimit);
        if (!$agent->hasKvmRole()) {
            $allowed = array_values(array_filter($jobs, fn (AgentJob $job): bool => !$this->rejectKvmSetup($job)));
            if (count($allowed) < count($jobs)) {
                $this->entityManager->flush();
            }
            $jobs = $allowed;
        }

        return new JsonResponse([
            'jobs' => array_map([$this, 'normalizeJob'], $jobs),
            'max_concurrency' => $maxConcurrency,
        ]);
    }

    #[Route(path: '/{nodeId}/jobs/{jobId}/start', name: 'agent_jobs_start', methods: ['POST'])]
    public function startJob(Request $request, string $nodeId, string $jobId): JsonResponse
    {
        $agent = $this->requireAgent($request, $nodeId);
        $job = $this->jobRepository->find($jobId);
        if ($job === null || $job->getNode()->getId() !== $nodeId) {
            return new JsonResponse(['error' => 'Job not found.'], JsonResponse::HTTP_NOT_FOUND);
        }

        if ($job->getStatus() !== AgentJobStatus::Queued) {
            return new JsonResponse(['error' => 'Job not queued.'], JsonResponse::HTTP_CONFLICT);
        }
        if (!$agent->hasKvmRole() && $this->rejectKvmSetup($job)) {
            $this->entityManager->flush();

            return new JsonResponse(['error' => 'kvm_role_required'], JsonResponse::HTTP_FORBIDDEN);
        }

        $job->markRunning();
        $this->entityManager->flush();

        return new JsonResponse(['status' => 'ok']);
    }

    private function rejectKvmSetup(AgentJob $job): bool
    {
        if ('kvm.managed' !== $job->getType() || 'host.setup' !== ($job->getPayload()['action'] ?? null)) {
            return false;
        }
        $job->setErrorText('KVM host setup requires the assigned KVM role.');
        $job->markFinished(AgentJobStatus::Failed);

        return true;
    }

    #[Route(path: '/{nodeId}/jobs/{jobId}/finish', name: 'agent_jobs_finish', methods: ['POST'])]
    public function finishJob(Request $request, string $nodeId, string $jobId): JsonResponse
    {
        $this->requireAgent($request, $nodeId);
        $job = $this->jobRepository->find($jobId);
        if ($job === null || $job->getNode()->getId() !== $nodeId) {
            return new JsonResponse(['error' => 'Job not found.'], JsonResponse::HTTP_NOT_FOUND);
        }
        if (self::isKvmReinstallation($job)) {
            return $this->entityManager->getConnection()->transactional(function () use ($job, $request): JsonResponse {
                $this->entityManager->refresh($job, LockMode::PESSIMISTIC_WRITE);
                if (AgentJobStatus::Success === $job->getStatus() || (AgentJobStatus::Failed === $job->getStatus() && null !== $job->getResultPayload())) {
                    return new JsonResponse(['status' => 'ok']);
                }

                return $this->recordFinishedJob($request, $job);
            });
        }

        return $this->recordFinishedJob($request, $job);
    }

    private static function isKvmReinstallation(AgentJob $job): bool
    {
        return 'kvm.managed' === $job->getType() && 'vm.reinstall' === ($job->getPayload()['action'] ?? null);
    }

    private function recordFinishedJob(Request $request, AgentJob $job): JsonResponse
    {
        $payload = $request->toArray();
        $statusRaw = strtolower((string) ($payload['status'] ?? ''));
        $status = match ($statusRaw) {
            'success' => AgentJobStatus::Success,
            'failed' => AgentJobStatus::Failed,
            default => throw new BadRequestHttpException('Invalid status.'),
        };

        $resultPayload = JsonArray::fromValue($payload['result_payload'] ?? null);
        $strings = JsonMap::strings($payload);
        $rawResultPayload = $strings['result_payload'] ?? null;

        // Snapshot agents may return the snapshot content as a raw string instead of a wrapped array.
        if ($resultPayload === null && is_string($rawResultPayload) && $rawResultPayload !== '') {
            if (str_contains($job->getType(), 'snapshot.create')) {
                $resultPayload = ['snapshot' => $rawResultPayload];
            }
        }

        $resultSummary = MusicbotPayloadLogSummarizer::summarizeJobPayload($resultPayload);
        $finishLogContext = [
            'stage' => 'finish',
            'job_id' => $job->getId(),
            'job_type' => $job->getType(),
            'runtime_ready' => $this->formatReadinessLogValue($resultSummary['runtime_ready'] ?? null, $job->getType()),
            'teamspeak_connected' => $this->formatReadinessLogValue($resultSummary['teamspeak_connected'] ?? null, $job->getType()),
            'audio_backend_ready' => $this->formatReadinessLogValue($resultSummary['audio_backend_ready'] ?? null, $job->getType()),
            'audio_backend_status' => $resultSummary['audio_backend_status'] ?? null,
            'playback_state' => $resultSummary['playback_state'] ?? null,
            'queue_count' => $resultSummary['queue_count'] ?? null,
            'output_backend' => $resultSummary['output_backend'] ?? null,
            'updated_at' => $resultSummary['updated_at'] ?? null,
        ];
        if ($status === AgentJobStatus::Success) {
            $this->logger->debug('Agent job finished successfully.', $finishLogContext);
        } else {
            $this->logger->warning('Agent job finished with failure status.', $finishLogContext);
        }

        $job->setLogText($status === AgentJobStatus::Failed || $this->history->keepsJob($job->getType()) ? ($strings['log_text'] ?? null) : null);
        $job->setErrorText($strings['error_text'] ?? null);
        $job->setResultPayload($resultPayload);
        $job->markFinished($status);
        $this->resultApplier->apply($job, $status, JsonMap::fromValue($resultPayload));
        $this->applyViewerSnapshotCache($job, $resultPayload);
        $this->applyServerGroupCache($job, $resultPayload);
        $this->applyServerSummaryCache($job, $resultPayload);
        $this->applyServerQueryCache($job, $resultPayload);
        $this->entityManager->flush();

        return new JsonResponse(['status' => 'ok']);
    }

    private function formatReadinessLogValue(mixed $value, string $jobType): string
    {
        unset($jobType);

        if ($value === true) {
            return 'yes';
        }
        if ($value === false) {
            return 'no';
        }
        if ($value === 'preserved' || $value === 'unknown') {
            return $value;
        }

        return 'unknown';
    }

    private function requireAgent(Request $request, string $nodeId): \App\Module\Core\Domain\Entity\Agent
    {
        $agentId = AgentSignatureVerifier::normalizeAgentIdHeaderValue($request->headers->get('X-Agent-ID'));
        if ($agentId === '' || $agentId !== $nodeId) {
            throw new UnauthorizedHttpException('hmac', 'Missing or mismatched agent id.');
        }

        $agent = $this->agentRepository->find($agentId);
        if ($agent === null) {
            throw new UnauthorizedHttpException('hmac', 'Unknown agent.');
        }

        $secret = $this->encryptionService->decrypt($agent->getSecretPayload());
        $this->signatureVerifier->verify($request, $agentId, $secret);

        return $agent;
    }

    private function normalizeJob(\App\Module\AgentOrchestrator\Domain\Entity\AgentJob $job): array
    {
        return [
            'id' => $job->getId(),
            'type' => $job->getType(),
            'payload' => $job->getPayload(),
            'created_at' => $job->getCreatedAt()->format(DATE_RFC3339),
        ];
    }

    private function expireStaleJobs(\DateTimeImmutable $now): void
    {
        $cutoff = $now->sub(new DateInterval(self::STALE_JOB_INTERVAL));
        $staleJobs = $this->jobRepository->findRunningBefore($cutoff);
        if ($staleJobs === []) {
            return;
        }

        foreach ($staleJobs as $job) {
            if ($job->getStatus() !== AgentJobStatus::Running) {
                continue;
            }
            if (self::isKvmReinstallation($job)) {
                $this->entityManager->getConnection()->transactional(function () use ($job, $cutoff, $now): void {
                    $this->entityManager->refresh($job, LockMode::PESSIMISTIC_WRITE);
                    if (AgentJobStatus::Running === $job->getStatus() && (null === $job->getStartedAt() || $job->getStartedAt() < $cutoff)) {
                        $job->setErrorText('Job timed out.');
                        $job->markFinished(AgentJobStatus::Failed, $now);
                        $this->entityManager->flush();
                    }
                });

                continue;
            }
            $job->setErrorText('Job timed out.');
            $job->markFinished(AgentJobStatus::Failed, $now);
        }

        $this->entityManager->flush();
    }

    /** @param array<array-key, mixed>|null $resultPayload */
    private function applyViewerSnapshotCache(AgentJob $job, ?array $resultPayload): void
    {
        if ($resultPayload === null) {
            return;
        }

        if (!in_array($job->getType(), ['ts3.viewer.snapshot', 'ts6.viewer.snapshot'], true)) {
            return;
        }

        $cacheKey = $job->getPayload()['cache_key'] ?? null;
        if (!is_string($cacheKey) || $cacheKey === '') {
            return;
        }

        $normalized = ViewerSnapshotNormalizer::normalize(JsonMap::fromValue($resultPayload) ?? []);
        $snapshot = [
            'status' => 'ok',
            'server' => $normalized['server'],
            'channels' => $normalized['channels'],
            'clients' => $normalized['clients'],
            'snapshot' => $normalized,
            'generated_at' => $resultPayload['generated_at'] ?? (new \DateTimeImmutable())->format(DATE_ATOM),
        ];

        $ttlSeconds = (int) ($job->getPayload()['cache_ttl_seconds'] ?? 30);
        $ttlSeconds = max(1, $ttlSeconds);

        $this->cache->delete($cacheKey);
        $this->cache->get($cacheKey, function (\Symfony\Contracts\Cache\ItemInterface $item) use ($snapshot, $ttlSeconds): array {
            $item->expiresAfter($ttlSeconds);
            return $snapshot;
        });
    }

    /** @param array<array-key, mixed>|null $resultPayload */
    private function applyServerGroupCache(AgentJob $job, ?array $resultPayload): void
    {
        if ($resultPayload === null) {
            return;
        }

        if (!in_array($job->getType(), ['ts3.virtual.servergroup.list', 'ts6.virtual.servergroup.list'], true)) {
            return;
        }

        $cacheKey = $job->getPayload()['cache_key'] ?? null;
        if (!is_string($cacheKey) || $cacheKey === '') {
            return;
        }

        $snapshot = [
            'status' => 'ok',
            'groups' => JsonArray::orEmpty($resultPayload['groups'] ?? null),
        ];

        $this->cache->delete($cacheKey);
        $this->cache->get($cacheKey, function (\Symfony\Contracts\Cache\ItemInterface $item) use ($snapshot): array {
            $item->expiresAfter(60);
            return $snapshot;
        });
    }

    /** @param array<array-key, mixed>|null $resultPayload */
    private function applyServerSummaryCache(AgentJob $job, ?array $resultPayload): void
    {
        if ($resultPayload === null) {
            return;
        }

        if (!in_array($job->getType(), ['ts3.virtual.summary', 'ts6.virtual.summary'], true)) {
            return;
        }

        $cacheKey = $job->getPayload()['cache_key'] ?? null;
        if (!is_string($cacheKey) || $cacheKey === '') {
            return;
        }

        $snapshot = [
            'status' => 'ok',
            'clients_online' => (int) ($resultPayload['clients_online'] ?? 0),
            'max_clients' => (int) ($resultPayload['max_clients'] ?? 0),
            'voice_port' => (int) ($resultPayload['voice_port'] ?? 0),
            'filetransfer_port' => (int) ($resultPayload['filetransfer_port'] ?? 0),
        ];

        $this->cache->delete($cacheKey);
        $this->cache->get($cacheKey, function (\Symfony\Contracts\Cache\ItemInterface $item) use ($snapshot): array {
            $item->expiresAfter(30);
            return $snapshot;
        });
    }

    /** @param array<array-key, mixed>|null $resultPayload */
    private function applyServerQueryCache(AgentJob $job, ?array $resultPayload): void
    {
        if ($resultPayload === null) {
            return;
        }

        $handled = [
            'ts3.virtual.ban.list',
            'ts6.virtual.ban.list',
            'ts3.virtual.channel.list',
            'ts6.virtual.channel.list',
            'ts3.virtual.client.list',
            'ts6.virtual.client.list',
            'ts3.virtual.log.view',
            'ts6.virtual.log.view',
            'ts3.virtual.snapshot.create',
            'ts6.virtual.snapshot.create',
        ];
        if (!in_array($job->getType(), $handled, true)) {
            return;
        }

        $cacheKey = $job->getPayload()['cache_key'] ?? null;
        if (!is_string($cacheKey) || $cacheKey === '') {
            return;
        }

        // Normalize: if the agent returned a keyed object instead of a flat list,
        // extract the relevant array based on the job type.
        $payloadArray = $resultPayload;
        if (!isset($resultPayload[0]) && !empty($resultPayload)) {
            $jobType = $job->getType();
            if (str_contains($jobType, 'client')) {
                $payloadArray = JsonArray::fromValue($resultPayload['clients'] ?? null) ?? $resultPayload;
            } elseif (str_contains($jobType, 'channel')) {
                $payloadArray = JsonArray::fromValue($resultPayload['channels'] ?? null) ?? $resultPayload;
            } elseif (str_contains($jobType, 'ban')) {
                $payloadArray = JsonArray::fromValue($resultPayload['bans'] ?? null) ?? $resultPayload;
            } elseif (str_contains($jobType, 'log')) {
                $payloadArray = JsonArray::fromValue($resultPayload['logs'] ?? $resultPayload['entries'] ?? null) ?? $resultPayload;
            }
        }

        $snapshot = [
            'status' => 'ok',
            'payload' => $payloadArray,
        ];

        $this->cache->delete($cacheKey);
        $this->cache->get($cacheKey, function (\Symfony\Contracts\Cache\ItemInterface $item) use ($snapshot): array {
            $item->expiresAfter(30);
            return $snapshot;
        });
    }
}
