<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\UI\Controller\Customer;

use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Http\RequestActor;

use App\Message\RunInstanceActionMessage;
use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\DiskEnforcementService;
use App\Module\Core\Application\JobLogger;
use App\Module\Core\Application\JobPayloadMasker;
use App\Module\Core\Application\SetupChecker;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\JobResult;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\JobResultStatus;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Core\UI\Api\ResponseEnvelopeFactory;
use App\Module\Core\UI\Api\ResponseEnvelopeFactoryInterface;
use App\Module\Gameserver\Application\GameserverDepotCache;
use App\Module\Gameserver\Application\GameserverRuntimeJobs;
use App\Module\Gameserver\Application\InstanceInstallService;
use App\Module\Gameserver\Application\InstanceJobPayloadBuilder;
use App\Module\Gameserver\Application\MinecraftPortPlan;
use App\Module\Gameserver\Application\TemplateInstallResolver;
use App\Module\Gameserver\Application\TemplateInstallResolverInterface;
use App\Module\Ports\Infrastructure\Repository\PortBlockRepositoryInterface;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\JobLogRepository;
use App\Repository\JobRepositoryInterface;
use App\Module\Gameserver\Application\GameserverGameSwitcher;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CustomerJobApiController
{
    public function __construct(
        private readonly InstanceRepositoryInterface $instanceRepository,
        private readonly JobRepositoryInterface $jobRepository,
        private readonly JobLogRepository $jobLogRepository,
        private readonly JobLogger $jobLogger,
        private readonly JobPayloadMasker $jobPayloadMasker,
        private readonly DiskEnforcementService $diskEnforcementService,
        private readonly AppSettingsServiceInterface $appSettingsService,
        private readonly SetupChecker $setupChecker,
        private readonly InstanceInstallService $instanceInstallService,
        private readonly InstanceJobPayloadBuilder $instanceJobPayloadBuilder,
        private readonly TemplateInstallResolverInterface $templateInstallResolver,
        private readonly PortBlockRepositoryInterface $portBlockRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $messageBus,
        private readonly ResponseEnvelopeFactoryInterface $responseEnvelopeFactory,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/api/customer/instances/{id}/actions', name: 'customer_instance_actions_api', methods: ['POST'])]
    #[Route(path: '/api/v1/customer/instances/{id}/actions', name: 'customer_instance_actions_api_v1', methods: ['POST'])]
    public function createAction(Request $request, int $id): JsonResponse
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);
        $payload = $this->parsePayload($request);

        $jobType = $this->resolveJobType($payload);
        if ($jobType === null) {
            throw new BadRequestHttpException($this->translator->trans('job_invalid_action'));
        }

        if ($instance->getStatus() === InstanceStatus::Suspended
            && in_array($jobType, GameserverRuntimeJobs::REQUIRING_ACTIVE_SERVICE, true)
        ) {
            return $this->responseEnvelopeFactory->error(
                $request,
                $this->translator->trans('customer_instance_suspended', [], 'portal'),
                'INSTANCE_SUSPENDED',
                JsonResponse::HTTP_CONFLICT,
            );
        }

        if ($this->jobRepository->findLatestActiveByTypesAndInstanceId([GameserverGameSwitcher::JOB_TYPE], $id) !== null) {
            return $this->responseEnvelopeFactory->error(
                $request,
                $this->translator->trans('customer_game_switch_busy', [], 'portal'),
                'GAME_SWITCH_BUSY',
                JsonResponse::HTTP_CONFLICT,
            );
        }

        if (!$this->appSettingsService->isGameserverStartStopAllowed() && in_array($jobType, ['instance.start', 'instance.stop', 'instance.restart'], true)) {
            return $this->responseEnvelopeFactory->error(
                $request,
                'Start/stop actions are disabled.',
                'start_stop_disabled',
                JsonResponse::HTTP_FORBIDDEN,
            );
        }

        if (in_array($jobType, ['instance.start', 'instance.stop', 'instance.restart'], true)) {
            $activePowerJob = $this->findActivePowerJob($instance);
            if ($activePowerJob !== null) {
                if ($activePowerJob->getType() === $jobType) {
                    return $this->responseEnvelopeFactory->success(
                        $request,
                        $activePowerJob->getId(),
                        'Power action already in progress.',
                        JsonResponse::HTTP_ACCEPTED,
                    );
                }

                return $this->responseEnvelopeFactory->error(
                    $request,
                    'Another power action is already running.',
                    'power_action_in_progress',
                    JsonResponse::HTTP_CONFLICT,
                    10,
                );
            }
        }

        $blocked = $this->guardSetupRequirements($instance, $jobType);
        if ($blocked !== null) {
            return new JsonResponse([
                'error' => 'Setup requirements missing.',
                'error_code' => 'MISSING_REQUIREMENTS',
                'missing' => $blocked['missing'],
            ], JsonResponse::HTTP_CONFLICT);
        }

        if (in_array($jobType, ['instance.reinstall', 'instance.backup.create', 'instance.backup.restore', 'instance.addon.install', 'instance.addon.remove', 'instance.addon.update'], true)) {
            $blockMessage = $this->diskEnforcementService->guardInstanceAction($instance, new \DateTimeImmutable());
            if ($blockMessage !== null) {
                return $this->responseEnvelopeFactory->error(
                    $request,
                    $blockMessage,
                    'disk_quota_blocked',
                    JsonResponse::HTTP_BAD_REQUEST,
                );
            }
        }

        $extraPayload = JsonArray::orEmpty($payload['payload'] ?? null);
        unset($extraPayload[GameserverDepotCache::PAYLOAD_KEY]);

        if ($jobType === 'sniper.install') {
            $install = $this->instanceInstallService->prepareInstall($instance, $instance->isSharedStorageEnabled());
            if (!$install['ok']) {
                return new JsonResponse([
                    'error' => 'Install prerequisites not met.',
                    'error_code' => $install['error_code'] ?? 'MISSING_REQUIREMENTS',
                    'missing' => $install['missing'] ?? [],
                ], JsonResponse::HTTP_CONFLICT);
            }
            $jobPayload = array_merge($this->buildBasePayload($instance), $install['payload'] ?? []);
        } elseif (in_array($jobType, ['instance.start', 'instance.restart'], true)) {
            $jobPayload = array_merge(
                $extraPayload,
                $this->buildBasePayload($instance),
                $this->instanceJobPayloadBuilder->buildRuntimePayload($instance),
            );
        } elseif ($jobType === 'instance.reinstall') {
            $reinstallOptions = array_intersect_key($extraPayload, ['backup_old' => true, 'backup' => true, 'autostart' => true, 'auto_start' => true]);
            try {
                $installPayload = $this->instanceJobPayloadBuilder->buildSniperInstallPayload($instance, $instance->isSharedStorageEnabled(), allowDepotCache: true);
            } catch (\RuntimeException $exception) {
                if ($exception->getMessage() !== 'GAMESERVER_SHARED_STORAGE_UNAVAILABLE') {
                    throw $exception;
                }

                return $this->responseEnvelopeFactory->error(
                    $request,
                    $this->translator->trans('customer_instance_reinstall_unavailable', domain: 'portal'),
                    'REINSTALL_UNAVAILABLE',
                    JsonResponse::HTTP_CONFLICT,
                );
            }
            unset($installPayload['autostart']);
            $jobPayload = array_merge($reinstallOptions, $this->buildBasePayload($instance), $installPayload);
        } else {
            $jobPayload = array_merge($extraPayload, $this->buildBasePayload($instance));
        }

        $job = new Job($jobType, $jobPayload);
        $this->entityManager->persist($job);
        $this->jobLogger->log($job, 'Job queued.', 0);
        $this->entityManager->flush();

        $this->messageBus->dispatch(new RunInstanceActionMessage($job->getId()));

        return $this->responseEnvelopeFactory->success(
            $request,
            $job->getId(),
            'Job queued.',
            JsonResponse::HTTP_ACCEPTED,
            [
                'job' => $this->normalizeJob($job),
            ],
        );
    }

    #[Route(path: '/api/customer/jobs/{jobId}', name: 'customer_job_api_show', methods: ['GET'])]
    #[Route(path: '/api/v1/customer/jobs/{jobId}', name: 'customer_job_api_show_v1', methods: ['GET'])]
    public function showJob(Request $request, string $jobId): JsonResponse
    {
        $customer = $this->requireCustomer($request);
        $job = $this->findCustomerJob($customer, $jobId);

        return new JsonResponse($this->normalizeJob($job));
    }

    #[Route(path: '/api/customer/jobs/{jobId}/logs', name: 'customer_job_api_logs', methods: ['GET'])]
    #[Route(path: '/api/v1/customer/jobs/{jobId}/logs', name: 'customer_job_api_logs_v1', methods: ['GET'])]
    public function listLogs(Request $request, string $jobId): JsonResponse
    {
        $customer = $this->requireCustomer($request);
        $job = $this->findCustomerJob($customer, $jobId);
        $afterIdParam = $request->query->get('afterId');
        $afterId = is_numeric($afterIdParam) ? (int) $afterIdParam : null;

        $logs = $this->jobLogRepository->findByJobAfterId($job, $afterId);

        return new JsonResponse([
            'logs' => array_map(fn ($log) => [
                'id' => $log->getId(),
                'message' => $this->jobPayloadMasker->maskText($log->getMessage()),
                'progress' => $log->getProgress(),
                'created_at' => $log->getCreatedAt()->format(DATE_ATOM),
            ], $logs),
        ]);
    }

    #[Route(path: '/api/customer/jobs/{jobId}/cancel', name: 'customer_job_api_cancel', methods: ['POST'])]
    #[Route(path: '/api/v1/customer/jobs/{jobId}/cancel', name: 'customer_job_api_cancel_v1', methods: ['POST'])]
    public function cancel(Request $request, string $jobId): JsonResponse
    {
        $customer = $this->requireCustomer($request);
        $job = $this->findCustomerJob($customer, $jobId);

        if ($job->getStatus()->isTerminal()) {
            return new JsonResponse(['error' => 'Job already completed.'], JsonResponse::HTTP_CONFLICT);
        }
        if ($job->getType() === GameserverGameSwitcher::JOB_TYPE) {
            return $this->responseEnvelopeFactory->error(
                $request,
                $this->translator->trans('customer_game_switch_cannot_cancel', [], 'portal'),
                'GAME_SWITCH_CANNOT_CANCEL',
                JsonResponse::HTTP_CONFLICT,
            );
        }

        if (!in_array($job->getStatus(), [
            \App\Module\Core\Domain\Enum\JobStatus::Queued,
            \App\Module\Core\Domain\Enum\JobStatus::Claimed,
            \App\Module\Core\Domain\Enum\JobStatus::Running,
        ], true)) {
            return new JsonResponse(['error' => 'Only queued or running jobs can be cancelled.'], JsonResponse::HTTP_CONFLICT);
        }

        $job->transitionTo(\App\Module\Core\Domain\Enum\JobStatus::Cancelled);
        $job->clearLock();
        $this->jobLogger->log($job, 'Job cancelled.', 100);
        $jobResult = new JobResult($job, JobResultStatus::Cancelled, [
            'message' => 'Job cancelled.',
        ], new DateTimeImmutable());
        $this->entityManager->persist($jobResult);
        $this->entityManager->flush();

        return new JsonResponse($this->normalizeJob($job));
    }

    private function requireCustomer(Request $request): User
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || $actor->getType() !== UserType::Customer) {
            throw new UnauthorizedHttpException('session', $this->translator->trans('error_unauthorized'));
        }

        return $actor;
    }

    private function findCustomerInstance(User $customer, int $id): Instance
    {
        $instance = $this->instanceRepository->find($id);
        if ($instance === null) {
            throw new NotFoundHttpException($this->translator->trans('gs_api_instance_not_found'));
        }

        if ($instance->getCustomer()->getId() !== $customer->getId()) {
            throw new AccessDeniedHttpException($this->translator->trans('error_forbidden'));
        }

        return $instance;
    }

    private function findCustomerJob(User $customer, string $jobId): Job
    {
        $job = $this->jobRepository->find($jobId);
        if ($job === null || $job->getType() === 'sniper.depot.refresh') {
            throw new NotFoundHttpException($this->translator->trans('job_not_found'));
        }

        $payload = $job->getPayload();
        $payloadCustomerId = self::payloadIdentifier($payload['customer_id'] ?? null);
        if ($payloadCustomerId !== null) {
            if ((string) $payloadCustomerId === (string) $customer->getId()) {
                return $job;
            }
        }

        $payloadInstanceId = self::payloadIdentifier($payload['instance_id'] ?? null);
        if ($payloadInstanceId !== null) {
            $instance = $this->instanceRepository->find((int) $payloadInstanceId);
            if ($instance !== null && $instance->getCustomer()->getId() === $customer->getId()) {
                return $job;
            }
        }

        throw new AccessDeniedHttpException($this->translator->trans('error_forbidden'));
    }

    private function findActivePowerJob(Instance $instance): ?Job
    {
        $instanceId = $instance->getId();
        if ($instanceId === null) {
            return null;
        }

        return $this->jobRepository->findLatestActiveByTypesAndInstanceId([
            'instance.start',
            'instance.stop',
            'instance.restart',
        ], $instanceId);
    }

    /**
     * @return array<string, mixed>
     */
    private function parsePayload(Request $request): array
    {
        try {
            $payload = $request->toArray();
        } catch (\JsonException $exception) {
            throw new BadRequestHttpException('Invalid JSON payload.', $exception);
        }

        return \App\Infrastructure\Config\JsonMap::fromValue($payload) ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeJob(Job $job): array
    {
        $result = $job->getResult();
        $publicOutput = $result?->getOutput() ?? [];
        foreach (array_keys($publicOutput) as $key) {
            if (is_string($key) && str_starts_with($key, 'game_depot_')) {
                unset($publicOutput[$key]);
            }
        }

        return [
            'id' => $job->getId(),
            'type' => $job->getType(),
            'status' => $job->getStatus()->value,
            'progress' => $job->getProgress(),
            'created_at' => $job->getCreatedAt()->format(DATE_ATOM),
            'updated_at' => $job->getUpdatedAt()->format(DATE_ATOM),
            'result' => $result ? [
                'status' => $result->getStatus()->value,
                'output' => $this->jobPayloadMasker->maskValue($publicOutput),
                'completed_at' => $result->getCompletedAt()->format(DATE_ATOM),
            ] : null,
        ];
    }

    private function resolveJobType(array $payload): ?string
    {
        $action = trim((string) ($payload['action'] ?? ''));
        $type = trim((string) ($payload['type'] ?? ''));

        if ($type !== '') {
            return $this->isAllowedJobType($type) ? $type : null;
        }

        return match ($action) {
            'start' => 'instance.start',
            'stop' => 'instance.stop',
            'restart' => 'instance.restart',
            'install' => 'sniper.install',
            'reinstall' => 'instance.reinstall',
            default => null,
        };
    }

    private function isAllowedJobType(string $type): bool
    {
        $allowed = [
            'sniper.install',
            'instance.start',
            'instance.stop',
            'instance.restart',
            'instance.reinstall',
            'instance.backup.create',
            'instance.backup.restore',
            'instance.addon.install',
            'instance.addon.remove',
            'instance.addon.update',
        ];

        return in_array($type, $allowed, true);
    }

    /**
     * @return array{missing: array<int, array{key: string, label: string, type: string}>}|null
     */
    private function guardSetupRequirements(Instance $instance, string $jobType): ?array
    {
        $action = match ($jobType) {
            'instance.start' => SetupChecker::ACTION_START,
            'instance.reinstall' => SetupChecker::ACTION_INSTALL,
            'sniper.install' => SetupChecker::ACTION_INSTALL,
            default => null,
        };

        if ($action === null) {
            return null;
        }

        $status = $this->setupChecker->getSetupStatus($instance);
        if ($status['is_ready'] || !in_array($action, $status['blocked_actions'], true)) {
            return null;
        }

        return [
            'missing' => $status['missing'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function buildBasePayload(Instance $instance): array
    {
        $ports = $this->portBlockRepository->findByInstance($instance)?->getPorts();
        $requiredPorts = MinecraftPortPlan::forInstance($instance, $ports === null ? null : count($ports));

        return [
            'instance_id' => (string) ($instance->getId() ?? ''),
            'customer_id' => (string) $instance->getCustomer()->getId(),
            'node_id' => $instance->getNode()->getId(),
            'agent_id' => $instance->getNode()->getId(),
            'cpu_limit' => (string) $instance->getCpuLimit(),
            'ram_limit' => (string) $instance->getRamLimit(),
            'disk_limit' => (string) $instance->getDiskLimit(),
            'base_dir' => $instance->getInstanceBaseDir() ?? $this->appSettingsService->getInstanceBaseDir(),
            'start_params' => $instance->getTemplate()->getStartParams(),
            'required_ports' => implode(',', array_column($requiredPorts, 'name')),
            'port_block_ports' => implode(',', array_slice($ports ?? [], 0, count($requiredPorts))),
            'install_command' => $this->templateInstallResolver->resolveInstallCommand($instance),
        ];
    }

    private static function payloadIdentifier(mixed $value): int|string|null
    {
        return is_int($value) || is_string($value) ? $value : null;
    }
}
