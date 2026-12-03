<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\UI\Controller\Api;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Infrastructure\Http\ApiReadPage;
use App\Infrastructure\Http\RequestActor;
use App\Infrastructure\Config\JsonArray;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\DatabaseNamingPolicyInterface;
use App\Module\Core\Application\DatabaseProvisioningServiceInterface;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Application\JobPayloadMasker;
use App\Module\Core\Domain\Entity\Database;
use App\Module\Core\Domain\Entity\DatabaseNode;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\JobResult;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\EngineType;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Core\UI\Api\ResponseEnvelopeFactory;
use App\Module\Core\UI\Api\ResponseEnvelopeFactoryInterface;
use App\Repository\DatabaseNodeRepositoryInterface;
use App\Repository\DatabaseRepositoryInterface;
use App\Repository\JobRepositoryInterface;
use App\Repository\UserRepositoryInterface;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class DatabaseApiController
{
    public function __construct(
        private readonly DatabaseRepositoryInterface $databaseRepository,
        private readonly DatabaseNodeRepositoryInterface $databaseNodeRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly JobRepositoryInterface $jobRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly DatabaseProvisioningServiceInterface $provisioningService,
        private readonly DatabaseNamingPolicyInterface $namingPolicy,
        private readonly ResponseEnvelopeFactoryInterface $responseEnvelopeFactory,
        private readonly EncryptionServiceInterface $encryptionService,
        private readonly JobPayloadMasker $jobPayloadMasker,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/api/databases', name: 'databases_list', methods: ['GET'])]
    #[Route(path: '/api/v1/customer/databases', name: 'databases_list_v1', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $actor = $this->requireUser($request);
        $page = ApiReadPage::forToken($request);
        if ($page !== null) {
            if (!$actor->isCustomer() || !$actor->isCustomerAccessEnabled()) {
                return new JsonResponse(['error' => $this->translator->trans('error_forbidden')], JsonResponse::HTTP_FORBIDDEN);
            }
            $databases = $this->databaseRepository->findBy(
                ['customer' => $actor],
                ['id' => 'DESC'],
                $page->limit + 1,
                $page->offset,
            );

            return new JsonResponse([
                'databases' => array_map(static fn (Database $database): array => [
                    'id' => EntityIdentifier::require($database->getId()),
                    'engine' => $database->getEngine(),
                    'name' => $database->getName(),
                    'status' => $database->getStatus(),
                    'rotated_at' => $database->getRotatedAt()?->format(DATE_RFC3339),
                    'updated_at' => $database->getUpdatedAt()->format(DATE_RFC3339),
                ], array_slice($databases, 0, $page->limit)),
                'next_offset' => $page->nextOffset(count($databases)),
            ]);
        }

        $databases = $actor->isAdmin()
            ? $this->databaseRepository->findBy([], ['updatedAt' => 'DESC'], 200)
            : $this->databaseRepository->findByCustomer($actor, 200);

        return new JsonResponse([
            'databases' => array_map(fn (Database $database) => $this->normalizeDatabase($database), $databases),
        ]);
    }

    #[Route(path: '/api/databases', name: 'databases_create', methods: ['POST'])]
    #[Route(path: '/api/v1/customer/databases', name: 'databases_create_v1', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $actor = $this->requireUser($request);

        try {
            $payload = $request->toArray();
        } catch (\JsonException) {
            return $this->responseEnvelopeFactory->error($request, $this->translator->trans('error_invalid_json_payload'), 'invalid_payload', JsonResponse::HTTP_BAD_REQUEST);
        }

        $validated = $this->validateCreatePayload($request, $actor, $payload);
        if ($validated['error'] instanceof JsonResponse) {
            return $validated['error'];
        }

        if ($validated['customer'] === null || $validated['node'] === null) {
            throw new \LogicException('Successful database validation requires customer and node.');
        }

        $customer = $validated['customer'];
        $node = $validated['node'];
        $name = $validated['name'];
        $username = $validated['username'];

        $active = $this->jobRepository->findActiveByTypeAndPayloadField('database.create', 'customer_id', (string) $customer->getId());
        if ($active !== null && (string) ($active->getPayload()['database'] ?? '') === $name) {
            return $this->responseEnvelopeFactory->success(
                $request,
                $active->getId(),
                'Create operation already running.',
                JsonResponse::HTTP_ACCEPTED,
                ['status' => 'running', 'error_code' => 'db_action_in_progress', 'retry_after' => 10],
            );
        }

        $existing = $this->databaseRepository->findOneByCustomerAndName($customer, $node->getEngine(), $name);
        if ($existing instanceof Database) {
            return $this->responseEnvelopeFactory->success($request, 'existing-'.EntityIdentifier::require($existing->getId()), 'Database already exists.', JsonResponse::HTTP_OK, [
                'status' => 'succeeded',
                'details' => ['database' => $this->normalizeDatabase($existing)],
            ]);
        }

        $database = new Database(
            $customer,
            strtolower($node->getEngine()),
            $node->getHost(),
            $node->getPort(),
            $name,
            $username,
            null,
            $node,
        );
        $database->setStatus('pending');
        $database->setLastError(null, null);
        $database->setEncryptedPassword(null);
        $this->entityManager->persist($database);
        $this->entityManager->flush();

        $job = $this->provisioningService->buildCreateJobs($database, $node->getAgent()->getId())[0];
        $this->entityManager->persist($job);
        $this->auditLogger->log($actor, 'database.created', [
            'database_id' => $database->getId(),
            'customer_id' => $customer->getId(),
            'name' => $database->getName(),
            'username' => $database->getUsername(),
            'job_id' => $job->getId(),
        ]);
        $this->entityManager->flush();

        return $this->responseEnvelopeFactory->success($request, $job->getId(), 'Database creation queued.', JsonResponse::HTTP_ACCEPTED, [
            'details' => ['database' => $this->normalizeDatabase($database)],
        ]);
    }

    #[Route(path: '/api/databases/{id}/password', name: 'databases_password_reset', methods: ['PATCH'])]
    #[Route(path: '/api/v1/customer/databases/{id}/password', name: 'databases_password_reset_v1', methods: ['PATCH'])]
    public function resetPassword(Request $request, int $id): JsonResponse
    {
        $actor = $this->requireUser($request);
        $database = $this->databaseRepository->find($id);
        if (!$database instanceof Database || !$this->canAccessDatabase($actor, $database)) {
            return $this->responseEnvelopeFactory->error($request, $this->translator->trans('database_not_found_message'), 'database_not_found', JsonResponse::HTTP_NOT_FOUND);
        }

        if (!$this->isNodeEligible($database->getNode())) {
            return $this->responseEnvelopeFactory->error($request, 'Database node is disabled.', 'database_node_disabled', JsonResponse::HTTP_CONFLICT);
        }

        $active = $this->findActiveDatabaseActionJob((string) $id);
        if ($active !== null) {
            if ($active->getType() === 'database.rotate_password') {
                return $this->responseEnvelopeFactory->success(
                    $request,
                    $active->getId(),
                    'Password rotation already running.',
                    JsonResponse::HTTP_ACCEPTED,
                    ['status' => 'running', 'error_code' => 'db_action_in_progress', 'retry_after' => 10],
                );
            }

            return $this->responseEnvelopeFactory->error($request, 'Another database action is already running.', 'db_action_in_progress', JsonResponse::HTTP_CONFLICT, 10, ['job_id' => $active->getId()]);
        }

        $database->setStatus('rotation_pending');
        $database->setLastError(null, null);

        $job = $this->provisioningService->buildPasswordRotateJob($database, $database->getNode()?->getAgent()->getId() ?? '');
        $this->entityManager->persist($job);
        $this->entityManager->flush();

        return $this->responseEnvelopeFactory->success($request, $job->getId(), 'Password rotation queued.', JsonResponse::HTTP_ACCEPTED);
    }

    #[Route(path: '/api/databases/{id}', name: 'databases_delete', methods: ['DELETE'])]
    #[Route(path: '/api/v1/customer/databases/{id}', name: 'databases_delete_v1', methods: ['DELETE'])]
    public function delete(Request $request, int $id): JsonResponse
    {
        $actor = $this->requireUser($request);
        $database = $this->databaseRepository->find($id);
        if (!$database instanceof Database || !$this->canAccessDatabase($actor, $database)) {
            return $this->responseEnvelopeFactory->error($request, $this->translator->trans('database_not_found_message'), 'database_not_found', JsonResponse::HTTP_NOT_FOUND);
        }

        $active = $this->findActiveDatabaseActionJob((string) $id);
        if ($active !== null) {
            if ($active->getType() === 'database.delete') {
                return $this->responseEnvelopeFactory->success(
                    $request,
                    $active->getId(),
                    'Delete operation already running.',
                    JsonResponse::HTTP_ACCEPTED,
                    ['status' => 'running', 'error_code' => 'db_action_in_progress', 'retry_after' => 10],
                );
            }

            return $this->responseEnvelopeFactory->error($request, 'Another database action is already running.', 'db_action_in_progress', JsonResponse::HTTP_CONFLICT, 10, ['job_id' => $active->getId()]);
        }

        if ($this->isSystemDatabase($database->getName())) {
            return $this->responseEnvelopeFactory->error($request, $this->translator->trans('customer_databases_delete_system_forbidden'), 'database_system_forbidden', JsonResponse::HTTP_FORBIDDEN);
        }

        $database->setStatus('delete_pending');
        $database->setLastError(null, null);

        $job = $this->provisioningService->buildDeleteJob($database, $database->getNode()?->getAgent()->getId() ?? '');
        $this->entityManager->persist($job);
        $this->entityManager->flush();

        return $this->responseEnvelopeFactory->success($request, $job->getId(), 'Database deletion queued.', JsonResponse::HTTP_ACCEPTED);
    }

    #[Route(path: '/api/v1/customer/databases/{id}/jobs/{jobId}/credential', name: 'databases_job_credential_v1', methods: ['GET'])]
    public function consumeCredential(Request $request, int $id, string $jobId): JsonResponse
    {
        $actor = $this->requireUser($request);

        try {
            $credential = $this->entityManager->getConnection()->transactional(function () use ($actor, $id, $jobId): string {
                $database = $this->entityManager->find(Database::class, $id, LockMode::PESSIMISTIC_WRITE);
                if (!$database instanceof Database || !$this->canAccessDatabase($actor, $database)) {
                    throw new \RuntimeException('database_not_found');
                }
                if ($this->isSystemDatabase($database->getName())) {
                    throw new \RuntimeException('database_system_forbidden');
                }

                $job = $this->jobRepository->find($jobId);
                if (!$job instanceof Job || !in_array($job->getType(), ['database.create', 'database.rotate_password'], true)) {
                    throw new \RuntimeException('job_not_found');
                }
                if ((string) ($job->getPayload()['database_id'] ?? '') !== (string) $id) {
                    throw new \RuntimeException('job_not_found');
                }

                $result = $job->getResult();
                if (!$result instanceof JobResult || $result->getStatus()->value !== 'succeeded') {
                    throw new \RuntimeException('credential_not_ready');
                }
                if ($job->getType() === 'database.rotate_password' && $database->getStatus() !== 'rotation_succeeded') {
                    throw new \RuntimeException('credential_not_ready');
                }

                $encrypted = $database->getEncryptedOneTimeCredential();
                if (!is_array($encrypted)) {
                    throw new \RuntimeException('db_credential_already_consumed');
                }

                $credential = trim($this->encryptionService->decrypt($encrypted));
                if ($credential === '') {
                    throw new \RuntimeException('db_credential_already_consumed');
                }

                $database->setEncryptedOneTimeCredential(null);
                $this->entityManager->flush();

                return $credential;
            });
        } catch (\RuntimeException $exception) {
            return match ($exception->getMessage()) {
                'database_not_found' => $this->responseEnvelopeFactory->error($request, $this->translator->trans('database_not_found_message'), 'database_not_found', JsonResponse::HTTP_NOT_FOUND),
                'job_not_found' => $this->responseEnvelopeFactory->error($request, $this->translator->trans('job_not_found'), 'job_not_found', JsonResponse::HTTP_NOT_FOUND),
                'database_system_forbidden' => $this->responseEnvelopeFactory->error($request, $this->translator->trans('customer_databases_delete_system_forbidden'), 'database_system_forbidden', JsonResponse::HTTP_FORBIDDEN),
                'credential_not_ready' => $this->responseEnvelopeFactory->error($request, 'Credential is not available yet.', 'credential_not_ready', JsonResponse::HTTP_CONFLICT, 5),
                default => $this->responseEnvelopeFactory->error($request, 'Credential already consumed.', 'db_credential_already_consumed', JsonResponse::HTTP_GONE),
            };
        }

        return $this->responseEnvelopeFactory->success($request, $jobId, 'Credential delivered (one-time).', JsonResponse::HTTP_OK, [
            'status' => 'succeeded',
            'details' => ['password' => $credential],
        ]);
    }

    #[Route(path: '/api/v1/customer/databases/{id}/jobs', name: 'databases_jobs_list_v1', methods: ['GET'])]
    public function listJobs(Request $request, int $id): JsonResponse
    {
        $actor = $this->requireUser($request);
        $database = $this->databaseRepository->find($id);
        if (!$database instanceof Database || !$this->canAccessDatabase($actor, $database)) {
            return $this->responseEnvelopeFactory->error($request, $this->translator->trans('database_not_found_message'), 'database_not_found', JsonResponse::HTTP_NOT_FOUND);
        }
        if ($this->isSystemDatabase($database->getName())) {
            return $this->responseEnvelopeFactory->error($request, $this->translator->trans('customer_databases_delete_system_forbidden'), 'database_system_forbidden', JsonResponse::HTTP_FORBIDDEN);
        }

        $jobs = $this->jobRepository->findBy([], ['createdAt' => 'DESC'], 500);
        $databaseJobs = array_values(array_filter($jobs, static fn (Job $job): bool => (string) ($job->getPayload()['database_id'] ?? '') === (string) $id));

        return new JsonResponse([
            'jobs' => array_map(fn (Job $job): array => $this->normalizeDatabaseJob($job), $databaseJobs),
        ]);
    }

    private function requireUser(Request $request): User
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User) {
            throw new \Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException('session', $this->translator->trans('error_unauthorized'));
        }

        return $actor;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{customer:?User,node:?DatabaseNode,name:string,username:string,error:?JsonResponse}
     */
    private function validateCreatePayload(Request $request, User $actor, array $payload): array
    {
        $nodeId = $payload['node_id'] ?? null;
        $name = trim((string) ($payload['name'] ?? ''));

        if (!is_numeric($nodeId)) {
            return ['customer' => null, 'node' => null, 'name' => '', 'username' => '', 'error' => $this->responseEnvelopeFactory->error($request, 'Node ID must be numeric.', 'database_node_invalid', JsonResponse::HTTP_BAD_REQUEST)];
        }

        $node = $this->databaseNodeRepository->find((int) $nodeId);
        if (!$node instanceof DatabaseNode) {
            return ['customer' => null, 'node' => null, 'name' => '', 'username' => '', 'error' => $this->responseEnvelopeFactory->error($request, 'Database node not found.', 'database_node_not_found', JsonResponse::HTTP_NOT_FOUND)];
        }
        if (!$node->isActive()) {
            return ['customer' => null, 'node' => null, 'name' => '', 'username' => '', 'error' => $this->responseEnvelopeFactory->error($request, 'Database node is disabled.', 'database_node_disabled', JsonResponse::HTTP_CONFLICT)];
        }

        $engine = strtolower($node->getEngine());
        if (!in_array($engine, EngineType::values(), true)) {
            return ['customer' => null, 'node' => null, 'name' => '', 'username' => '', 'error' => $this->responseEnvelopeFactory->error($request, 'Only MySQL/MariaDB/PostgreSQL nodes are allowed.', 'database_engine_unsupported', JsonResponse::HTTP_BAD_REQUEST)];
        }

        if ($name === '') {
            return ['customer' => null, 'node' => null, 'name' => '', 'username' => '', 'error' => $this->responseEnvelopeFactory->error($request, $this->translator->trans('gs_api_missing_required_fields'), 'validation_failed', JsonResponse::HTTP_BAD_REQUEST)];
        }

        $nameErrors = $this->namingPolicy->validateDatabaseName($name);
        if ($nameErrors !== []) {
            return ['customer' => null, 'node' => null, 'name' => '', 'username' => '', 'error' => $this->responseEnvelopeFactory->error($request, $nameErrors[0], 'db_name_invalid', JsonResponse::HTTP_BAD_REQUEST)];
        }

        $customer = $actor;
        if ($actor->isAdmin()) {
            $customer = $this->userRepository->find((int) ($payload['customer_id'] ?? 0));
        }
        if (!$customer instanceof User || $customer->getType() !== UserType::Customer || $customer->getId() === null) {
            return ['customer' => null, 'node' => null, 'name' => '', 'username' => '', 'error' => $this->responseEnvelopeFactory->error($request, $this->translator->trans('error_customer_not_found'), 'customer_not_found', JsonResponse::HTTP_NOT_FOUND)];
        }

        $scopedName = $this->namingPolicy->buildCustomerScopedName(EntityIdentifier::require($customer->getId()), $name);
        $scopedErrors = $this->namingPolicy->validateDatabaseName($scopedName);
        if ($scopedErrors !== []) {
            return ['customer' => null, 'node' => null, 'name' => '', 'username' => '', 'error' => $this->responseEnvelopeFactory->error($request, $scopedErrors[0], 'db_name_invalid', JsonResponse::HTTP_BAD_REQUEST)];
        }

        if ($this->databaseRepository->findOneByCustomerAndName($customer, $engine, $scopedName) instanceof Database) {
            return ['customer' => null, 'node' => null, 'name' => '', 'username' => '', 'error' => $this->responseEnvelopeFactory->error($request, 'Database name already exists.', 'db_name_conflict', JsonResponse::HTTP_CONFLICT)];
        }
        if ($this->databaseRepository->findOneByCustomerAndUsername($customer, $engine, $scopedName) instanceof Database) {
            return ['customer' => null, 'node' => null, 'name' => '', 'username' => '', 'error' => $this->responseEnvelopeFactory->error($request, 'Database username already exists.', 'db_user_conflict', JsonResponse::HTTP_CONFLICT)];
        }

        return ['customer' => $customer, 'node' => $node, 'name' => $scopedName, 'username' => $scopedName, 'error' => null];
    }

    private function isNodeEligible(?DatabaseNode $node): bool
    {
        if (!$node instanceof DatabaseNode || !$node->isActive()) {
            return false;
        }

        return in_array(strtolower($node->getEngine()), EngineType::values(), true);
    }

    private function canAccessDatabase(User $actor, Database $database): bool
    {
        if ($actor->isAdmin()) {
            return true;
        }

        return $database->getCustomer() === $actor
            || ($actor->getId() !== null && $database->getCustomer()->getId() === $actor->getId());
    }


    private function isSystemDatabase(string $name): bool
    {
        return in_array(strtolower(trim($name)), ['mysql', 'information_schema', 'performance_schema', 'sys'], true);
    }

    private function findActiveDatabaseActionJob(string $databaseId): ?Job
    {
        foreach (['database.rotate_password', 'database.delete'] as $type) {
            $active = $this->jobRepository->findActiveByTypeAndPayloadField($type, 'database_id', $databaseId);
            if ($active !== null) {
                return $active;
            }
        }

        return null;
    }

    /**
     * @return array{id: int|null, engine: string, host: string, port: int, name: string, username: string,
     * status: string, last_error_code: null|string, last_error_message: null|string, rotated_at:
     * null|string, customer_id: int|null, node: array{id: int|null, name: null|string}|null, updated_at:
     * string}
     */
    private function normalizeDatabase(Database $database): array
    {
        return [
            'id' => $database->getId(),
            'engine' => $database->getEngine(),
            'host' => $database->getHost(),
            'port' => $database->getPort(),
            'name' => $database->getName(),
            'username' => $database->getUsername(),
            'status' => $database->getStatus(),
            'last_error_code' => $database->getLastErrorCode(),
            'last_error_message' => $database->getLastErrorMessage(),
            'rotated_at' => $database->getRotatedAt()?->format(DATE_RFC3339),
            'customer_id' => $database->getCustomer()->getId(),
            'node' => $database->getNode() === null ? null : [
                'id' => $database->getNode()?->getId(),
                'name' => $database->getNode()?->getName(),
            ],
            'updated_at' => $database->getUpdatedAt()->format(DATE_RFC3339),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function normalizeDatabaseJob(Job $job): array
    {
        $result = $job->getResult();

        return [
            'id' => $job->getId(),
            'action' => $job->getType(),
            'status' => $job->getStatus()->value,
            'created_at' => $job->getCreatedAt()->format(DATE_RFC3339),
            'updated_at' => $job->getUpdatedAt()->format(DATE_RFC3339),
            'error_code' => $job->getLastErrorCode(),
            'error_message' => $job->getLastError(),
            'payload' => JsonArray::orEmpty($this->jobPayloadMasker->maskValue($job->getPayload())),
            'result' => $result instanceof JobResult ? JsonArray::orEmpty($this->jobPayloadMasker->maskValue($result->getOutput())) : null,
        ];
    }
}
