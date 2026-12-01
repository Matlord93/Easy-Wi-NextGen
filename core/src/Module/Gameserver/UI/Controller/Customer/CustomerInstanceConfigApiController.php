<?php

declare(strict_types=1);

namespace App\Module\Gameserver\UI\Controller\Customer;

use App\Module\Gameserver\Application\GameserverGameSwitcher;
use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Config\ScalarValue;
use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\ConfigSchema\ConfigSchemaService;
use App\Module\Core\Domain\Entity\ConfigSchema;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Core\UI\Api\ResponseEnvelopeFactory;
use App\Module\Core\UI\Api\ResponseEnvelopeFactoryInterface;
use App\Module\Gameserver\Application\ConfigTemplateRegistry;
use App\Module\Gameserver\Application\InstanceAddonResolver;
use App\Module\Gameserver\Application\InstanceConfigPathResolver;
use App\Module\Gameserver\Application\InstanceSlotService;
use App\Module\Gameserver\Infrastructure\Repository\GameProfileRepository;
use App\Repository\ConfigSchemaRepository;
use App\Repository\GameDefinitionRepository;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\JobRepositoryInterface;
use App\Module\Ports\Infrastructure\Repository\PortBlockRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use App\Module\Core\Attribute\RequiresModule;

#[RequiresModule('game')]
final class CustomerInstanceConfigApiController
{
    private const LINE_FEED = "\n";
    private const CARRIAGE_RETURN = "\r";

    public function __construct(
        private readonly InstanceRepositoryInterface $instanceRepository,
        private readonly GameDefinitionRepository $gameDefinitionRepository,
        private readonly ConfigSchemaRepository $configSchemaRepository,
        private readonly GameProfileRepository $gameProfileRepository,
        private readonly ConfigSchemaService $configSchemaService,
        private readonly JobRepositoryInterface $jobRepository,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly InstanceSlotService $instanceSlotService,
        private readonly InstanceAddonResolver $instanceAddonResolver,
        private readonly ConfigTemplateRegistry $configTemplateRegistry,
        private readonly InstanceConfigPathResolver $instanceConfigPathResolver,
        private readonly PortBlockRepositoryInterface $portBlockRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ResponseEnvelopeFactoryInterface $responseEnvelopeFactory,
    ) {
    }

    #[Route(path: '/api/instances/{id}/configs/templates', name: 'customer_instance_config_templates_list', methods: ['GET'])]
    public function listTemplates(Request $request, int $id): JsonResponse
    {
        try {
            $customer = $this->requireCustomer($request);
            $instance = $this->findCustomerInstance($customer, $id);
        } catch (\Throwable $e) {
            return $this->envelopeError($request, 'FORBIDDEN', $e->getMessage() !== '' ? $e->getMessage() : 'Forbidden', JsonResponse::HTTP_FORBIDDEN);
        }

        $targets = [];
        foreach ($this->configTemplateRegistry->listTargetsForInstance($instance) as $target) {
            $resolved = null;
            $exists = false;
            $size = null;
            if (($target['relative_path'] ?? '') !== '') {
                try {
                    $resolved = $this->instanceConfigPathResolver->resolve($instance, (string) $target['relative_path']);
                    $info = $this->instanceConfigPathResolver->stat($instance, (string) $target['relative_path']);
                    $exists = $info['exists'];
                    $size = $info['size'];
                } catch (\Throwable) {
                    $resolved = null;
                }
            }

            $targets[] = [
                'id' => $target['id'],
                'display_name' => $target['display_name'],
                'description' => $target['description'],
                'engine_family' => $target['engine_family'],
                'platform' => $target['platform'],
                'relative_path' => $target['relative_path'],
                'apply_mode' => $target['apply_mode'],
                'restart_hint' => $target['restart_hint'],
                'capabilities' => $target['capabilities'],
                'unsupported_reason' => $target['unsupported_reason'],
                'resolved' => $resolved,
                'exists' => $exists,
                'size' => $size,
            ];
        }

        return $this->envelopeOk($request, [
            'targets' => $targets,
            'addons' => $this->instanceAddonResolver->resolve($instance, checkUpdates: false),
        ]);
    }

    #[Route(path: '/api/instances/{id}/configs/templates/{targetId}', name: 'customer_instance_config_templates_show', methods: ['GET'])]
    public function showTemplate(Request $request, int $id, string $targetId): JsonResponse
    {
        try {
            $customer = $this->requireCustomer($request);
            $instance = $this->findCustomerInstance($customer, $id);
            $target = $this->findConfigTarget($instance, $targetId);
            if (($target['unsupported_reason'] ?? null) !== null) {
                return $this->envelopeError($request, 'UNSUPPORTED_CONFIG_TARGET', (string) $target['unsupported_reason'], JsonResponse::HTTP_CONFLICT);
            }

            $resolved = $this->instanceConfigPathResolver->resolve($instance, (string) $target['relative_path']);
            $content = '';
            $localFile = $this->instanceConfigPathResolver->resolveLocalFile($instance, (string) $target['relative_path']);
            if ($localFile !== null) {
                $content = (new \Symfony\Component\Filesystem\Filesystem())->readFile($localFile);
            }

            return $this->envelopeOk($request, [
                'target' => $target,
                'resolved' => $resolved,
                'content' => $content,
            ]);
        } catch (\RuntimeException $e) {
            return $this->envelopeError($request, $e->getMessage(), 'Cannot resolve config target.', JsonResponse::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            return $this->envelopeError($request, 'INTERNAL_ERROR', $e->getMessage(), JsonResponse::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route(path: '/api/instances/{id}/configs/templates/{targetId}/create', name: 'customer_instance_config_templates_create', methods: ['POST'])]
    public function createTemplate(Request $request, int $id, string $targetId): JsonResponse
    {
        $payload = $this->parsePayload($request);

        return $this->applyTemplateInternal($request, $id, $targetId, $payload, true);
    }

    #[Route(path: '/api/instances/{id}/configs/templates/{targetId}', name: 'customer_instance_config_templates_save', methods: ['PUT'])]
    public function saveTemplate(Request $request, int $id, string $targetId): JsonResponse
    {
        $payload = $this->parsePayload($request);

        return $this->applyTemplateInternal($request, $id, $targetId, $payload, false);
    }

    #[Route(path: '/api/instances/{id}/configs/health', name: 'customer_instance_config_templates_health', methods: ['GET'])]
    public function configHealth(Request $request, int $id): JsonResponse
    {
        try {
            $customer = $this->requireCustomer($request);
            $instance = $this->findCustomerInstance($customer, $id);
            $root = $this->instanceConfigPathResolver->resolve($instance, 'config-health-check.txt')['root'];
        } catch (\Throwable $e) {
            return $this->envelopeError($request, 'ROOT_INVALID', $e->getMessage(), JsonResponse::HTTP_BAD_REQUEST);
        }

        return $this->envelopeOk($request, [
            'agent_reachable' => true,
            'resolved_root' => $root,
            'supported_apply_modes' => ['merge_kv', 'properties', 'render_text'],
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function applyTemplateInternal(Request $request, int $id, string $targetId, array $payload, bool $create): JsonResponse
    {
        try {
            $customer = $this->requireCustomer($request);
            $instance = $this->findCustomerInstance($customer, $id);
            if ($this->isGameSwitchActive($id)) {
                return $this->envelopeError($request, 'GAME_SWITCH_BUSY', 'Configuration is locked while the game changes.', JsonResponse::HTTP_CONFLICT);
            }

            $target = $this->findConfigTarget($instance, $targetId);

            if (($target['unsupported_reason'] ?? null) !== null) {
                return $this->envelopeError($request, 'UNSUPPORTED_CONFIG_TARGET', (string) $target['unsupported_reason'], JsonResponse::HTTP_CONFLICT);
            }

            $localFile = $this->instanceConfigPathResolver->resolveLocalFile($instance, (string) $target['relative_path']);
            if (!$create && $localFile === null) {
                return $this->envelopeError($request, 'INVALID_INPUT', 'Config file does not exist. Use create first.', JsonResponse::HTTP_CONFLICT);
            }

            $existingContent = $localFile !== null ? (new \Symfony\Component\Filesystem\Filesystem())->readFile($localFile) : '';
            $variables = $this->buildConfigVariables($instance, JsonMap::fromValue($payload['values'] ?? null) ?? []);
            $content = $this->renderTemplateContent($target, $payload, $existingContent, $variables);
            if (strlen($content) > 256 * 1024) {
                return $this->envelopeError($request, 'TOO_LARGE', 'Config content exceeds 256KB limit.', JsonResponse::HTTP_BAD_REQUEST);
            }
            if ($this->containsDisallowedControlBytes($content)) {
                return $this->envelopeError($request, 'BINARY_NOT_ALLOWED', 'Binary payload is not allowed.', JsonResponse::HTTP_BAD_REQUEST);
            }
            $instance->setConfigOverride((string) $target['relative_path'], $content);
            $this->entityManager->persist($instance);
            $job = $this->queueConfigApplyJob(
                $instance,
                $customer,
                [[
                    'relative_path' => (string) $target['relative_path'],
                    'content' => $content,
                    'backup' => true,
                ]],
                $variables,
                (string) ($target['apply_mode'] ?? 'render_text'),
                null,
                (string) $target['id'],
            );
            $this->entityManager->flush();

            return $this->envelopeOk($request, [
                'target_id' => $target['id'],
                'written' => false,
                'status' => 'queued',
                'job_id' => $job->getId(),
                'message' => 'Config apply job queued.',
            ], JsonResponse::HTTP_ACCEPTED);
        } catch (\RuntimeException $e) {
            return $this->envelopeError($request, $e->getMessage(), 'Config apply failed.', JsonResponse::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            return $this->envelopeError($request, 'INTERNAL_ERROR', $e->getMessage(), JsonResponse::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function findConfigTarget(Instance $instance, string $targetId): array
    {
        foreach ($this->configTemplateRegistry->listTargetsForInstance($instance) as $target) {
            if ((string) ($target['id'] ?? '') === $targetId) {
                return $target;
            }
        }

        throw new \RuntimeException('INVALID_INPUT');
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $payload
     * @param array<array-key, string> $variables
     */
    private function renderTemplateContent(array $target, array $payload, string $existing, array $variables): string
    {
        $mode = (string) ($target['apply_mode'] ?? 'render_text');
        $raw = trim((string) ($payload['content'] ?? ''));
        $values = JsonMap::fromValue($payload['values'] ?? null) ?? [];
        $template = (string) ($target['template_content'] ?? '');

        foreach (array_keys($values) as $key) {
            if (is_string($values[$key]) && str_contains(ScalarValue::text($values[$key]), self::LINE_FEED)) {
                throw new \RuntimeException('INVALID_INPUT');
            }
        }

        if ($existing === '' && $template !== '') {
            $existing = $this->renderTemplateString($template, $variables);
        }

        if ($mode === 'merge_kv') {
            return $this->renderSourceCfg($existing, $values);
        }

        if ($mode === 'properties') {
            return $this->renderProperties($existing, $values);
        }

        $content = $raw !== '' ? $raw : ($template !== '' ? $template : $existing);

        return $this->renderTemplateString($content, $variables);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function renderSourceCfg(string $existing, array $values): string
    {
        $lines = preg_split('/\r\n|\n|\r/', $existing) ?: [];
        $out = [];
        $seen = [];

        foreach ($lines as $line) {
            if (preg_match('/^\s*([a-zA-Z0-9_.-]+)\s+(.+)$/', $line, $matches) === 1) {
                $key = $matches[1];
                if (array_key_exists($key, $values)) {
                    $line = $this->buildSourceCfgLine($key, ScalarValue::text(self::scalarConfigValue($values[$key])));
                    $seen[$key] = true;
                }
            }
            $out[] = $line;
        }

        foreach (array_keys($values) as $key) {
            if (!isset($seen[$key])) {
                $out[] = $this->buildSourceCfgLine($key, ScalarValue::text(self::scalarConfigValue($values[$key])));
            }
        }

        return trim(implode(self::LINE_FEED, $out)) . self::LINE_FEED;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function renderProperties(string $existing, array $values): string
    {
        $lines = preg_split('/\r\n|\n|\r/', $existing) ?: [];
        $out = [];
        $seen = [];

        foreach ($lines as $line) {
            if (preg_match('/^\s*([a-zA-Z0-9_.-]+)=(.*)$/', $line, $matches) === 1) {
                $key = $matches[1];
                if (array_key_exists($key, $values)) {
                    $line = $this->buildPropertyLine($key, ScalarValue::text(self::scalarConfigValue($values[$key])));
                    $seen[$key] = true;
                }
            }
            $out[] = $line;
        }

        foreach (array_keys($values) as $key) {
            if (!isset($seen[$key])) {
                $out[] = $this->buildPropertyLine($key, ScalarValue::text(self::scalarConfigValue($values[$key])));
            }
        }

        return trim(implode(self::LINE_FEED, $out)) . self::LINE_FEED;
    }

    private function buildSourceCfgLine(string $key, string $value): string
    {
        return sprintf('%s "%s"', $key, str_replace('"', '\\"', $value));
    }

    private function buildPropertyLine(string $key, string $value): string
    {
        return $key . '=' . str_replace([self::CARRIAGE_RETURN, self::LINE_FEED], '', $value);
    }

    private function containsDisallowedControlBytes(string $content): bool
    {
        return preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $content) === 1;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function envelopeOk(Request $request, array $data, int $status = JsonResponse::HTTP_OK): JsonResponse
    {
        return new JsonResponse([
            'ok' => true,
            'data' => $data,
            'request_id' => $this->resolveRequestId($request),
        ], $status);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function envelopeError(Request $request, string $code, string $message, int $status, array $context = []): JsonResponse
    {
        return new JsonResponse([
            'ok' => false,
            'error_code' => $code,
            'message' => $message,
            'request_id' => $this->resolveRequestId($request),
            'context' => $context,
        ], $status);
    }

    private function resolveRequestId(Request $request): string
    {
        $header = $request->headers->get('X-Request-ID');
        $attribute = ScalarValue::text($request->attributes->get('request_id'));
        return trim($header !== null && $header !== '' && $header !== '0' ? $header : ($attribute === '0' ? '' : $attribute));
    }

    #[Route(path: '/api/customer/instances/{id}/configs', name: 'customer_instance_configs_api_list', methods: ['GET'])]
    #[Route(path: '/api/v1/customer/instances/{id}/configs', name: 'customer_instance_configs_api_list_v1', methods: ['GET'])]
    public function list(Request $request, int $id): JsonResponse
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);

        $gameDefinition = $this->gameDefinitionRepository->findOneBy(['gameKey' => $instance->getTemplate()->getGameKey()]);
        if ($gameDefinition === null) {
            return new JsonResponse(['configs' => []]);
        }

        $schemas = $this->configSchemaRepository->findByGameDefinition($gameDefinition);

        return new JsonResponse([
            'configs' => array_map(fn (ConfigSchema $schema) => $this->normalizeConfigSchema($schema), $schemas),
        ]);
    }

    #[Route(path: '/api/customer/instances/{id}/configs/{configId}', name: 'customer_instance_configs_api_show', methods: ['GET'])]
    #[Route(path: '/api/v1/customer/instances/{id}/configs/{configId}', name: 'customer_instance_configs_api_show_v1', methods: ['GET'])]
    public function show(Request $request, int $id, string $configId): JsonResponse
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);
        $configSchema = $this->resolveConfigSchema($instance, $configId);
        $this->assertConfigEditable($instance, $configSchema);

        $jobId = trim($request->query->getString('jobId', ''));
        if ($jobId !== '') {
            $job = $this->findConfigJob($instance, $customer, $jobId, 'instance.files.read');

            return $this->buildConfigResponseFromJob($instance, $configSchema, $job);
        }

        $job = $this->queueReadJob($instance, $customer, $configSchema);
        $this->entityManager->flush();

        return new JsonResponse([
            'status' => 'queued',
            'job_id' => $job->getId(),
            'config' => $this->normalizeConfigSchema($configSchema),
            'schema' => $this->configSchemaService->normalizeSchema($configSchema),
        ]);
    }

    #[Route(path: '/api/customer/instances/{id}/configs/{configId}/generate-save', name: 'customer_instance_configs_api_generate', methods: ['POST'])]
    #[Route(path: '/api/v1/customer/instances/{id}/configs/{configId}/generate-save', name: 'customer_instance_configs_api_generate_v1', methods: ['POST'])]
    public function generateSave(Request $request, int $id, string $configId): JsonResponse
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);
        if ($this->isGameSwitchActive($id)) {
            return $this->envelopeError($request, 'GAME_SWITCH_BUSY', 'Configuration is locked while the game changes.', JsonResponse::HTTP_CONFLICT);
        }

        $configSchema = $this->resolveConfigSchema($instance, $configId);
        $this->assertConfigEditable($instance, $configSchema);
        $payload = $this->parsePayload($request);

        $values = JsonMap::fromValue($payload['values'] ?? []);
        if ($values === null) {
            throw new BadRequestHttpException('Invalid values payload.');
        }

        $slotUpdate = $this->resolveRequestedSlots($instance, $configSchema, $values);
        if ($slotUpdate !== null) {
            $values[$slotUpdate['slot_key']] = (string) $slotUpdate['slots'];
            $this->instanceSlotService->enforceSlots($instance, $slotUpdate['slots']);
            $this->entityManager->persist($instance);
        }

        $validationErrors = $this->validateValuesAgainstSchema($configSchema, $values);
        if ($validationErrors !== []) {
            return $this->responseEnvelopeFactory->error(
                $request,
                'Config values are invalid.',
                'config_validation_failed',
                JsonResponse::HTTP_BAD_REQUEST,
                null,
                ['details' => ['field_errors' => $validationErrors]],
            );
        }

        $content = $this->configSchemaService->generate($configSchema, $values);
        $instance->setConfigOverride($configSchema->getFilePath(), $content);
        $this->entityManager->persist($instance);
        $job = $this->queueWriteJob($instance, $customer, $configSchema, $content, 'instance.configs.generated_requested');
        $this->entityManager->flush();

        return new JsonResponse([
            'status' => 'queued',
            'job_id' => $job->getId(),
            'snapshot' => $this->configSnapshotMeta($instance, $configSchema),
            'apply_required' => true,
            'apply_mode' => $this->resolveApplyMode($configSchema),
        ], JsonResponse::HTTP_ACCEPTED);
    }

    #[Route(path: '/api/customer/instances/{id}/configs/{configId}', name: 'customer_instance_configs_api_update', methods: ['PUT'])]
    #[Route(path: '/api/v1/customer/instances/{id}/configs/{configId}', name: 'customer_instance_configs_api_update_v1', methods: ['PUT'])]
    public function update(Request $request, int $id, string $configId): JsonResponse
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);
        if ($this->isGameSwitchActive($id)) {
            return $this->envelopeError($request, 'GAME_SWITCH_BUSY', 'Configuration is locked while the game changes.', JsonResponse::HTTP_CONFLICT);
        }

        $configSchema = $this->resolveConfigSchema($instance, $configId);
        $this->assertConfigEditable($instance, $configSchema);
        $payload = $this->parsePayload($request);

        if (!array_key_exists('content', $payload)) {
            throw new BadRequestHttpException('Missing content payload.');
        }

        $content = (string) $payload['content'];

        $parseResult = $this->configSchemaService->parse($configSchema, $content);
        $fieldErrors = $this->validateValuesAgainstSchema($configSchema, $parseResult->getValues());
        if ($fieldErrors !== []) {
            return $this->responseEnvelopeFactory->error(
                $request,
                'Config values are invalid.',
                'config_validation_failed',
                JsonResponse::HTTP_BAD_REQUEST,
                null,
                ['details' => ['field_errors' => $fieldErrors]],
            );
        }
        $slotUpdate = $this->resolveRequestedSlotsFromContent($instance, $configSchema, $content);
        if ($slotUpdate !== null) {
            $content = $this->configSchemaService->generate($configSchema, $slotUpdate['values']);
            $this->instanceSlotService->enforceSlots($instance, $slotUpdate['slots']);
            $this->entityManager->persist($instance);
        }

        $instance->setConfigOverride($configSchema->getFilePath(), $content);
        $this->entityManager->persist($instance);
        $job = $this->queueWriteJob($instance, $customer, $configSchema, $content, 'instance.configs.updated_requested');
        $this->entityManager->flush();

        return new JsonResponse([
            'status' => 'queued',
            'job_id' => $job->getId(),
            'snapshot' => $this->configSnapshotMeta($instance, $configSchema),
            'apply_required' => true,
            'apply_mode' => $this->resolveApplyMode($configSchema),
        ], JsonResponse::HTTP_ACCEPTED);
    }


    #[Route(path: '/api/customer/instances/{id}/configs/{configId}/apply', name: 'customer_instance_configs_api_apply', methods: ['POST'])]
    #[Route(path: '/api/v1/customer/instances/{id}/configs/{configId}/apply', name: 'customer_instance_configs_api_apply_v1', methods: ['POST'])]
    public function apply(Request $request, int $id, string $configId): JsonResponse
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);
        $configSchema = $this->resolveConfigSchema($instance, $configId);

        $applyMode = $this->resolveApplyMode($configSchema);
        $active = $this->jobRepository->findLatestActiveByTypesAndInstanceId([
            'instance.config.apply',
            'instance.restart',
            GameserverGameSwitcher::JOB_TYPE,
            'instance.reinstall',
            'instance.backup.create',
            'instance.backup.restore',
            'instance.start',
            'instance.stop',
        ], (int) $instance->getId());
        if ($active !== null) {
            $statusCode = in_array($active->getType(), ['instance.config.apply', 'instance.restart'], true)
                ? JsonResponse::HTTP_ACCEPTED
                : JsonResponse::HTTP_CONFLICT;

            return new JsonResponse([
                'status' => $statusCode === JsonResponse::HTTP_ACCEPTED ? 'queued' : 'blocked',
                'job_id' => $active->getId(),
                'job_type' => $active->getType(),
                'message' => $statusCode === JsonResponse::HTTP_ACCEPTED
                    ? 'Apply job already in progress.'
                    : 'Config apply blocked while lifecycle operation is running.',
                'apply_mode' => $applyMode,
            ], $statusCode);
        }

        $overrides = $instance->getConfigOverrides();
        $override = $overrides[$configSchema->getFilePath()] ?? null;
        if (!is_array($override) || !is_string($override['content'] ?? null)) {
            throw new BadRequestHttpException('Config content has not been generated or saved yet.');
        }

        $variables = $this->buildConfigVariables($instance, []);
        $job = $this->queueConfigApplyJob(
            $instance,
            $customer,
            [[
                'relative_path' => $configSchema->getFilePath(),
                'content' => $override['content'],
                'backup' => true,
            ]],
            $variables,
            $applyMode,
            $configSchema,
            null,
        );
        $this->entityManager->flush();

        return new JsonResponse([
            'status' => 'queued',
            'job_id' => $job->getId(),
            'message' => $applyMode === 'restart' ? 'Config apply job queued. Restart may be required.' : 'Config apply job queued.',
            'apply_mode' => $applyMode,
        ], JsonResponse::HTTP_ACCEPTED);
    }

    private function resolveConfigSchema(Instance $instance, string $configId): ConfigSchema
    {
        $gameDefinition = $this->gameDefinitionRepository->findOneBy(['gameKey' => $instance->getTemplate()->getGameKey()]);
        if ($gameDefinition === null) {
            throw new NotFoundHttpException('Config schema not found.');
        }

        if (ctype_digit($configId)) {
            $byId = $this->configSchemaRepository->find((int) $configId);
            if ($byId !== null && $byId->getGameDefinition()->getId() === $gameDefinition->getId()) {
                return $byId;
            }
        }

        $configSchema = $this->configSchemaRepository->findOneByGameAndKey($gameDefinition, $configId);
        if ($configSchema === null) {
            throw new NotFoundHttpException('Config schema not found.');
        }

        return $configSchema;
    }

    private function isGameSwitchActive(int $id): bool
    {
        return $this->jobRepository->findLatestActiveByTypesAndInstanceId([GameserverGameSwitcher::JOB_TYPE], $id) !== null;
    }

    private function assertConfigEditable(Instance $instance, ConfigSchema $configSchema): void
    {
        if ($instance->getStatus() === InstanceStatus::Running) {
            return;
        }

        if ($this->supportsOfflineEdit($configSchema)) {
            return;
        }

        throw new BadRequestHttpException('Config edits are only available while the server is running.');
    }

    private function supportsOfflineEdit(ConfigSchema $configSchema): bool
    {
        $schema = $configSchema->getSchema();
        return filter_var($schema['offline_edit'] ?? $schema['offlineEdit'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array{slot_key: string, slots: int}|null
     */
    private function resolveRequestedSlots(Instance $instance, ConfigSchema $configSchema, array $values): ?array
    {
        $slotRule = $this->resolveSlotRule($instance, $configSchema);
        if ($slotRule === null) {
            return null;
        }

        $slotKey = $this->findSlotKey($values, $slotRule['config_key']);
        if ($slotKey === null) {
            return null;
        }

        $value = $values[$slotKey];
        if (!is_numeric($value)) {
            return null;
        }

        if ($instance->isLockSlots()) {
            throw new BadRequestHttpException('Slots are locked for this instance.');
        }

        $requested = (int) $value;
        if ($requested <= 0) {
            throw new BadRequestHttpException('slots must be positive.');
        }

        $requested = min($requested, $instance->getMaxSlots());

        return [
            'slot_key' => $slotKey,
            'slots' => $requested,
        ];
    }

    /**
     * @return array{values: array<string, mixed>, slots: int}|null
     */
    private function resolveRequestedSlotsFromContent(Instance $instance, ConfigSchema $configSchema, string $content): ?array
    {
        $slotRule = $this->resolveSlotRule($instance, $configSchema);
        if ($slotRule === null) {
            return null;
        }

        $parseResult = $this->configSchemaService->parse($configSchema, $content);
        $values = $parseResult->getValues();

        $slotUpdate = $this->resolveRequestedSlots($instance, $configSchema, $values);
        if ($slotUpdate === null) {
            return null;
        }

        $values[$slotUpdate['slot_key']] = (string) $slotUpdate['slots'];

        return [
            'values' => $values,
            'slots' => $slotUpdate['slots'],
        ];
    }

    /**
     * @return array{config_key: string, config_file: string}|null
     */
    private function resolveSlotRule(Instance $instance, ConfigSchema $configSchema): ?array
    {
        $profile = $this->gameProfileRepository->findOneByGameKey($instance->getTemplate()->getGameKey());
        if ($profile === null) {
            return null;
        }

        $slotRules = $profile->getSlotRules();
        if (($slotRules['mode'] ?? null) !== 'config') {
            return null;
        }

        $configKey = trim((string) ($slotRules['config_key'] ?? ''));
        $configFile = trim((string) ($slotRules['config_file'] ?? ''));
        if ($configKey === '' || $configFile === '') {
            return null;
        }

        $schemaFile = strtolower(basename($configSchema->getFilePath()));
        if ($schemaFile !== strtolower($configFile)) {
            return null;
        }

        return [
            'config_key' => $configKey,
            'config_file' => $configFile,
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    private function findSlotKey(array $values, string $slotKey): ?string
    {
        foreach (array_keys($values) as $key) {
            if (strcasecmp($key, $slotKey) === 0) {
                return $key;
            }
        }

        return null;
    }

    private function queueReadJob(Instance $instance, User $customer, ConfigSchema $configSchema): Job
    {
        [$path, $name] = $this->splitPath($configSchema->getFilePath());

        $payload = [
            'instance_id' => (string) ($instance->getId() ?? ''),
            'customer_id' => (string) $customer->getId(),
            'agent_id' => $instance->getNode()->getId(),
            'path' => $path,
            'name' => $name,
        ];

        $job = new Job('instance.files.read', $payload);
        $this->entityManager->persist($job);

        $this->auditLogger->log($customer, 'instance.configs.read_requested', [
            'instance_id' => $instance->getId(),
            'config_id' => $configSchema->getId(),
            'config_key' => $configSchema->getConfigKey(),
            'job_id' => $job->getId(),
        ]);

        return $job;
    }

    private function queueWriteJob(Instance $instance, User $customer, ConfigSchema $configSchema, string $content, string $auditEvent): Job
    {
        [$path, $name] = $this->splitPath($configSchema->getFilePath());

        $payload = [
            'instance_id' => (string) ($instance->getId() ?? ''),
            'customer_id' => (string) $customer->getId(),
            'agent_id' => $instance->getNode()->getId(),
            'path' => $path,
            'name' => $name,
            'content_base64' => base64_encode($content),
        ];

        $job = new Job('instance.files.write', $payload);
        $this->entityManager->persist($job);

        $this->auditLogger->log($customer, $auditEvent, [
            'instance_id' => $instance->getId(),
            'config_id' => $configSchema->getId(),
            'config_key' => $configSchema->getConfigKey(),
            'job_id' => $job->getId(),
        ]);

        return $job;
    }

    private function findConfigJob(Instance $instance, User $customer, string $jobId, string $type): Job
    {
        $job = $this->jobRepository->find($jobId);
        if ($job === null || $job->getType() !== $type) {
            throw new NotFoundHttpException('Job not found.');
        }

        $payload = $job->getPayload();
        $payloadCustomerId = (string) ($payload['customer_id'] ?? '');
        $payloadInstanceId = (string) ($payload['instance_id'] ?? '');
        if ($payloadCustomerId !== (string) $customer->getId() || $payloadInstanceId !== (string) $instance->getId()) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        return $job;
    }

    private function buildConfigResponseFromJob(Instance $instance, ConfigSchema $configSchema, Job $job): JsonResponse
    {
        $status = $job->getStatus();
        $result = $job->getResult();

        if (in_array($status, [JobStatus::Queued, JobStatus::Claimed, JobStatus::Running], true)) {
            return new JsonResponse([
                'status' => 'pending',
                'job_id' => $job->getId(),
                'config' => $this->normalizeConfigSchema($configSchema),
                'schema' => $this->configSchemaService->normalizeSchema($configSchema),
                'snapshot' => $this->configSnapshotMeta($instance, $configSchema),
                'apply_mode' => $this->resolveApplyMode($configSchema),
            ]);
        }

        if ($status === JobStatus::Succeeded && $result !== null) {
            $error = null;
            $content = $this->decodeFileContent((string) ($result->getOutput()['content_base64'] ?? ''), $error);
            if ($error !== null) {
                return new JsonResponse([
                    'status' => 'error',
                    'job_id' => $job->getId(),
                    'error' => $error,
                    'snapshot' => $this->configSnapshotMeta($instance, $configSchema),
                ]);
            }

            $parseResult = $this->configSchemaService->parse($configSchema, $content);

            return new JsonResponse([
                'status' => 'ready',
                'job_id' => $job->getId(),
                'config' => $this->normalizeConfigSchema($configSchema),
                'schema' => $this->configSchemaService->normalizeSchema($configSchema),
                'values' => $parseResult->getValues(),
                'raw' => $content,
                'warnings' => $parseResult->getWarnings(),
                'snapshot' => $this->configSnapshotMeta($instance, $configSchema),
                'apply_mode' => $this->resolveApplyMode($configSchema),
            ]);
        }

        $message = (string) ($result?->getOutput()['message'] ?? 'Config read failed.');

        return new JsonResponse([
            'status' => 'error',
            'job_id' => $job->getId(),
            'error' => $message,
            'snapshot' => $this->configSnapshotMeta($instance, $configSchema),
        ]);
    }


    /**
     * @param array<string, mixed> $values
     * @return array<array-key, string>
     */
    private function buildConfigVariables(Instance $instance, array $values): array
    {
        $variables = [];
        $put = static function (string $key, mixed $value) use (&$variables): void {
            $normalized = strtolower(trim($key));
            if ($normalized === '') {
                return;
            }
            if (is_array($value)) {
                $value = implode(',', array_map(static fn (mixed $item): string => ScalarValue::text($item), $value));
            }
            $variables[$normalized] = (string) ($value ?? '');
        };

        $ports = $this->portBlockRepository->findByInstance($instance)?->getPorts() ?? [];
        $name = $instance->getServerName();
        $put('server_name', $name !== null && $name !== '' && $name !== '0' ? $name : $instance->getTemplate()->getDisplayName());
        $put('slots', $instance->getSlots());
        $put('max_slots', $instance->getMaxSlots());
        $put('ports', $ports);
        $put('port_game', $ports[0] ?? '');
        $put('rcon_password', '');
        $put('server_password', '');
        $put('steam_gslt', $instance->getGslKey() ?? '');
        $put('steam_account', $instance->getSteamAccount() ?? '');

        $envVars = $instance->getTemplate()->getEnvVars();
        foreach (array_keys($envVars) as $index) {
            $entry = JsonArray::orEmpty($envVars[$index]);
            $put(ScalarValue::text($entry['key'] ?? ''), $entry['value'] ?? '');
        }
        $setupVars = $instance->getSetupVars();
        foreach (array_keys($setupVars) as $key) {
            $put((string) $key, $setupVars[$key]);
        }
        foreach (array_keys($values) as $key) {
            $put($key, $values[$key]);
        }

        // Common aliases used by existing template catalog rows.
        foreach ($variables as $key => $value) {
            $variables[strtoupper($key)] = $value;
        }

        return $variables;
    }

    /**
     * @param array<array-key, string> $variables
     */
    private function renderTemplateString(string $template, array $variables): string
    {
        $missing = [];
        $rendered = preg_replace_callback('/{{\s*([A-Za-z_][A-Za-z0-9_]*)\s*}}/', static function (array $matches) use ($variables, &$missing): string {
            $key = $matches[1];
            $lookup = array_key_exists($key, $variables) ? $key : strtolower($key);
            if (!array_key_exists($lookup, $variables)) {
                $missing[] = $key;
                return $matches[0];
            }

            return $variables[$lookup];
        }, $template);

        if ($missing !== []) {
            throw new \RuntimeException('MISSING_VARIABLE: ' . implode(', ', array_values(array_unique($missing))));
        }

        return (string) $rendered;
    }

    /**
     * @param array<int, array{relative_path:string,content:string,backup?:bool}> $files
     * @param array<array-key, string> $variables
     */
    private function queueConfigApplyJob(Instance $instance, User $customer, array $files, array $variables, string $applyMode, ?ConfigSchema $schema, ?string $targetId): Job
    {
        $resolvedRoot = $this->instanceConfigPathResolver->resolve($instance, $files[0]['relative_path']);
        $payloadFiles = [];
        foreach ($files as $file) {
            $resolved = $this->instanceConfigPathResolver->resolve($instance, $file['relative_path']);
            $payloadFiles[] = [
                'path' => $resolved['relative'],
                'content_base64' => base64_encode($file['content']),
                'backup' => ($file['backup'] ?? true),
            ];
        }

        $job = new Job('instance.config.apply', [
            'instance_id' => (string) $instance->getId(),
            'customer_id' => (string) $customer->getId(),
            'agent_id' => $instance->getNode()->getId(),
            'node_id' => $instance->getNode()->getId(),
            'install_path' => $resolvedRoot['root'],
            'base_dir' => $this->resolveBaseDir($instance, $resolvedRoot['root']),
            'os_type' => $resolvedRoot['os'],
            'config_id' => $schema !== null ? (string) $schema->getId() : '',
            'config_key' => $schema?->getConfigKey() ?? $targetId ?? '',
            'apply_mode' => $applyMode,
            'files' => $payloadFiles,
            'variables' => $variables,
        ]);
        $this->entityManager->persist($job);

        $this->auditLogger->log($customer, 'instance.config.apply_requested', [
            'instance_id' => $instance->getId(),
            'config_id' => $schema?->getId(),
            'config_key' => $schema?->getConfigKey() ?? $targetId,
            'job_id' => $job->getId(),
            'file_count' => count($payloadFiles),
        ]);

        return $job;
    }

    private function resolveBaseDir(Instance $instance, string $installPath): string
    {
        $baseDir = trim(($instance->getInstanceBaseDir() ?? ''));
        if ($baseDir !== '') {
            return rtrim($baseDir, '/\\');
        }

        $dirname = dirname($installPath);

        return $dirname !== '' && $dirname !== '.' ? $dirname : $installPath;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitPath(string $filePath): array
    {
        $filePath = trim($filePath);
        $dir = dirname($filePath);
        $name = basename($filePath);

        return [$dir === '.' ? '' : $dir, $name];
    }


    private function resolveApplyMode(ConfigSchema $schema): string
    {
        $raw = strtolower(trim((string) ($schema->getSchema()['apply_mode'] ?? $schema->getSchema()['applyMode'] ?? 'restart')));

        return in_array($raw, ['reload', 'restart'], true) ? $raw : 'restart';
    }

    /**
     * @param array<string, mixed> $values
     * @return array<int, array{field: string, message: string, code: string}>
     */
    private function validateValuesAgainstSchema(ConfigSchema $configSchema, array $values): array
    {
        $errors = [];
        $schema = $this->configSchemaService->normalizeSchema($configSchema);
        foreach (($schema['fields'] ?? []) as $field) {
            if (!is_array($field)) {
                continue;
            }
            $id = (string) ($field['id'] ?? $field['key'] ?? '');
            if ($id === '') {
                continue;
            }

            $label = (string) ($field['label'] ?? $id);
            $type = strtolower((string) ($field['type'] ?? 'string'));
            $required = filter_var($field['required'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $exists = array_key_exists($id, $values);
            $value = self::scalarConfigValue($values[$id] ?? null);

            if ($required && (!$exists || $value === null || $value === '')) {
                $errors[] = ['field' => $id, 'message' => sprintf('%s is required.', $label), 'code' => 'required'];
                continue;
            }
            if (!$exists || $value === null || $value === '') {
                continue;
            }

            if (in_array($type, ['int', 'integer', 'float', 'number'], true) && !is_numeric($value)) {
                $errors[] = ['field' => $id, 'message' => sprintf('%s must be numeric.', $label), 'code' => 'invalid_number'];
                continue;
            }

            if (in_array($type, ['bool', 'boolean'], true)) {
                $normalized = strtolower((string) $value);
                if (!in_array($normalized, ['1', '0', 'true', 'false', 'yes', 'no', 'on', 'off'], true)) {
                    $errors[] = ['field' => $id, 'message' => sprintf('%s must be boolean.', $label), 'code' => 'invalid_boolean'];
                }
            }

            if (isset($field['options']) && is_array($field['options']) && $field['options'] !== []) {
                $allowed = array_map('strval', array_keys($field['options']));
                if (!in_array((string) $value, $allowed, true)) {
                    $errors[] = ['field' => $id, 'message' => sprintf('%s has an invalid value.', $label), 'code' => 'invalid_choice'];
                }
            }
        }

        return $errors;
    }

    /**
     * @return array{last_updated_at?: string, last_hash?: string, previous_hash?: string,
     * last_apply_status?: string, last_apply_error_code?: string, last_apply_error_message?: string,
     * last_applied_at?: string}
     */
    private function configSnapshotMeta(Instance $instance, ConfigSchema $schema): array
    {
        $overrides = $instance->getConfigOverrides();
        $entry = $overrides[$schema->getFilePath()] ?? null;
        if (!is_array($entry)) {
            return [];
        }

        return [
            'last_updated_at' => ($entry['last_updated_at'] ?? $entry['updated_at'] ?? ''),
            'last_hash' => ($entry['last_hash'] ?? ''),
            'previous_hash' => ($entry['previous_hash'] ?? ''),
            'last_apply_status' => ($entry['last_apply_status'] ?? ''),
            'last_apply_error_code' => ($entry['last_apply_error_code'] ?? ''),
            'last_apply_error_message' => ($entry['last_apply_error_message'] ?? ''),
            'last_applied_at' => ($entry['last_applied_at'] ?? ''),
        ];
    }

    /**
     * @return array{id: int|null, key: string, name: string, format: string, file_path: string,
     * apply_mode: string}
     */
    private function normalizeConfigSchema(ConfigSchema $schema): array
    {
        return [
            'id' => $schema->getId(),
            'key' => $schema->getConfigKey(),
            'name' => $schema->getName(),
            'format' => $schema->getFormat(),
            'file_path' => $schema->getFilePath(),
            'apply_mode' => $this->resolveApplyMode($schema),
        ];
    }

    private function requireCustomer(Request $request): User
    {
        $actor = RequestActor::user($request);
        if (
            !$actor instanceof User
            || (!$actor->isAdmin() && $actor->getType() !== UserType::Customer)
        ) {
            throw new \Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException('session', 'Unauthorized.');
        }

        return $actor;
    }

    private function findCustomerInstance(User $customer, int $id): Instance
    {
        $instance = $this->instanceRepository->find($id);
        if ($instance === null) {
            throw new NotFoundHttpException('Instance not found.');
        }

        if (!$customer->isAdmin() && $instance->getCustomer()->getId() !== $customer->getId()) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        return $instance;
    }

    /**
     * @return array<string, mixed>
     */
    private function parsePayload(Request $request): array
    {
        if ($request->getContentTypeFormat() === 'json') {
            try {
                return JsonMap::fromValue($request->toArray()) ?? [];
            } catch (\JsonException $exception) {
                throw new BadRequestHttpException('Invalid JSON payload.', $exception);
            }
        }

        return JsonMap::fromValue($request->request->all()) ?? [];
    }

    private static function scalarConfigValue(mixed $value): string|int|float|bool|null
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        throw new BadRequestHttpException('Config values must be scalar.');
    }

    private function decodeFileContent(string $encoded, ?string &$error): string
    {
        if ($encoded === '') {
            return '';
        }

        $decoded = base64_decode($encoded, true);
        if ($decoded === false) {
            $error = 'Invalid file content.';
            return '';
        }

        return $decoded;
    }
}
