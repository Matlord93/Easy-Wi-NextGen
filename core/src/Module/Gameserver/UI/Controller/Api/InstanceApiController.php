<?php

declare(strict_types=1);

namespace App\Module\Gameserver\UI\Controller\Api;

use App\Repository\QueryParameter;
use App\Infrastructure\Http\RequestActor;
use App\Infrastructure\Http\ApiReadPage;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\DiskEnforcementService;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\InstanceSchedule;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\ShopOrder;
use App\Module\Core\Domain\Entity\ShopRental;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\GameServerInstallPathManager;
use App\Module\Gameserver\Application\OpnsenseEndpoints;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Application\PortLeaseManagerInterface;
use App\Module\Ports\Domain\Entity\PortAllocation;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Infrastructure\Repository\PortBlockRepositoryInterface;
use App\Module\Ports\Infrastructure\Repository\PortPoolRepositoryInterface;
use App\Repository\AgentRepositoryInterface;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\InstanceScheduleRepository;
use App\Repository\JobRepositoryInterface;
use App\Module\Gameserver\Application\GameserverGameSwitcher;
use App\Repository\TemplateRepository;
use App\Repository\UserRepositoryInterface;
use Cron\CronExpression;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class InstanceApiController
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly TemplateRepository $templateRepository,
        private readonly AgentRepositoryInterface $agentRepository,
        private readonly InstanceRepositoryInterface $instanceRepository,
        private readonly InstanceScheduleRepository $instanceScheduleRepository,
        private readonly PortBlockRepositoryInterface $portBlockRepository,
        private readonly PortPoolRepositoryInterface $portPoolRepository,
        private readonly PortLeaseManagerInterface $portLeaseManager,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly DiskEnforcementService $diskEnforcementService,
        private readonly AppSettingsServiceInterface $appSettingsService,
        private readonly EntityManagerInterface $entityManager,
        private readonly GameServerInstallPathManager $installPathManager,
        private readonly TranslatorInterface $translator,
        private readonly OpnsenseEndpoints $opnsenseEndpoints,
        private readonly JobRepositoryInterface $jobs,
        private readonly ?\App\Module\Gameserver\Application\MinecraftCatalogService $minecraftCatalog = null,
        private readonly ?\App\Module\Gameserver\Application\MinecraftPortReservations $minecraftReservations = null,
    ) {
    }

    #[Route(path: '/api/admin/instances', name: 'admin_instances_create_api', methods: ['POST'])]
    #[Route(path: '/api/v1/admin/instances', name: 'admin_instances_create_api_v1', methods: ['POST'])]
    public function createInstance(Request $request): JsonResponse
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) { return $this->createWithReservedPorts($request); }
        $input = $request->toArray();
        try { return $this->entityManager->wrapInTransaction(function () use ($request, $input): JsonResponse {
            // Serialize creation per node before reading free port ranges.
            if (trim((string) ($input['node_id'] ?? '')) === '') { return $this->createWithReservedPorts($request); }
            $this->entityManager->find(Agent::class, (string) ($input['node_id'] ?? ''), \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $response = $this->createWithReservedPorts($request);
            if ($response->getStatusCode() >= 400) { throw new \App\Module\Ports\Application\PortAllocationAborted($response); }
            return $response;
        }); }
        catch (\App\Module\Ports\Application\PortAllocationAborted $error) {
            if (!$error->response instanceof JsonResponse) { throw $error; }
            return $error->response;
        }
        catch (\App\Module\Ports\Application\PortCheckUnavailable $error) { return new JsonResponse(['error'=>$error->getMessage()],503); }
    }

    private function createWithReservedPorts(Request $request): JsonResponse
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new JsonResponse(['error' => $this->translator->trans('error_unauthorized')], JsonResponse::HTTP_UNAUTHORIZED);
        }

        $payload = $request->toArray();
        $customerId = is_scalar($payload['customer_id'] ?? null) ? (string) $payload['customer_id'] : null;
        $templateId = is_scalar($payload['template_id'] ?? null) ? (string) $payload['template_id'] : null;
        $nodeId = (string) ($payload['node_id'] ?? '');
        $cpuLimitValue = $payload['cpu_limit'] ?? null;
        $ramLimitValue = $payload['ram_limit'] ?? null;
        $diskLimitValue = $payload['disk_limit'] ?? null;
        $portBlockId = is_scalar($payload['port_block_id'] ?? null) ? (string) $payload['port_block_id'] : null;
        $maxSlotsValue = $payload['max_slots'] ?? null;
        $currentSlotsValue = $payload['current_slots'] ?? null;
        $instanceBaseDir = trim((string) ($payload['instance_base_dir'] ?? ''));

        if ($customerId === null || $templateId === null || $nodeId === '' || $cpuLimitValue === null || $ramLimitValue === null || $diskLimitValue === null) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_missing_required_fields')], JsonResponse::HTTP_BAD_REQUEST);
        }

        if (!is_numeric($cpuLimitValue) || !is_numeric($ramLimitValue) || !is_numeric($diskLimitValue)) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_limits_must_be_numeric')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $cpuLimit = (int) $cpuLimitValue;
        $ramLimit = (int) $ramLimitValue;
        $diskLimit = (int) $diskLimitValue;

        if ($cpuLimit <= 0 || $ramLimit <= 0 || $diskLimit <= 0) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_limits_must_be_positive')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $minSlots = $this->appSettingsService->getGameserverMinSlots();
        $maxSlotsLimit = $this->appSettingsService->getGameserverMaxSlots();
        $defaultSlots = $this->appSettingsService->getGameserverDefaultSlots();
        $defaultSlots = max($minSlots, min($defaultSlots, $maxSlotsLimit));

        $maxSlots = $maxSlotsLimit;
        if ($maxSlotsValue !== null && $maxSlotsValue !== '') {
            if (!is_numeric($maxSlotsValue)) {
                return new JsonResponse(['error' => $this->translator->trans('gs_api_max_slots_must_be_numeric')], JsonResponse::HTTP_BAD_REQUEST);
            }
            $maxSlots = (int) $maxSlotsValue;
        }

        $currentSlots = $defaultSlots;
        if ($currentSlotsValue !== null && $currentSlotsValue !== '') {
            if (!is_numeric($currentSlotsValue)) {
                return new JsonResponse(['error' => $this->translator->trans('gs_api_current_slots_must_be_numeric')], JsonResponse::HTTP_BAD_REQUEST);
            }
            $currentSlots = (int) $currentSlotsValue;
        }

        if ($maxSlots < $minSlots) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_max_slots_min_error')], JsonResponse::HTTP_BAD_REQUEST);
        }

        if ($maxSlots > $maxSlotsLimit) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_max_slots_exceed_limit')], JsonResponse::HTTP_BAD_REQUEST);
        }

        if ($currentSlots < $minSlots || $currentSlots > $maxSlots) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_current_slots_out_of_range')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $customer = $this->userRepository->find($customerId);
        if ($customer === null || $customer->getType() !== UserType::Customer) {
            return new JsonResponse(['error' => $this->translator->trans('error_customer_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        $template = $this->templateRepository->find($templateId);
        if ($template === null) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_template_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        $node = $this->agentRepository->find($nodeId);
        if ($node === null) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_node_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        if ($instanceBaseDir === '') {
            $instanceBaseDir = $this->resolveDefaultInstanceBaseDir($node);
        }
        if (!$this->isAbsolutePath($instanceBaseDir)) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_instance_base_dir_not_absolute')], JsonResponse::HTTP_BAD_REQUEST);
        }
        if (!$this->isTemplateSupportedOnNode($template->getSupportedOs(), $node)) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_template_os_not_supported')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $blockMessage = $this->diskEnforcementService->guardNodeProvisioning($node, new \DateTimeImmutable());
        if ($blockMessage !== null) {
            return new JsonResponse(['error' => $blockMessage], JsonResponse::HTTP_BAD_REQUEST);
        }

        $portBlock = null;
        if ($portBlockId !== null && $portBlockId !== '') {
            $portBlock = $this->portBlockRepository->find($portBlockId);
            if ($portBlock === null) {
                return new JsonResponse(['error' => $this->translator->trans('gs_api_port_block_not_found')], JsonResponse::HTTP_NOT_FOUND);
            }
            if ($portBlock->getCustomer()->getId() !== $customer->getId()) {
                return new JsonResponse(['error' => $this->translator->trans('gs_api_port_block_not_belongs_to_customer')], JsonResponse::HTTP_FORBIDDEN);
            }
            if ($portBlock->getInstance() !== null) {
                return new JsonResponse(['error' => $this->translator->trans('gs_api_port_block_already_assigned')], JsonResponse::HTTP_CONFLICT);
            }
            if ($portBlock->getPool()->getNode()->getId() !== $node->getId()) {
                return new JsonResponse(['error' => $this->translator->trans('gs_api_port_block_not_belongs_to_node')], JsonResponse::HTTP_BAD_REQUEST);
            }
        }

        $minecraftPortSettings = \App\Module\Gameserver\Application\MinecraftPortPlan::settings($template, (bool) ($payload['minecraft_rcon'] ?? false), (bool) ($payload['minecraft_query'] ?? false));
        $requiredPorts = \App\Module\Gameserver\Application\MinecraftPortPlan::definitions($template, $minecraftPortSettings, GameserverStorageMode::Dedicated);
        $requiredCount = count($requiredPorts);

        if ($portBlock !== null) {
            try { $this->portLeaseManager->assertAssignable($portBlock,$template); }
            catch (\App\Module\Ports\Application\PortCheckUnavailable $error) { throw $error; }
            catch (\RuntimeException $error) { return new JsonResponse(['error'=>$error->getMessage()],409); }
        }
        if ($portBlock === null && $requiredCount > 0) {
            $portBlock = $this->allocatePortBlock($node, $customer, $requiredCount, $template);
            if ($portBlock === null) {
                return new JsonResponse(['error' => $this->translator->trans('gs_api_no_free_port_blocks')], JsonResponse::HTTP_BAD_REQUEST);
            }
        }

        $instance = new Instance(
            $customer,
            $template,
            $node,
            $cpuLimit,
            $ramLimit,
            $diskLimit,
            $portBlock?->getId(),
            InstanceStatus::PendingSetup,
            InstanceUpdatePolicy::Manual,
        );

        $instance->setInstanceBaseDir($instanceBaseDir);
        $instance->setStorageMode(GameserverStorageMode::Dedicated);
        $instance->setSetupVars($minecraftPortSettings);
        try { $this->minecraftCatalog?->pinSelection($instance, (string) ($payload['minecraft_version'] ?? ''), (string) ($payload['minecraft_build'] ?? '')); }
        catch (\InvalidArgumentException $error) { return new JsonResponse(['error' => $error->getMessage()], 422); }
        if ($this->minecraftCatalog?->channelFromResolver($instance) === 'bungeecord') {
            $backend = trim((string) ($payload['bungee_backend'] ?? ''));
            if (!preg_match('/^(?:[A-Za-z0-9.-]+|\[[0-9a-fA-F:]+\]):([0-9]{1,5})$/', $backend, $match) || (int) $match[1] < 1 || (int) $match[1] > 65535) { return new JsonResponse(['error' => 'BungeeCord backend must be host:port.'], 422); }
            $instance->setSetupVars(array_replace($instance->getSetupVars(), ['BUNGEE_BACKEND' => $backend]));
        }
        $instance->setSlots($currentSlots);
        $instance->setMaxSlots($maxSlots);
        $instance->setCurrentSlots($currentSlots);

        $this->entityManager->persist($instance);
        if ($portBlock !== null && $this->minecraftCatalog?->channelFromResolver($instance) !== null) {
            $ports = $portBlock->getPorts(); $reservations = [];
            foreach ($requiredPorts as $index => $definition) {
                if (isset($ports[$index])) { $reservations[] = ['role' => $definition['name'], 'protocol' => $definition['protocol'], 'port' => $ports[$index]]; }
            }
            $this->minecraftReservations?->reserve($instance, $reservations);
        }

        if ($portBlock !== null) {
            $this->entityManager->persist($portBlock);
        }
        $this->entityManager->flush();
        $this->installPathManager->ensureInstallPath($instance);

        if ($portBlock !== null) {
            $portBlock->assignInstance($instance);
            $this->entityManager->persist($portBlock);
            $this->auditLogger->log($actor, 'port_block.assigned', [
                'port_block_id' => $portBlock->getId(),
                'instance_id' => $instance->getId(),
            'install_path' => $instance->getInstallPath(),
                'customer_id' => $customer->getId(),
            ]);
        }

        $firewallJob = null;
        if ($portBlock !== null) {
            $ports = $portBlock->getPorts();
            if ($ports !== []) {
                $firewallJob = new Job('firewall.open_ports', [
                    'agent_id' => $node->getId(),
                    'instance_id' => (string) $instance->getId(),
                    'port_block_id' => $portBlock->getId(),
                    'ports' => implode(',', array_map('strval', $ports)),
                ]);
                $this->entityManager->persist($firewallJob);
            }
        }

        $this->auditLogger->log($actor, 'instance.created', [
            'instance_id' => $instance->getId(),
            'install_path' => $instance->getInstallPath(),
            'customer_id' => $customer->getId(),
            'template_id' => $template->getId(),
            'node_id' => $node->getId(),
            'cpu_limit' => $cpuLimit,
            'ram_limit' => $ramLimit,
            'disk_limit' => $diskLimit,
            'port_block_id' => $instance->getPortBlockId(),
            'firewall_job_id' => $firewallJob?->getId(),
        ]);

        $this->entityManager->flush();

        return new JsonResponse([
            'id' => $instance->getId(),
            'customer_id' => $customer->getId(),
            'template_id' => $template->getId(),
            'node_id' => $node->getId(),
            'cpu_limit' => $instance->getCpuLimit(),
            'ram_limit' => $instance->getRamLimit(),
            'disk_limit' => $instance->getDiskLimit(),
            'port_block_id' => $instance->getPortBlockId(),
            'status' => $instance->getStatus()->value,
            'install_path' => $instance->getInstallPath(),
        ], JsonResponse::HTTP_CREATED);
    }

    private function allocatePortBlock(Agent $node, User $customer, int $requiredCount, Template $template): ?PortBlock
    {
        if ($requiredCount <= 0) {
            return null;
        }

        $pools = \App\Module\Ports\Application\GamePortPoolPolicy::select($this->portPoolRepository->findBy(['node' => $node]),$template);
        foreach ($pools as $pool) {
            try {
                return $this->portLeaseManager->allocateBlock($pool, $customer, $requiredCount);
            } catch (\RuntimeException $error) {
                if ($error instanceof \App\Module\Ports\Application\PortCheckUnavailable) { throw $error; }
                continue;
            }
        }

        return null;
    }

    private function resolveDefaultInstanceBaseDir(Agent $node): string
    {
        $nodeOs = $this->resolveNodeOs($node);
        if ($nodeOs === 'windows') {
            return 'C:\\Gameserver';
        }

        if ($nodeOs === 'linux') {
            return '/home';
        }

        return $this->appSettingsService->getInstanceBaseDir();
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[a-zA-Z]:\\\\/', $path) === 1;
    }

    private function resolveNodeOs(Agent $node): ?string
    {
        $metadata = $node->getMetadata();
        $metadataOs = is_array($metadata) ? strtolower(trim((string) ($metadata['os'] ?? ''))) : '';
        if ($metadataOs !== '') {
            return $metadataOs;
        }

        $stats = $node->getLastHeartbeatStats();
        $statsOs = is_array($stats) ? strtolower(trim((string) ($stats['os'] ?? ''))) : '';

        return $statsOs !== '' ? $statsOs : null;
    }

    /**
     * @param array<array-key, mixed> $supportedOs
     */
    private function isTemplateSupportedOnNode(array $supportedOs, Agent $node): bool
    {
        $normalizedOs = array_values(array_filter(array_map(static fn (mixed $value): string => strtolower(trim((string) $value)), $supportedOs)));
        if ($normalizedOs === []) {
            return true;
        }

        $nodeOs = $this->resolveNodeOs($node);
        if ($nodeOs === null) {
            return true;
        }

        return in_array($nodeOs, $normalizedOs, true);
    }

    #[Route(path: '/api/admin/instances/{id}', name: 'admin_instances_delete', methods: ['DELETE'])]
    #[Route(path: '/api/v1/admin/instances/{id}', name: 'admin_instances_delete_v1', methods: ['DELETE'])]
    public function deleteInstance(Request $request, int $id): JsonResponse
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new JsonResponse(['error' => $this->translator->trans('error_unauthorized')], JsonResponse::HTTP_UNAUTHORIZED);
        }

        $instance = $this->instanceRepository->find($id);
        if ($instance === null) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_instance_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }
        if ($this->jobs->findLatestActiveByTypesAndInstanceId([GameserverGameSwitcher::JOB_TYPE], $id) !== null) {
            return new JsonResponse(['error' => $this->translator->trans('customer_game_switch_busy', [], 'portal')], JsonResponse::HTTP_CONFLICT);
        }

        $portBlock = null;
        if ($instance->getPortBlockId() !== null) {
            $portBlock = $this->portBlockRepository->find($instance->getPortBlockId());
            if ($portBlock !== null && $portBlock->getInstance()?->getId() === $instance->getId()) {
                $this->entityManager->remove($portBlock);
                $this->auditLogger->log($actor, 'port_block.deleted_with_instance', [
                    'port_block_id' => $portBlock->getId(),
                    'instance_id' => $instance->getId(),
                    'install_path' => $instance->getInstallPath(),
                    'customer_id' => $instance->getCustomer()->getId(),
                ]);
            }
        }

        $deleteJob = new Job('instance.delete', [
            'agent_id' => $instance->getNode()->getId(),
            'instance_id' => (string) $instance->getId(),
            'customer_id' => (string) $instance->getCustomer()->getId(),
            'install_path' => $instance->getGameSwitchRoot() ?? $instance->getInstallPath(),
            'base_dir' => $instance->getInstanceBaseDir(),
        ]);
        $this->entityManager->persist($deleteJob);
        $this->removeDependentRecords($instance);
        $this->entityManager->remove($instance);

        $job = null;
        if ($portBlock !== null) {
            $ports = $portBlock->getPorts();
            if ($ports !== []) {
                $job = new Job('firewall.close_ports', [
                    'agent_id' => $instance->getNode()->getId(),
                    'instance_id' => (string) $instance->getId(),
                    'port_block_id' => $portBlock->getId(),
                    'ports' => implode(',', array_map('strval', $ports)),
                ]);
                $this->entityManager->persist($job);
            }
        }

        $this->auditLogger->log($actor, 'instance.deleted', [
            'instance_id' => $instance->getId(),
            'install_path' => $instance->getInstallPath(),
            'customer_id' => $instance->getCustomer()->getId(),
            'template_id' => $instance->getTemplate()->getId(),
            'node_id' => $instance->getNode()->getId(),
            'port_block_id' => $instance->getPortBlockId(),
            'firewall_job_id' => $job?->getId(),
            'delete_job_id' => $deleteJob->getId(),
        ]);

        $this->entityManager->flush();

        return new JsonResponse(['status' => 'deleted']);
    }

    private function removeDependentRecords(Instance $instance): void
    {
        $this->entityManager->createQuery(sprintf('DELETE FROM %s schedule WHERE schedule.instance = :instance', InstanceSchedule::class))
            ->setParameter('instance', QueryParameter::entityId($instance->getId(), \App\Module\Core\Domain\Entity\Instance::class))
            ->execute();

        $this->entityManager->createQuery(sprintf('DELETE FROM %s allocation WHERE allocation.instance = :instance', PortAllocation::class))
            ->setParameter('instance', QueryParameter::entityId($instance->getId(), \App\Module\Core\Domain\Entity\Instance::class))
            ->execute();

        $this->entityManager->createQuery(sprintf('DELETE FROM %s rental WHERE rental.instance = :instance', ShopRental::class))
            ->setParameter('instance', QueryParameter::entityId($instance->getId(), \App\Module\Core\Domain\Entity\Instance::class))
            ->execute();

        $this->entityManager->createQuery(sprintf('UPDATE %s shopOrder SET shopOrder.instance = null WHERE shopOrder.instance = :instance', ShopOrder::class))
            ->setParameter('instance', QueryParameter::entityId($instance->getId(), \App\Module\Core\Domain\Entity\Instance::class))
            ->execute();
    }

    #[Route(path: '/api/admin/instances/{id}/update-settings', name: 'admin_instances_update_settings', methods: ['POST'])]
    #[Route(path: '/api/v1/admin/instances/{id}/update-settings', name: 'admin_instances_update_settings_v1', methods: ['POST'])]
    public function updateInstanceSettings(Request $request, int $id): JsonResponse
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new JsonResponse(['error' => $this->translator->trans('error_unauthorized')], JsonResponse::HTTP_UNAUTHORIZED);
        }

        $instance = $this->instanceRepository->find($id);
        if ($instance === null) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_instance_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        $payload = $request->toArray();
        $sharedStorage = $instance->getStorageMode() === GameserverStorageMode::Shared;
        $updateAutomation = !$sharedStorage || array_key_exists('update_policy', $payload)
            || array_key_exists('cron_expression', $payload) || array_key_exists('time_zone', $payload);
        $policyRaw = (string) ($payload['update_policy'] ?? ($updateAutomation ? InstanceUpdatePolicy::Manual->value : $instance->getUpdatePolicy()->value));
        $lockedBuildId = trim((string) ($payload['locked_build_id'] ?? ''));
        $lockedVersion = trim((string) ($payload['locked_version'] ?? ''));
        $cronExpression = trim((string) ($payload['cron_expression'] ?? ''));
        $timeZone = trim((string) ($payload['time_zone'] ?? 'UTC'));

        if ($sharedStorage && ($lockedVersion !== '' || $lockedBuildId !== '')) {
            return new JsonResponse(['error' => $this->translator->trans('customer_instance_version_lock_shared_unsupported', [], 'portal')], JsonResponse::HTTP_CONFLICT);
        }

        $policy = InstanceUpdatePolicy::tryFrom($policyRaw);
        if ($policy === null) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_invalid_update_policy')], JsonResponse::HTTP_BAD_REQUEST);
        }

        if ($updateAutomation && $policy === InstanceUpdatePolicy::Auto && $cronExpression === '') {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_auto_updates_require_cron')], JsonResponse::HTTP_BAD_REQUEST);
        }

        if ($updateAutomation && $policy === InstanceUpdatePolicy::Auto && !CronExpression::isValidExpression($cronExpression)) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_invalid_cron_expression')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $timeZone = $timeZone === '' ? 'UTC' : $timeZone;
        try {
            new \DateTimeZone($timeZone);
        } catch (\Exception) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_invalid_timezone')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $channel = $this->minecraftCatalog?->channelFromResolver($instance);
        if ($channel !== null && $this->minecraftCatalog !== null && ($error = $this->minecraftCatalog->validateSelection($channel, $lockedVersion, $lockedBuildId)) !== null) { return new JsonResponse(['error' => $error], 422); }
        if ($updateAutomation) {
            $instance->setUpdatePolicy($policy);
        }
        if (!$sharedStorage || array_key_exists('locked_build_id', $payload)) {
            $instance->setLockedBuildId($lockedBuildId !== '' ? $lockedBuildId : null);
        }
        if (!$sharedStorage || array_key_exists('locked_version', $payload)) {
            $instance->setLockedVersion($lockedVersion !== '' ? $lockedVersion : null);
        }
        $this->entityManager->persist($instance);

        $schedule = $this->instanceScheduleRepository->findOneByInstanceAndAction($instance, \App\Module\Core\Domain\Enum\InstanceScheduleAction::Update);
        if ($updateAutomation && $policy === InstanceUpdatePolicy::Auto) {
            if ($schedule === null) {
                $schedule = new \App\Module\Core\Domain\Entity\InstanceSchedule(
                    $instance,
                    $instance->getCustomer(),
                    \App\Module\Core\Domain\Enum\InstanceScheduleAction::Update,
                    $cronExpression,
                    $timeZone,
                    true,
                );
            } else {
                $schedule->update(\App\Module\Core\Domain\Enum\InstanceScheduleAction::Update, $cronExpression, $timeZone, true);
            }
            $this->entityManager->persist($schedule);
        } elseif ($updateAutomation && $schedule !== null) {
            $schedule->update(\App\Module\Core\Domain\Enum\InstanceScheduleAction::Update, $schedule->getCronExpression(), $schedule->getTimeZone(), false);
            $this->entityManager->persist($schedule);
        }

        $this->auditLogger->log($actor, 'instance.update.settings_overridden', [
            'instance_id' => $instance->getId(),
            'install_path' => $instance->getInstallPath(),
            'customer_id' => $instance->getCustomer()->getId(),
            'policy' => $policy->value,
            'locked_build_id' => $instance->getLockedBuildId(),
            'locked_version' => $instance->getLockedVersion(),
            'cron_expression' => $schedule?->getCronExpression(),
            'time_zone' => $schedule?->getTimeZone(),
            'schedule_enabled' => $schedule?->isEnabled(),
        ]);

        $this->entityManager->flush();

        return new JsonResponse([
            'status' => 'updated',
            'instance_id' => $instance->getId(),
            'install_path' => $instance->getInstallPath(),
            'policy' => $instance->getUpdatePolicy()->value,
            'locked_build_id' => $instance->getLockedBuildId(),
            'locked_version' => $instance->getLockedVersion(),
            'cron_expression' => $schedule?->getCronExpression(),
            'time_zone' => $schedule?->getTimeZone(),
            'schedule_enabled' => $schedule?->isEnabled(),
        ]);
    }

    #[Route(path: '/api/instances', name: 'customer_instances_api', methods: ['GET'])]
    #[Route(path: '/api/v1/customer/instances', name: 'customer_instances_api_v1', methods: ['GET'])]
    public function listInstances(Request $request): JsonResponse
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || $actor->getType() !== UserType::Customer) {
            return new JsonResponse(['error' => $this->translator->trans('error_unauthorized')], JsonResponse::HTTP_UNAUTHORIZED);
        }

        $page = ApiReadPage::forToken($request);
        if ($page !== null) {
            $instances = $this->instanceRepository->findBy(['customer' => $actor], ['id' => 'DESC'], $page->limit + 1, $page->offset);
            $rows = [];
            foreach (array_slice($instances, 0, $page->limit) as $instance) {
                $rows[] = [
                    'id' => $instance->getId(),
                    'name' => $instance->getServerName() ?? $instance->getTemplate()->getDisplayName(),
                    'game_key' => $instance->getTemplate()->getGameKey(),
                    'status' => $instance->getStatus()->value,
                    'cpu_limit' => $instance->getCpuLimit(),
                    'ram_limit' => $instance->getRamLimit(),
                    'disk_limit' => $instance->getDiskLimit(),
                ];
            }

            return new JsonResponse(['instances' => $rows, 'next_offset' => $page->nextOffset(count($instances))]);
        }

        $instances = $this->instanceRepository->findByCustomer($actor);
        $payload = [];

        foreach ($instances as $instance) {
            $node = $instance->getNode();
            $template = $instance->getTemplate();
            $public = $this->opnsenseEndpoints->customerEndpoint($instance);
            $host = $public === null ? $node->getLastHeartbeatIp() : $public['host'];
            $port = $public === null ? $instance->getAssignedPort() : $public['port'];
            $gameAddress = ($host !== null && $port !== null && $port > 0) ? sprintf('%s:%d', $host, $port) : null;
            $payload[] = [
                'id' => $instance->getId(),
                'template' => [
                    'id' => $template->getId(),
                    'name' => $template->getGameKey(),
                    'game_key' => $template->getGameKey(),
                ],
                'node' => [
                    'id' => $node->getId(),
                    'name' => $node->getName(),
                ],
                'hostname' => $instance->getServerName(),
                'game_address' => $gameAddress,
                'cpu_limit' => $instance->getCpuLimit(),
                'ram_limit' => $instance->getRamLimit(),
                'disk_limit' => $instance->getDiskLimit(),
                'port_block_id' => $instance->getPortBlockId(),
                'status' => $instance->getStatus()->value,
                'install_path' => $instance->getInstallPath(),
            ];
        }

        return new JsonResponse(['instances' => $payload]);
    }

}
