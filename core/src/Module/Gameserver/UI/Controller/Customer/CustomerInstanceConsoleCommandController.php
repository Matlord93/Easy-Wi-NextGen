<?php

declare(strict_types=1);

namespace App\Module\Gameserver\UI\Controller\Customer;

use App\Module\Gameserver\Application\GameserverGameSwitcher;
use App\Infrastructure\Config\JsonMap;

use App\Infrastructure\Http\RequestActor;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Core\UI\Api\ResponseEnvelopeFactory;
use App\Module\Core\UI\Api\ResponseEnvelopeFactoryInterface;
use App\Module\Gameserver\Application\Console\ConsoleAgentGrpcClientInterface;
use App\Module\Gameserver\Application\Console\ConsoleUnavailableException;
use App\Module\Gameserver\Application\Console\ConsoleCommandLimiterInterface;
use App\Module\Gameserver\Application\Console\ConsoleCommandRequest;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\JobRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use App\Module\Core\Attribute\RequiresModule;

#[Route(path: '/instances')]
#[RequiresModule('game')]
final class CustomerInstanceConsoleCommandController
{
    public function __construct(
        private readonly InstanceRepositoryInterface $instanceRepository,
        private readonly JobRepositoryInterface $jobRepository,
        private readonly ResponseEnvelopeFactoryInterface $responseEnvelopeFactory,
        private readonly ConsoleAgentGrpcClientInterface $grpcClient,
        private readonly ConsoleCommandLimiterInterface $consoleLimiter,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly EntityManagerInterface $entityManager,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        #[Autowire('%kernel.secret%')]
        private readonly string $auditHmacKey,
    ) {
    }

    #[Route(path: '/{id}/console/command', name: 'customer_instance_console_command_v2', methods: ['POST'])]
    public function send(Request $request, int $id): JsonResponse
    {
        $actor = $this->requireUser($request);
        $instance = $this->instanceRepository->find($id);
        if ($instance === null) {
            throw new NotFoundHttpException('Instance not found.');
        }
        $isOwner = $instance->getCustomer()->getId() === RequestActor::customerTenant($request)?->getId();
        $isAdmin = $actor->isAdmin();
        if (!$isOwner && !$isAdmin) {
            $this->audit($actor, 'command_blocked', $id, null, 'forbidden');
            return $this->responseEnvelopeFactory->error($request, 'Forbidden', 'FORBIDDEN', JsonResponse::HTTP_FORBIDDEN);
        }

        $runtimeStatus = strtolower((string) ($instance->getQueryStatusCache()['status'] ?? ''));
        if ($instance->getStatus() !== InstanceStatus::Running && $runtimeStatus !== 'online') {
            $this->audit($actor, 'command_blocked', $id, null, 'instance_not_running');
            return $this->responseEnvelopeFactory->error($request, 'Instance is not running.', 'INSTANCE_OFFLINE', JsonResponse::HTTP_CONFLICT);
        }

        $blockingJob = $this->findBlockingLifecycleJob(($instance->getId() ?? 0));
        if ($blockingJob instanceof Job) {
            $this->audit($actor, 'command_blocked', $id, null, 'lifecycle_blocked');
            return $this->responseEnvelopeFactory->error(
                $request,
                'Console command blocked while lifecycle operation is active.',
                'LIFECYCLE_CONFLICT',
                JsonResponse::HTTP_CONFLICT,
                null,
                ['job_id' => $blockingJob->getId(), 'job_type' => $blockingJob->getType()],
            );
        }

        $body = JsonMap::decode($request->getContent()) ?? [];
        $command = $this->normalizeCommand((string) ($body['command'] ?? ''));
        if ($command === '' || strlen($command) > 1024) {
            $this->audit($actor, 'command_blocked', $id, $command, 'invalid_length');
            return $this->responseEnvelopeFactory->error($request, 'Invalid command length.', 'INVALID_INPUT', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->requiresCsrf($request) && !$this->isCsrfValid($request, $id, (string) ($body['csrf_token'] ?? ''))) {
            $this->audit($actor, 'command_blocked', $id, $command, 'csrf_invalid');
            return $this->responseEnvelopeFactory->error($request, 'Invalid CSRF token.', 'CSRF_INVALID', JsonResponse::HTTP_FORBIDDEN);
        }

        $limiterKey = sprintf('console:%d:%d', $actor->getId() ?? 0, $id);
        if (!$this->consoleLimiter->consume($limiterKey) || !$this->consoleLimiter->consume(sprintf('console_instance:%d', $id))) {
            $this->audit($actor, 'command_blocked', $id, $command, 'rate_limited');
            return $this->responseEnvelopeFactory->error($request, 'Rate limit exceeded.', 'RATE_LIMITED', JsonResponse::HTTP_TOO_MANY_REQUESTS);
        }

        $idempotency = trim((string) ($body['idempotency_key'] ?? ''));
        if ($idempotency === '') {
            $idempotency = bin2hex(random_bytes(16));
        }

        try {
            $result = $this->grpcClient->sendCommand(new ConsoleCommandRequest($id, $command, $idempotency, (int) floor(microtime(true) * 1000.0), (string) ($actor->getId() ?? '0')));
        } catch (ConsoleUnavailableException $e) {
            // The agent is reachable but the console socket is definitively missing
            // (game server not running via agent wrapper). Return an actionable error
            // instead of queuing a fallback job that would also fail.
            $this->audit($actor, 'command_blocked', $id, $command, 'console_unavailable');
            $this->entityManager->flush();

            return $this->responseEnvelopeFactory->error(
                $request,
                $e->getMessage(),
                $e->agentErrorCode,
                JsonResponse::HTTP_CONFLICT,
            );
        } catch (\Throwable $e) {
            // Agent temporarily unreachable – queue for later delivery.
            $job = $this->queueConsoleFallbackJob($instance, $actor, $command, $idempotency);
            $this->audit($actor, 'command_sent', $id, $command, 'queued_fallback');
            $this->entityManager->flush();

            return new JsonResponse([
                'status' => 'queued',
                'message' => 'Command queued (fallback).',
                'request_id' => ($request->headers->get('X-Request-ID') ?? ''),
                'accepted' => true,
                'applied' => false,
                'duplicate' => false,
                'seq' => null,
                'idempotency_key' => $idempotency,
                'fallback' => true,
                'job_id' => $job->getId(),
            ], JsonResponse::HTTP_ACCEPTED);
        }

        $this->audit($actor, 'command_sent', $id, $command, 'ok');
        $this->entityManager->flush();

        return new JsonResponse([
            'status' => 'queued',
            'message' => 'Command sent.',
            'request_id' => ($request->headers->get('X-Request-ID') ?? ''),
            'accepted' => true,
            'applied' => $result->applied,
            'duplicate' => $result->duplicate,
            'seq' => $result->seq,
            'idempotency_key' => $idempotency,
        ], JsonResponse::HTTP_ACCEPTED);
    }

    private function requireUser(Request $request): User
    {
        $user = RequestActor::user($request);
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Authentication required.');
        }

        return $user;
    }

    private function normalizeCommand(string $command): string
    {
        $command = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $command) ?? '';
        $command = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $command);
        $command = preg_replace('/\s+/u', ' ', $command) ?? '';

        return trim($command);
    }

    private function requiresCsrf(Request $request): bool
    {
        if (str_starts_with(strtolower($request->headers->get('Authorization', '')), 'bearer ')) {
            return false;
        }

        return $request->cookies->count() > 0;
    }

    private function isCsrfValid(Request $request, int $instanceId, string $fallbackBodyToken): bool
    {
        $token = trim(($request->headers->get('X-CSRF-Token') ?? $fallbackBodyToken));
        if ($token === '') {
            return false;
        }

        return $this->csrfTokenManager->isTokenValid(new CsrfToken('instance_console_' . $instanceId, $token));
    }

    private function audit(User $actor, string $result, int $instanceId, ?string $command, string $reason): void
    {
        $command = $command ?? '';
        $hash = hash_hmac('sha256', $command, $this->auditHmacKey);
        $this->auditLogger->log($actor, 'instance.console.'.$result, [
            'instance_id' => $instanceId,
            'result' => $result,
            'reason' => $reason,
            'command_hash' => $hash,
            'command_length' => strlen($command),
        ]);
    }

    private function findBlockingLifecycleJob(int $instanceId): ?Job
    {
        if ($instanceId <= 0) {
            return null;
        }

        return $this->jobRepository->findLatestActiveByTypesAndInstanceId([
            'instance.start',
            'instance.stop',
            'instance.restart',
            GameserverGameSwitcher::JOB_TYPE,
            'instance.reinstall',
            'instance.backup.create',
            'instance.backup.restore',
            'instance.config.apply',
            'instance.settings.update',
            'instance.addon.install',
            'instance.addon.update',
            'instance.addon.remove',
        ], $instanceId);
    }

    private function queueConsoleFallbackJob(\App\Module\Core\Domain\Entity\Instance $instance, User $actor, string $command, string $idempotency): Job
    {
        $job = new Job('instance.console.command', [
            'instance_id' => (string) ($instance->getId() ?? 0),
            'customer_id' => (string) (($actor->isCustomerSubaccount() ? $instance->getCustomer() : $actor)->getId() ?? 0),
            'node_id' => $instance->getNode()->getId(),
            'agent_id' => $instance->getNode()->getId(),
            'command' => $command,
            'idempotency_key' => $idempotency,
        ]);
        $this->entityManager->persist($job);

        return $job;
    }
}
