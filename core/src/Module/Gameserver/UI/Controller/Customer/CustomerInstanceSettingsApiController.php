<?php

declare(strict_types=1);

namespace App\Module\Gameserver\UI\Controller\Customer;

use App\Infrastructure\Http\RequestActor;
use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\ScalarValue;

use App\Module\Core\Domain\Entity\BackupDefinition;
use App\Module\Core\Domain\Entity\BackupSchedule;
use App\Module\Core\Domain\Entity\ConfigSchema;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\BackupTargetType;
use App\Module\Core\Domain\Enum\InstanceScheduleAction;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\MinecraftCatalogService;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Gameserver\Infrastructure\Repository\GameProfileRepository;
use App\Repository\BackupDefinitionRepository;
use App\Repository\ConfigSchemaRepository;
use App\Repository\GameDefinitionRepository;
use App\Module\Gameserver\Application\GameserverGameSwitcher;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\JobRepositoryInterface;
use App\Repository\InstanceScheduleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use App\Module\Core\Attribute\RequiresModule;
use Symfony\Contracts\Translation\TranslatorInterface;

#[RequiresModule('game')]
final class CustomerInstanceSettingsApiController
{
    private const int MAX_CONFIG_BYTES = 1_048_576;
    private const string DEFAULT_AUTO_BACKUP_TIME = '03:00';
    private const string DEFAULT_AUTO_RESTART_TIME = '04:00';
    private const string DEFAULT_AUTO_UPDATE_TIME = '05:00';

    public function __construct(
        private readonly InstanceRepositoryInterface $instanceRepository,
        private readonly GameDefinitionRepository $gameDefinitionRepository,
        private readonly ConfigSchemaRepository $configSchemaRepository,
        private readonly BackupDefinitionRepository $backupDefinitionRepository,
        private readonly InstanceScheduleRepository $instanceScheduleRepository,
        private readonly MinecraftCatalogService $minecraftCatalogService,
        private readonly GameProfileRepository $gameProfileRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
        private readonly JobRepositoryInterface $jobs,
        private readonly ?\App\Module\Core\Application\FileServiceClient $fileService = null,
        private readonly ?\App\Module\Gameserver\Application\InstanceJobPayloadBuilder $payloadBuilder = null,
    ) {
    }

    #[Route(path: '/api/instances/{id}/settings', name: 'customer_instance_settings_api_summary', methods: ['GET'])]
    #[Route(path: '/api/v1/customer/instances/{id}/settings', name: 'customer_instance_settings_api_summary_v1', methods: ['GET'])]
    public function summary(Request $request, int $id): JsonResponse
    {
        try {
            $customer = $this->requireCustomer($request);
            $instance = $this->findCustomerInstance($customer, $id);
        } catch (HttpExceptionInterface $exception) {
            return $this->mapException($request, $exception);
        }

        $supportsSlots = $this->supportsSlots($instance);

        return $this->apiOk($request, [
            'instance_id' => $instance->getId(),
            'status' => $instance->getStatus()->value,
            'slots' => [
                'current_slots' => $instance->getSlots(),
                'max_slots' => $instance->getMaxSlots(),
                'lock_slots' => $instance->isLockSlots(),
            ],
            'supports_slots' => $supportsSlots,
            'configs' => $this->resolveSettingsConfigsForInstance($instance),
            'automation' => $this->buildAutomationPayload($customer, $instance),
            'capabilities' => $this->buildCapabilitiesPayload($instance, $supportsSlots),
        ]);
    }

    #[Route(path: '/api/instances/{id}/settings/automation', name: 'customer_instance_settings_api_automation_update', methods: ['PATCH'])]
    #[Route(path: '/api/v1/customer/instances/{id}/settings/automation', name: 'customer_instance_settings_api_automation_update_v1', methods: ['PATCH'])]
    public function updateAutomation(Request $request, int $id): JsonResponse
    {
        try {
            $customer = $this->requireCustomer($request);
            $instance = $this->findCustomerInstance($customer, $id);
            if ($this->jobs->findLatestActiveByTypesAndInstanceId([GameserverGameSwitcher::JOB_TYPE], $id) !== null) {
                return $this->apiError($request, 'GAME_SWITCH_BUSY', $this->translator->trans('customer_game_switch_busy', [], 'portal'), JsonResponse::HTTP_CONFLICT);
            }

            $payload = $request->toArray();
        } catch (\JsonException) {
            return $this->apiError($request, 'INVALID_INPUT', $this->translator->trans('error_invalid_json'), JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        } catch (HttpExceptionInterface $exception) {
            return $this->mapException($request, $exception);
        }

        $automation = JsonArray::fromValue($payload['automation'] ?? null) ?? $payload;
        if ($automation === []) {
            return $this->apiError($request, 'INVALID_INPUT', 'automation payload is required.', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $backupInput = JsonArray::fromValue($automation['auto_backup'] ?? null);
        $restartInput = JsonArray::fromValue($automation['auto_restart'] ?? null);
        $updateInput = JsonArray::fromValue($automation['auto_update'] ?? null);
        $lockInput = JsonArray::fromValue($automation['version_lock'] ?? null);

        $backupTime = self::DEFAULT_AUTO_BACKUP_TIME;
        $restartTime = self::DEFAULT_AUTO_RESTART_TIME;
        $updateTime = self::DEFAULT_AUTO_UPDATE_TIME;

        if ($backupInput !== null) {
            $mode = strtolower(trim(ScalarValue::text($backupInput['mode'] ?? 'manual')));
            if (!in_array($mode, ['auto', 'manual'], true)) {
                return $this->apiError($request, 'INVALID_INPUT', 'auto_backup.mode must be auto or manual.', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }

            $backupTimeInput = ScalarValue::text($backupInput['time'] ?? '', 'invalid');
            $validated = $this->validateTimeInput($backupTimeInput, self::DEFAULT_AUTO_BACKUP_TIME);
            if ($validated === null) {
                return $this->apiError($request, 'INVALID_INPUT', 'auto_backup.time must use HH:MM (24h).', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }
            $backupTime = $validated;
        }

        if ($restartInput !== null) {
            $restartTimeInput = ScalarValue::text($restartInput['time'] ?? '', 'invalid');
            $validated = $this->validateTimeInput($restartTimeInput, self::DEFAULT_AUTO_RESTART_TIME);
            if ($validated === null) {
                return $this->apiError($request, 'INVALID_INPUT', 'auto_restart.time must use HH:MM (24h).', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }
            $restartTime = $validated;
        }

        if ($updateInput !== null) {
            $updateTimeInput = ScalarValue::text($updateInput['time'] ?? '', 'invalid');
            $validated = $this->validateTimeInput($updateTimeInput, self::DEFAULT_AUTO_UPDATE_TIME);
            if ($validated === null) {
                return $this->apiError($request, 'INVALID_INPUT', 'auto_update.time must use HH:MM (24h).', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }
            $updateTime = $validated;
        }

        $lockEnabled = $lockInput !== null
            ? (bool) ($lockInput['enabled'] ?? false)
            : ($instance->getLockedVersion() !== null || $instance->getLockedBuildId() !== null);
        if ($lockInput !== null && $lockEnabled && $instance->getStorageMode() === GameserverStorageMode::Shared) {
            return $this->apiError($request, 'CONFLICT', $this->translator->trans('customer_instance_version_lock_shared_unsupported', [], 'portal'), JsonResponse::HTTP_CONFLICT);
        }
        if ($lockEnabled && (bool) ($updateInput['enabled'] ?? false)) {
            return $this->apiError($request, 'CONFLICT', 'Auto-update cannot be enabled while version lock is active.', JsonResponse::HTTP_CONFLICT);
        }

        $restartSchedule = $this->safeFindInstanceSchedule($instance, InstanceScheduleAction::Restart);
        $updateSchedule = $this->safeFindInstanceSchedule($instance, InstanceScheduleAction::Update);
        $definition = $this->ensureBackupDefinition($customer, $instance);
        $backupSchedule = $definition->getSchedule();

        if ($backupInput !== null) {
            $mode = strtolower(trim(ScalarValue::text($backupInput['mode'] ?? 'manual')));

            $enabled = (bool) ($backupInput['enabled'] ?? ($mode === 'auto'));
            $scheduleEnabled = $mode === 'auto' && $enabled;
            if ($backupSchedule === null) {
                $backupSchedule = new BackupSchedule($definition, $this->timeToCron($backupTime), 30, 7, $scheduleEnabled);
                $backupSchedule->setTimeZone('UTC');
                $definition->setSchedule($backupSchedule);
                $this->entityManager->persist($backupSchedule);
            } else {
                $backupSchedule->update(
                    $this->timeToCron($backupTime),
                    $backupSchedule->getRetentionDays(),
                    $backupSchedule->getRetentionCount(),
                    $scheduleEnabled,
                    $backupSchedule->getTimeZone(),
                    $backupSchedule->getCompression(),
                    $backupSchedule->isStopBefore(),
                );
            }

            $setupVars = $instance->getSetupVars();
            $setupVars['EASYWI_BACKUP_MODE'] = $mode;
            $instance->setSetupVars($setupVars);
            $this->entityManager->persist($definition);
        }

        if ($restartInput !== null) {
            $enabled = (bool) ($restartInput['enabled'] ?? false);
            if ($restartSchedule === null) {
                $restartSchedule = new \App\Module\Core\Domain\Entity\InstanceSchedule(
                    $instance,
                    $customer,
                    InstanceScheduleAction::Restart,
                    $this->timeToCron($restartTime),
                    'UTC',
                    $enabled,
                );
                $this->entityManager->persist($restartSchedule);
            } else {
                $restartSchedule->update(
                    InstanceScheduleAction::Restart,
                    $this->timeToCron($restartTime),
                    $restartSchedule->getTimeZone(),
                    $enabled,
                );
            }
        }

        if ($lockInput !== null) {
            $versionRaw = trim(ScalarValue::text($lockInput['version'] ?? ''));

            if ($lockEnabled && $versionRaw === '') {
                return $this->apiError($request, 'INVALID_INPUT', 'version_lock.version is required when enabled.', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }

            if ($lockEnabled && ($availableVersions = $this->resolveAvailableVersions($instance)) !== [] && !in_array($versionRaw, $availableVersions, true)) {
                return $this->apiError($request, 'INVALID_INPUT', 'Selected lock version is not available.', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }

            $channel = MinecraftCatalogService::channelFromResolver($instance);
            $buildRaw = trim(ScalarValue::text($lockInput['build'] ?? ''));
            if ($lockEnabled && $channel !== null && ($error = $this->minecraftCatalogService->validateSelection($channel, $versionRaw, $buildRaw)) !== null) {
                return $this->apiError($request, 'INVALID_INPUT', $error, 422);
            }
            if ($lockEnabled) {
                if ($channel !== null) {
                    $this->minecraftCatalogService->pinSelection($instance, $versionRaw, $buildRaw);
                } else {
                    $instance->setLockedVersion($versionRaw);
                    $instance->setLockedBuildId($buildRaw !== '' ? $buildRaw : null);
                }
            } else {
                $instance->setLockedVersion(null);
                $instance->setLockedBuildId(null);
            }
        }

        if ($updateInput !== null) {
            $enabled = (bool) ($updateInput['enabled'] ?? false);

            $instance->setUpdatePolicy($enabled ? InstanceUpdatePolicy::Auto : InstanceUpdatePolicy::Manual);
            if ($updateSchedule === null) {
                $updateSchedule = new \App\Module\Core\Domain\Entity\InstanceSchedule(
                    $instance,
                    $customer,
                    InstanceScheduleAction::Update,
                    $this->timeToCron($updateTime),
                    'UTC',
                    $enabled,
                );
                $this->entityManager->persist($updateSchedule);
            } else {
                $updateSchedule->update(
                    InstanceScheduleAction::Update,
                    $this->timeToCron($updateTime),
                    $updateSchedule->getTimeZone(),
                    $enabled,
                );
            }
        }

        $this->entityManager->persist($instance);
        $this->entityManager->flush();

        $supportsSlots = $this->supportsSlots($instance);

        return $this->apiOk($request, [
            'instance_id' => $instance->getId(),
            'automation' => $this->buildAutomationPayload($customer, $instance),
            'capabilities' => $this->buildCapabilitiesPayload($instance, $supportsSlots),
        ]);
    }

    #[Route(path: '/api/instances/{id}/settings/health', name: 'customer_instance_settings_api_health', methods: ['GET'])]
    #[Route(path: '/api/v1/customer/instances/{id}/settings/health', name: 'customer_instance_settings_api_health_v1', methods: ['GET'])]
    public function health(Request $request, int $id): JsonResponse
    {
        try {
            $customer = $this->requireCustomer($request);
            $instance = $this->findCustomerInstance($customer, $id);
        } catch (HttpExceptionInterface $exception) {
            return $this->mapException($request, $exception);
        }

        return $this->apiOk($request, [
            'instance_id' => $instance->getId(),
            'settings_supported' => true,
            'supports_auto_backup' => true,
            'supports_auto_restart' => true,
            'supports_auto_update' => true,
            'supports_version_lock' => $instance->getStorageMode() !== GameserverStorageMode::Shared,
            'supports_reinstall' => true,
            'supports_backup_download' => true,
        ]);
    }

    private function ensureBackupDefinition(User $customer, Instance $instance): BackupDefinition
    {
        try {
            $definitions = $this->backupDefinitionRepository->findByCustomer($customer);
        } catch (\Throwable) {
            $definitions = [];
        }
        foreach ($definitions as $definition) {
            if ($definition->getTargetType() !== BackupTargetType::Game) {
                continue;
            }
            if ($definition->getTargetId() !== (string) $instance->getId()) {
                continue;
            }

            return $definition;
        }

        $definition = new BackupDefinition($customer, BackupTargetType::Game, (string) ($instance->getId() ?? ''), null);
        $this->entityManager->persist($definition);

        return $definition;
    }

    private function findBackupDefinition(User $customer, Instance $instance): ?BackupDefinition
    {
        try {
            $definitions = $this->backupDefinitionRepository->findByCustomer($customer);
        } catch (\Throwable) {
            return null;
        }

        foreach ($definitions as $definition) {
            if ($definition->getTargetType() !== BackupTargetType::Game) {
                continue;
            }
            if ($definition->getTargetId() !== (string) $instance->getId()) {
                continue;
            }

            return $definition;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAutomationPayload(User $customer, Instance $instance): array
    {
        $restartSchedule = $this->safeFindInstanceSchedule($instance, InstanceScheduleAction::Restart);
        $updateSchedule = $this->safeFindInstanceSchedule($instance, InstanceScheduleAction::Update);
        $backupDefinition = $this->findBackupDefinition($customer, $instance);
        $backupSchedule = $backupDefinition?->getSchedule();
        $setupVars = $instance->getSetupVars();
        $backupMode = strtolower(trim((string) ($setupVars['EASYWI_BACKUP_MODE'] ?? ($backupSchedule?->isEnabled() ? 'auto' : 'manual'))));
        if (!in_array($backupMode, ['auto', 'manual'], true)) {
            $backupMode = 'manual';
        }
        $availableVersions = $this->resolveAvailableVersions($instance);

        $backupTime = $this->cronToTime($backupSchedule?->getCronExpression(), self::DEFAULT_AUTO_BACKUP_TIME);
        $restartTime = $this->cronToTime($restartSchedule?->getCronExpression(), self::DEFAULT_AUTO_RESTART_TIME);
        $updateTime = $this->cronToTime($updateSchedule?->getCronExpression(), self::DEFAULT_AUTO_UPDATE_TIME);

        return [
            'auto_backup' => [
                'enabled' => $backupSchedule?->isEnabled() ?? false,
                'mode' => $backupMode,
                'time' => $backupTime,
                'schedule' => $backupSchedule === null ? null : [
                    'cron_expression' => $backupSchedule->getCronExpression(),
                    'time_zone' => $backupSchedule->getTimeZone(),
                ],
            ],
            'auto_restart' => [
                'enabled' => $restartSchedule?->isEnabled() ?? false,
                'policy' => 'cron',
                'time' => $restartTime,
            ],
            'auto_update' => [
                'enabled' => $instance->getUpdatePolicy() === InstanceUpdatePolicy::Auto,
                'channel' => 'stable',
                'time' => $updateTime,
            ],
            'version_lock' => [
                'enabled' => $instance->getLockedVersion() !== null || $instance->getLockedBuildId() !== null,
                'version' => $instance->getLockedVersion(),
                'build' => $instance->getLockedBuildId(),
                'channel' => MinecraftCatalogService::channelFromResolver($instance),
                'catalog' => ($channel = MinecraftCatalogService::channelFromResolver($instance)) !== null ? ($this->minecraftCatalogService->getUiCatalog($channel)[$channel] ?? []) : [],
                'available_versions' => $availableVersions,
            ],
        ];
    }

    /** @return string[] */
    private function resolveAvailableVersions(Instance $instance): array
    {
        $channel = MinecraftCatalogService::channelFromResolver($instance);
        if ($channel !== null) {
            $catalog = JsonArray::orEmpty($this->minecraftCatalogService->getUiCatalog($channel)[$channel] ?? null);
            return array_values(array_filter(JsonArray::orEmpty($catalog['versions'] ?? null), 'is_string'));
        }

        $versions = array_values(array_filter([
            $instance->getCurrentVersion(),
            $instance->getLockedVersion(),
            $instance->getPreviousVersion(),
        ], static fn (?string $value): bool => is_string($value) && trim($value) !== ''));

        return array_values(array_unique($versions));
    }

    #[Route(path: '/api/instances/{id}/configs', name: 'customer_instance_configs_envelope_list', methods: ['GET'])]
    #[Route(path: '/api/v1/customer/instances/{id}/configs', name: 'customer_instance_configs_envelope_list_v1', methods: ['GET'])]
    public function listConfigs(Request $request, int $id): JsonResponse
    {
        try {
            $customer = $this->requireCustomer($request);
            $instance = $this->findCustomerInstance($customer, $id);
        } catch (HttpExceptionInterface $exception) {
            return $this->mapException($request, $exception);
        }

        return $this->apiOk($request, ['configs' => $this->resolveSettingsConfigsForInstance($instance)]);
    }

    #[Route(path: '/api/instances/{id}/configs/{configId}', name: 'customer_instance_configs_envelope_show', methods: ['GET'])]
    #[Route(path: '/api/v1/customer/instances/{id}/configs/{configId}', name: 'customer_instance_configs_envelope_show_v1', methods: ['GET'])]
    public function showConfig(Request $request, int $id, string $configId): JsonResponse
    {
        try {
            $customer = $this->requireCustomer($request);
            $instance = $this->findCustomerInstance($customer, $id);
            $config = $this->resolveConfigForInstance($instance, $configId);
        } catch (HttpExceptionInterface $exception) {
            return $this->mapException($request, $exception);
        }

        return $this->apiOk($request, $config);
    }

    #[Route(path: '/api/instances/{id}/configs', name: 'customer_instance_configs_envelope_create', methods: ['POST'])]
    #[Route(path: '/api/v1/customer/instances/{id}/configs', name: 'customer_instance_configs_envelope_create_v1', methods: ['POST'])]
    public function createConfig(Request $request, int $id): JsonResponse
    {
        try {
            $customer = $this->requireCustomer($request);
            $instance = $this->findCustomerInstance($customer, $id);
            if ($this->jobs->findLatestActiveByTypesAndInstanceId([GameserverGameSwitcher::JOB_TYPE], $id) !== null) {
                return $this->apiError($request, 'GAME_SWITCH_BUSY', $this->translator->trans('customer_game_switch_busy', [], 'portal'), JsonResponse::HTTP_CONFLICT);
            }

            $payload = $request->toArray();
        } catch (\JsonException) {
            return $this->apiError($request, 'INVALID_INPUT', $this->translator->trans('error_invalid_json'), JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        } catch (HttpExceptionInterface $exception) {
            return $this->mapException($request, $exception);
        }

        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            return $this->apiError($request, 'INVALID_INPUT', 'name is required.', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $baseConfigId = trim((string) ($payload['base_config_id'] ?? ''));
        $format = strtolower(trim((string) ($payload['format'] ?? 'txt')));
        $initialContent = (string) ($payload['initial_content'] ?? '');

        if ($baseConfigId !== '') {
            try {
                $base = $this->resolveConfigForInstance($instance, $baseConfigId);
            } catch (HttpExceptionInterface $exception) {
                return $this->mapException($request, $exception);
            }

            if ($initialContent === '') {
                $initialContent = (string) ($base['content'] ?? '');
            }
            if ($format === '' || $format === 'txt') {
                $format = (string) ($base['format'] ?? 'txt');
            }
        }

        if (!$this->isSupportedFormat($format)) {
            return $this->apiError($request, 'INVALID_INPUT', 'Unsupported format.', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (strlen($initialContent) > self::MAX_CONFIG_BYTES) {
            return $this->apiError($request, 'INVALID_INPUT', $this->translator->trans('gs_api_config_content_too_large'), JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $filePath = $this->buildInstanceConfigPath($name, $format);
        if ($this->configPathExists($instance, $filePath)) {
            return $this->apiError($request, 'CONFLICT', $this->translator->trans('gs_api_config_name_exists'), JsonResponse::HTTP_CONFLICT);
        }

        $this->storeInstanceOverride($instance, $filePath, $initialContent, [
            'name' => $name,
            'format' => $format,
            'source' => 'instance',
            'scope' => 'instance',
            'editable' => true,
        ]);
        $this->entityManager->persist($instance);
        $this->entityManager->flush();

        return $this->apiOk($request, [
            'created' => $this->resolveConfigForInstance($instance, $this->instanceConfigIdForPath($filePath)),
        ], JsonResponse::HTTP_CREATED);
    }

    #[Route(path: '/api/instances/{id}/configs/{configId}', name: 'customer_instance_configs_envelope_update', methods: ['PUT'])]
    #[Route(path: '/api/v1/customer/instances/{id}/configs/{configId}', name: 'customer_instance_configs_envelope_update_v1', methods: ['PUT'])]
    public function updateConfig(Request $request, int $id, string $configId): JsonResponse
    {
        try {
            $customer = $this->requireCustomer($request);
            $instance = $this->findCustomerInstance($customer, $id);
            if ($this->jobs->findLatestActiveByTypesAndInstanceId([GameserverGameSwitcher::JOB_TYPE], $id) !== null) {
                return $this->apiError($request, 'GAME_SWITCH_BUSY', $this->translator->trans('customer_game_switch_busy', [], 'portal'), JsonResponse::HTTP_CONFLICT);
            }

            $payload = $request->toArray();
        } catch (\JsonException) {
            return $this->apiError($request, 'INVALID_INPUT', $this->translator->trans('error_invalid_json'), JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        } catch (HttpExceptionInterface $exception) {
            return $this->mapException($request, $exception);
        }

        if (!array_key_exists('content', $payload)) {
            return $this->apiError($request, 'INVALID_INPUT', 'content is required.', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            $config = $this->resolveConfigForInstance($instance, $configId);
        } catch (HttpExceptionInterface $exception) {
            return $this->mapException($request, $exception);
        }

        if (($config['editable'] ?? false) !== true) {
            return $this->apiError($request, 'FORBIDDEN', $this->translator->trans('gs_api_config_not_editable'), JsonResponse::HTTP_FORBIDDEN);
        }

        $content = (string) $payload['content'];
        if (strlen($content) > self::MAX_CONFIG_BYTES) {
            return $this->apiError($request, 'INVALID_INPUT', $this->translator->trans('gs_api_config_content_too_large'), JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            \App\Module\Gameserver\Application\MinecraftConfigurationPolicy::assertEditable($instance, (string) $config['file_path'], (string) ($config['content'] ?? ''), $content);
        } catch (\InvalidArgumentException $error) {
            return $this->apiError($request, 'INVALID_INPUT', $error->getMessage(), 422);
        }
        $this->storeInstanceOverride($instance, (string) $config['file_path'], $content, [
            'name' => (string) $config['name'],
            'format' => (string) $config['format'],
            'source' => 'instance',
            'scope' => (string) $config['scope'],
            'editable' => (bool) $config['editable'],
        ]);
        $this->entityManager->persist($instance);
        $this->entityManager->flush();

        $updated = $this->resolveConfigForInstance($instance, $configId);

        return $this->apiOk($request, [
            'updated' => true,
            'id' => $updated['id'],
            'etag' => $updated['etag'],
            'size' => $updated['size'],
        ], JsonResponse::HTTP_ACCEPTED);
    }

    #[Route(path: '/api/instances/{id}/configs/{configId}/apply', name: 'customer_instance_configs_envelope_apply', methods: ['POST'])]
    #[Route(path: '/api/v1/customer/instances/{id}/configs/{configId}/apply', name: 'customer_instance_configs_envelope_apply_v1', methods: ['POST'])]
    public function applyConfig(Request $request, int $id, string $configId): JsonResponse
    {
        try {
            $customer = $this->requireCustomer($request);
            $instance = $this->findCustomerInstance($customer, $id);
            if ($this->jobs->findLatestActiveByTypesAndInstanceId([GameserverGameSwitcher::JOB_TYPE], $id) !== null) {
                return $this->apiError($request, 'GAME_SWITCH_BUSY', $this->translator->trans('customer_game_switch_busy', [], 'portal'), JsonResponse::HTTP_CONFLICT);
            }

            $config = $this->resolveConfigForInstance($instance, $configId);
        } catch (HttpExceptionInterface $exception) {
            return $this->mapException($request, $exception);
        }

        $applyPayload = [
            'instance_id' => (string) $instance->getId(),
            'customer_id' => (string) $customer->getId(),
            'agent_id' => $instance->getNode()->getId(),
            'config_id' => (string) $config['id'],
            'config_key' => (string) ($config['config_key'] ?? $config['id']),
            'file_path' => (string) $config['file_path'],
            'install_path' => $instance->getInstallPath(),
            'content' => (string) $config['content'],
            'files' => [['path' => (string) $config['file_path'], 'content' => (string) $config['content'], 'backup' => true]],
        ];
        if (MinecraftCatalogService::channelFromResolver($instance) !== null && $this->payloadBuilder !== null) {
            $applyPayload = array_replace($this->payloadBuilder->buildRuntimePayload($instance), $applyPayload);
        }
        $job = new Job('instance.config.apply', $applyPayload);
        $this->entityManager->persist($job);
        $this->entityManager->flush();

        return $this->apiOk($request, [
            'job_id' => $job->getId(),
            'job_type' => 'instance.config.apply',
            'status' => 'queued',
            'config_id' => (string) $config['id'],
        ], JsonResponse::HTTP_ACCEPTED);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function resolveSettingsConfigsForInstance(Instance $instance): array
    {
        try {
            $template = $instance->getTemplate();
            $gameDefinition = $this->gameDefinitionRepository->findOneBy(['gameKey' => $template->getGameKey()]);
            $schemas = $gameDefinition === null ? [] : $this->configSchemaRepository->findByGameDefinition($gameDefinition);
        } catch (\Throwable) {
            $schemas = [];
        }
        $overrides = $instance->getConfigOverrides();

        $configs = [];
        $knownPaths = [];

        foreach ($schemas as $schema) {
            if (!$schema instanceof ConfigSchema) {
                continue;
            }
            $filePath = $schema->getFilePath();
            $knownPaths[$filePath] = true;
            $override = $overrides[$filePath] ?? null;
            $exists = is_array($override);
            $updatedAt = $exists ? ($override['last_updated_at'] ?? $override['updated_at'] ?? '') : $schema->getUpdatedAt()->format(DATE_ATOM);

            $configs[] = [
                'id' => (string) $schema->getId(),
                'name' => $schema->getName(),
                'config_key' => $schema->getConfigKey(),
                'file_path' => $filePath,
                'scope' => 'template',
                'format' => $schema->getFormat(),
                'editable' => true,
                'exists' => $exists,
                'source' => $exists ? 'instance' : 'template',
                'updated_at' => $updatedAt,
            ];
        }

        $minecraftChannel = MinecraftCatalogService::channelFromResolver($instance);
        if ($minecraftChannel !== null) {
            $managedPath = $minecraftChannel === 'bungeecord' ? 'config.yml' : 'server.properties';
            if (!isset($knownPaths[$managedPath])) {
                $knownPaths[$managedPath] = true;
                $configs[] = [
                    'id' => 'minecraft-managed', 'name' => $managedPath,
                    'config_key' => $managedPath, 'file_path' => $managedPath,
                    'scope' => 'instance', 'format' => $minecraftChannel === 'bungeecord' ? 'yaml' : 'properties',
                    'editable' => true, 'exists' => $instance->getInstalledVersion() !== null,
                    'source' => isset($overrides[$managedPath]) ? 'instance' : 'managed',
                    'updated_at' => '',
                ];
            }
        }

        foreach ($overrides as $filePath => $override) {
            if (isset($knownPaths[$filePath])) {
                continue;
            }

            $formatValue = $override['format'] ?? '';
            $nameValue = $override['name'] ?? '';
            $format = $formatValue !== ''
                ? $formatValue
                : $this->inferFormatFromPath($filePath);
            $name = trim($nameValue) !== ''
                ? trim($nameValue)
                : basename($filePath);

            $configs[] = [
                'id' => $this->instanceConfigIdForPath($filePath),
                'name' => $name,
                'config_key' => $filePath,
                'file_path' => $filePath,
                'scope' => 'instance',
                'format' => $format,
                'editable' => true,
                'exists' => true,
                'source' => 'instance',
                'updated_at' => ($override['last_updated_at'] ?? $override['updated_at'] ?? ''),
            ];
        }

        usort($configs, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $configs;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveConfigForInstance(Instance $instance, string $configId): array
    {
        $configs = $this->resolveSettingsConfigsForInstance($instance);
        foreach ($configs as $config) {
            if ((string) ($config['id'] ?? '') !== $configId) {
                continue;
            }

            $overrides = $instance->getConfigOverrides();
            $filePath = (string) $config['file_path'];
            $override = $overrides[$filePath] ?? null;
            $content = is_array($override) ? ($override['content'] ?? '') : '';
            if (!is_array($override) && MinecraftCatalogService::channelFromResolver($instance) !== null && in_array($filePath, ['server.properties', 'config.yml'], true)) {
                if ($this->fileService === null) { throw new \Symfony\Component\HttpKernel\Exception\HttpException(503, 'Node file service is unavailable.'); }
                try { $remote = $this->fileService->readFileContent($instance, $filePath); $content = $remote['content']; }
                catch (\App\Module\Core\Application\Exception\FileServiceException $error) { throw new \Symfony\Component\HttpKernel\Exception\HttpException(503, 'Cannot read the existing server configuration. No empty replacement has been created.', $error); }
            }
            $etag = hash('sha256', $content);

            return [
                'id' => $config['id'],
                'name' => $config['name'],
                'scope' => $config['scope'],
                'format' => $config['format'],
                'editable' => (bool) $config['editable'],
                'exists' => (bool) $config['exists'],
                'source' => $config['source'],
                'file_path' => $filePath,
                'config_key' => $config['config_key'] ?? $filePath,
                'content' => $content,
                'etag' => $etag,
                'size' => strlen($content),
                'updated_at' => $config['updated_at'] ?? '',
            ];
        }

        throw new NotFoundHttpException($this->translator->trans('gs_api_config_not_found'));
    }

    /**
     * @param array{name?: string, format?: string, source?: string, scope?: string, editable?: bool} $metadata
     */
    private function storeInstanceOverride(Instance $instance, string $filePath, string $content, array $metadata): void
    {
        $instance->setConfigOverride($filePath, $content);
        $overrides = $instance->getConfigOverrides();
        if (!isset($overrides[$filePath])) {
            return;
        }

        foreach (['name', 'format', 'source', 'scope'] as $key) {
            if (isset($metadata[$key]) && is_string($metadata[$key])) {
                $overrides[$filePath][$key] = $metadata[$key];
            }
        }
        if (isset($metadata['editable'])) {
            $overrides[$filePath]['editable'] = $metadata['editable'];
        }

        $instance->setConfigOverrides($overrides);
    }

    private function configPathExists(Instance $instance, string $filePath): bool
    {
        foreach ($this->resolveSettingsConfigsForInstance($instance) as $config) {
            if (($config['file_path'] ?? null) === $filePath) {
                return true;
            }
        }

        return false;
    }

    private function buildInstanceConfigPath(string $name, string $format): string
    {
        $base = strtolower(trim($name));
        $base = preg_replace('/[^a-z0-9._-]+/i', '-', $base) ?? '';
        $base = trim($base, '-.');
        if ($base === '') {
            throw new BadRequestHttpException($this->translator->trans('gs_api_invalid_config_name'));
        }

        $extension = strtolower(trim($format));
        $hasExtension = str_contains($base, '.');
        $filename = $hasExtension ? $base : sprintf('%s.%s', $base, $extension);

        return 'custom/' . $filename;
    }

    private function inferFormatFromPath(string $filePath): string
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        return $this->isSupportedFormat($extension) ? $extension : 'txt';
    }

    private function isSupportedFormat(string $format): bool
    {
        return in_array(strtolower($format), ['txt', 'cfg', 'ini', 'json', 'yaml', 'yml', 'xml', 'properties', 'conf', 'env', 'log'], true);
    }

    private function instanceConfigIdForPath(string $filePath): string
    {
        return 'instance:' . rawurlencode($filePath);
    }



    private function supportsSlots(Instance $instance): bool
    {
        try {
            return $this->gameProfileRepository->findOneByGameKey($instance->getTemplate()->getGameKey()) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    private function safeFindInstanceSchedule(Instance $instance, InstanceScheduleAction $action): ?\App\Module\Core\Domain\Entity\InstanceSchedule
    {
        try {
            return $this->instanceScheduleRepository->findOneByInstanceAndAction($instance, $action);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, bool>
     */
    private function buildCapabilitiesPayload(Instance $instance, bool $supportsSlots): array
    {
        return [
            'supports_auto_backup' => true,
            'supports_auto_restart' => true,
            'supports_auto_update' => true,
            'supports_version_lock' => $instance->getStorageMode() !== GameserverStorageMode::Shared,
            'supports_slots' => $supportsSlots,
        ];
    }

    private function validateTimeInput(string $time, string $fallback): ?string
    {
        $value = trim($time);
        if ($value === '') {
            return $fallback;
        }

        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value)) {
            return null;
        }

        return $value;
    }

    private function timeToCron(string $time): string
    {
        $parts = explode(':', $time, 2);
        $hour = $parts[0];
        $minute = $parts[1] ?? throw new \InvalidArgumentException('Invalid automation time.');

        return sprintf('%d %d * * *', (int) $minute, (int) $hour);
    }

    private function cronToTime(?string $cron, string $fallback): string
    {
        $expression = trim((string) $cron);
        if ($expression === '') {
            return $fallback;
        }

        $parts = preg_split('/\s+/', $expression) ?: [];
        if (count($parts) < 2) {
            return $fallback;
        }

        $minute = $parts[0] ?? '';
        $hour = $parts[1] ?? '';
        if (!ctype_digit($minute) || !ctype_digit($hour)) {
            return $fallback;
        }

        $minuteInt = (int) $minute;
        $hourInt = (int) $hour;
        if ($minuteInt < 0 || $minuteInt > 59 || $hourInt < 0 || $hourInt > 23) {
            return $fallback;
        }

        return sprintf('%02d:%02d', $hourInt, $minuteInt);
    }

    private function requireCustomer(Request $request): User
    {
        $actor = RequestActor::customerTenant($request);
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

    private function mapException(Request $request, HttpExceptionInterface $exception): JsonResponse
    {
        return $this->apiError(
            $request,
            $exception instanceof BadRequestHttpException
                ? 'INVALID_INPUT'
                : ($exception instanceof AccessDeniedHttpException ? 'FORBIDDEN' : ($exception instanceof UnauthorizedHttpException ? 'UNAUTHORIZED' : 'NOT_FOUND')),
            $exception->getMessage() !== '' ? $exception->getMessage() : 'Request failed.',
            $exception->getStatusCode(),
        );
    }

    private function apiOk(Request $request, array $data, int $status = JsonResponse::HTTP_OK): JsonResponse
    {
        return new JsonResponse([
            'ok' => true,
            'data' => $data,
            'request_id' => $this->resolveRequestId($request),
        ], $status);
    }

    private function apiError(Request $request, string $errorCode, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'ok' => false,
            'error_code' => $errorCode,
            'message' => $message,
            'request_id' => $this->resolveRequestId($request),
        ], $status);
    }

    private function resolveRequestId(Request $request): string
    {
        $header = $request->headers->get('X-Request-ID');
        return trim($header !== null && $header !== '' ? $header : ScalarValue::text($request->attributes->get('request_id')));
    }
}
