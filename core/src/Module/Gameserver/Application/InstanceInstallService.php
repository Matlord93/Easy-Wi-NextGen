<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\ScalarValue;
use App\Module\Core\Application\SetupChecker;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Gameserver\Application\Configuration\GameSetupProfiles;
use App\Module\Gameserver\Application\Configuration\SourceServerSetup;
use App\Module\Gameserver\Application\Configuration\ValheimServerSetup;
use App\Module\Gameserver\Application\Configuration\VRisingWineConfiguration;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Application\PortLeaseManagerInterface;
use App\Module\Ports\Infrastructure\Repository\PortBlockRepositoryInterface;
use App\Module\Ports\Infrastructure\Repository\PortPoolRepositoryInterface;
use App\Repository\SharedStorageTemplateLocatorInterface;
use Doctrine\ORM\EntityManagerInterface;

final class InstanceInstallService
{
    public function __construct(
        private readonly SetupChecker $setupChecker,
        private readonly PortPoolRepositoryInterface $portPoolRepository,
        private readonly PortBlockRepositoryInterface $portBlockRepository,
        private readonly PortLeaseManagerInterface $portLeaseManager,
        private readonly TemplateInstallResolverInterface $templateInstallResolver,
        private readonly SharedStorageTemplateLocatorInterface $templateRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ?InstanceJobPayloadBuilder $managedPayloadBuilder = null,
        private readonly ?MinecraftPortReservations $minecraftReservations = null,
        private readonly GameserverDepotCache $depotCache = new GameserverDepotCache(),
    ) {
    }

    /**
     * @return array{is_ready: bool, error_code?: string, missing?: array<int, array{key: string, label:
     * string, type: string}>}
     */
    public function getInstallStatus(Instance $instance): array
    {
        if ($instance->getStatus() === InstanceStatus::Suspended) {
            return ['is_ready' => false, 'error_code' => 'INSTANCE_SUSPENDED'];
        }

        $status = $this->setupChecker->getSetupStatus($instance);
        if (!$status['is_ready']) {
            return [
                'is_ready' => false,
                'error_code' => $this->resolveMissingRequirementErrorCode($instance, $status['missing']),
                'missing' => $status['missing'],
            ];
        }

        $nodeId = $instance->getNode()->getId();
        if ('' === trim($nodeId)) {
            return [
                'is_ready' => false,
                'error_code' => 'NODE_NOT_SET',
            ];
        }

        if (null !== $this->managedPayloadBuilder && null !== MinecraftCatalogService::channelFromResolver($instance) && 'windows' !== $this->resolveNodeOs($instance->getNode()) && ($instance->getNode()->getMetadata()['minecraft_managed_install'] ?? false) !== true) {
            return ['is_ready' => false, 'error_code' => 'MINECRAFT_AGENT_UPDATE_REQUIRED'];
        }

        $supportedOs = $instance->getTemplate()->getSupportedOs();
        $nodeOs = $this->resolveNodeOs($instance->getNode());
        if (null === $nodeOs || !in_array($nodeOs, $supportedOs, true)) {
            return [
                'is_ready' => false,
                'error_code' => 'TEMPLATE_OS_MISMATCH',
            ];
        }
        if (!$this->hasBookedStorage($instance)) {
            return ['is_ready' => false, 'error_code' => 'GAMESERVER_SHARED_STORAGE_UNAVAILABLE'];
        }

        return [
            'is_ready' => true,
        ];
    }

    public function hasBookedStorage(Instance $instance): bool
    {
        return $instance->getStorageMode() !== GameserverStorageMode::Shared
            || $this->depotCache->supportsSharedStorage($instance->getNode(), $instance->getTemplate(), $instance->getInstanceBaseDir() ?? '', $instance->getInstallPath());
    }

    /**
     * @param array<int, array{key: string, label: string, type: string}> $missing
     */
    private function resolveMissingRequirementErrorCode(Instance $instance, array $missing): string
    {
        if ([] === $missing) {
            return 'MISSING_REQUIREMENTS';
        }

        $requirements = $this->setupChecker->getRequirements($instance->getTemplate());
        $scopes = [
            'var' => $this->buildRequirementScopeMap($requirements['vars']),
            'secret' => $this->buildRequirementScopeMap($requirements['secrets']),
        ];

        $hasCustomerRequirement = false;
        foreach ($missing as $entry) {
            $type = $entry['type'];
            $key = $entry['key'];
            $scope = $scopes[$type][$key] ?? null;
            if ('admin_only' !== $scope) {
                $hasCustomerRequirement = true;
                break;
            }
        }

        return $hasCustomerRequirement ? 'MISSING_REQUIREMENTS' : 'INSTALL_APPROVAL_REQUIRED';
    }

    /**
     * @param array<int, array<string, mixed>> $requirements
     *
     * @return array<string, string>
     */
    private function buildRequirementScopeMap(array $requirements): array
    {
        $map = [];
        foreach ($requirements as $entry) {
            $key = (string) ($entry['key'] ?? '');
            if ('' === $key) {
                continue;
            }
            $map[$key] = (string) ($entry['scope'] ?? 'customer_allowed');
        }

        return $map;
    }

    /**
     * @return array{ok: bool, error_code?: string, message?: string, missing?: array<int, array{key:
     * string, label: string, type: string}>, payload?: array<string, mixed>}
     */
    public function prepareInstall(Instance $instance, bool $useSharedStorage = false): array
    {
        $status = $this->getInstallStatus($instance);
        if (!$status['is_ready']) {
            return [
                'ok' => false,
                'error_code' => $status['error_code'] ?? 'MISSING_REQUIREMENTS',
                'missing' => $status['missing'] ?? [],
            ];
        }

        $envVars = $this->buildEnvVars($instance);
        $recipe = $this->depotCache->recipeFor($instance, $envVars);
        if ($recipe === null && $instance->getStorageMode() === GameserverStorageMode::Shared) {
            return ['ok' => false, 'error_code' => 'GAMESERVER_SHARED_STORAGE_UNAVAILABLE'];
        }

        try {
            $portAllocation = $this->allocateDefaultPorts($instance);
        } catch (\RuntimeException) {
            return [
                'ok' => false,
                'error_code' => 'NO_PORTS_AVAILABLE',
            ];
        }

        try {
            $installCommand = $this->templateInstallResolver->resolveInstallCommand($instance);
        } catch (\RuntimeException) {
            return [
                'ok' => false,
                'error_code' => 'INSTALL_COMMAND_RESOLUTION_FAILED',
            ];
        }

        if ('' === trim($installCommand)) {
            return [
                'ok' => false,
                'error_code' => 'INSTALL_COMMAND_MISSING',
            ];
        }

        $startParams = ValheimServerSetup::parameters($instance, SourceServerSetup::parameters($instance));
        $wineStartParams = VRisingWineConfiguration::startupParameters($instance, $startParams);
        $useVRisingWine = $wineStartParams !== $startParams;
        $startParams = trim(GameSetupProfiles::sharedDepotStartupParameters($instance, $wineStartParams, $portAllocation['reservations']));
        if ('' === $startParams) {
            return [
                'ok' => false,
                'error_code' => 'START_PARAMS_MISSING',
            ];
        }

        $payload = [
            'install_command' => $installCommand,
            'start_params' => $startParams,
            'gameserver_storage_mode' => $instance->getStorageMode()->value,
            'ports' => $portAllocation['ports'],
            'port_reservations' => $portAllocation['reservations'],
            'env_vars' => $envVars,
            'secrets' => $this->buildSecretPlaceholders($instance),
            'port_block_id' => $portAllocation['port_block_id'],
        ] + WineSharedConfiguration::payload($instance) + $this->depotCache->dedicatedArchivePayload(
            $instance,
            $envVars,
            $instance->getLockedVersion() !== null || $instance->getLockedBuildId() !== null,
        );
        if (null !== ($installPath = $instance->getInstallPath())) {
            $payload['install_path'] = $installPath;
        }
        if (null !== ($baseDir = $instance->getInstanceBaseDir())) {
            $payload['base_dir'] = $baseDir;
        }

        if (SevenDaysToDiePorts::usesDefaultConfig($instance->getTemplate())) {
            $payload['game_key'] = $instance->getTemplate()->getGameKey();
            $payload['seven_days_to_die_managed_ports'] = 'true';
        }
        if (FiveMSharedConfiguration::usesManagedStartup($instance)) {
            $payload['five_m_managed_config'] = 'true';
        }
        if (WindroseSharedConfiguration::usesManagedStartup($instance)) {
            $payload['windrose_managed_config'] = 'true';
        } elseif (WindroseSharedConfiguration::usesWineStartup($instance)) {
            $payload['windrose_wine_managed_config'] = 'true';
        }
        if (BohemiaSharedConfiguration::usesManagedStartup($instance)) {
            $payload['bohemia_shared_config'] = 'true';
            $payload['bohemia_player_limit'] = (string) $instance->getCurrentSlots();
        }

        if (null !== $this->managedPayloadBuilder && str_starts_with((string) ($instance->getTemplate()->getInstallResolver()['type'] ?? ''), 'minecraft') || (null !== $this->managedPayloadBuilder && ($instance->getTemplate()->getInstallResolver()['type'] ?? '') === 'papermc_paper')) {
            try {
                $managed = $this->managedPayloadBuilder->buildSniperInstallPayload($instance);
                $this->minecraftReservations?->reserve($instance, $portAllocation['reservations']);
                $payload = array_replace($payload, $managed, ['ports' => $portAllocation['ports'], 'port_reservations' => $portAllocation['reservations']]);
            } catch (\RuntimeException $error) {
                return ['ok' => false, 'error_code' => 'MINECRAFT_CATALOG_UNAVAILABLE', 'message' => $error->getMessage()];
            }
        }

        if ($recipe !== null || $useVRisingWine || WindroseSharedConfiguration::usesWineStartup($instance)) {
            $payload['game_key'] = $instance->getTemplate()->getGameKey();
            $payload['steam_app_id'] = (string) $instance->getTemplate()->getSteamAppId();
        }
        if ($recipe !== null) {
            $payload[GameserverDepotCache::PAYLOAD_KEY] = $recipe;
        } elseif ($useSharedStorage && $instance->getStorageMode() === GameserverStorageMode::Auto) {
            $template = $instance->getTemplate();
            $sharedTemplate = $template->supportsSharedStorage()
                ? $template
                : ($this->templateRepository->findSharedStorageVariantForIdentity($template) ?? $template);
            $sharedPaths = $sharedTemplate->getSharedPaths();
            if ([] === $sharedPaths) {
                return [
                    'ok' => false,
                    'error_code' => 'SHARED_STORAGE_NOT_SUPPORTED',
                ];
            }
            $payload['template_id'] = (string) ($sharedTemplate->getId() ?? '');
            $payload['game_type'] = $template->getGameKey();
            $payload['shared_paths'] = $sharedPaths;
            $payload['shared_runtime_mode'] = InstanceJobPayloadBuilder::resolveSharedRuntimeMode($template->getGameKey(), $sharedPaths);
            $payload['use_shared_storage'] = 'true';
        }

        return [
            'ok' => true,
            'payload' => $payload,
        ];
    }

    public function reservePorts(Instance $instance): void
    {
        $this->allocateDefaultPorts($instance);
    }

    /**
     * @return array{ports: array<array-key, int>, reservations: list<array{role: string, protocol: string,
     * port: int}>, port_block_id: string|null}
     */
    private function allocateDefaultPorts(Instance $instance): array
    {
        $portBlock = null;
        if (null !== $instance->getPortBlockId()) {
            $portBlock = $this->portBlockRepository->find($instance->getPortBlockId());
        }

        $requiredPorts = MinecraftPortPlan::forInstance($instance, $portBlock === null ? null : count($portBlock->getPorts()));
        $requiredCount = count($requiredPorts);
        if (SatisfactoryPorts::usesManagedPorts($instance) && array_column($requiredPorts, 'name') !== ['game', 'query']) {
            throw new \RuntimeException('Shared Satisfactory requires the game and reliable port slots.');
        }

        if (null === $portBlock && $requiredCount > 0) {
            $pools = \App\Module\Ports\Application\GamePortPoolPolicy::select($this->portPoolRepository->findBy(['node' => $instance->getNode()]), $instance->getTemplate());
            foreach ($pools as $pool) {
                try {
                    $portBlock = $this->portLeaseManager->allocateBlock($pool, $instance->getCustomer(), $requiredCount);
                } catch (\RuntimeException $error) {
                    if ($error instanceof \App\Module\Ports\Application\PortCheckUnavailable) {
                        throw $error;
                    }
                    continue;
                }

                $this->entityManager->persist($portBlock);
                $portBlock->assignInstance($instance);
                $instance->setPortBlockId($portBlock->getId());
                $this->entityManager->persist($instance);
                break;
            }
        }

        if ($requiredCount > 0 && null === $portBlock) {
            throw new \RuntimeException('No port pools available.');
        }

        if (0 === $requiredCount || null === $portBlock) {
            return [
                'ports' => [],
                'reservations' => [],
                'port_block_id' => null,
            ];
        }

        $ports = $portBlock->getPorts();
        if (count($ports) < $requiredCount) {
            throw new \RuntimeException('Port block does not contain enough ports.');
        }

        if (null === $instance->getAssignedPort() && isset($ports[0])) {
            $instance->setAssignedPort($ports[0]);
            $this->entityManager->persist($instance);
        }

        $template = $instance->getTemplate();
        $reservations = $this->buildPortReservations($ports, $requiredPorts);
        $reservations = MinecraftPortPlan::withBedrockSignaling($template, $reservations);
        $reservations = MinecraftPortPlan::withHl2dmRcon($template, $reservations);
        $reservations = SevenDaysToDiePorts::withTcpServices($template, $reservations, $instance->getStorageMode());
        $reservations = SquadSharedConfiguration::withAdditionalProtocols($instance, $reservations);
        $reservations = ConanEnhancedSharedConfiguration::withModDownloadPort($instance, $reservations);
        $reservations = FiveMSharedConfiguration::withTcpEndpoint($instance, $reservations);
        $reservations = WindroseSharedConfiguration::withTcpGamePort($instance, $reservations);

        return [
            'ports' => array_slice($ports, 0, $requiredCount),
            'reservations' => ArkSharedConfiguration::withPeerPort($instance, SatisfactoryPorts::withTcpServices($instance, $reservations)),
            'port_block_id' => $portBlock->getId(),
        ];
    }

    /**
     * @param array<array-key, int>                                         $ports
     * @param list<array{name:string,protocol:string,...<array-key,mixed>}> $requiredPorts
     *
     * @return list<array{role: string, protocol: string, port: int}>
     */
    private function buildPortReservations(array $ports, array $requiredPorts): array
    {
        $reservations = [];
        foreach ($requiredPorts as $index => $definition) {
            if (!isset($ports[$index])) {
                continue;
            }

            $reservations[] = [
                'role' => $definition['name'],
                'protocol' => $definition['protocol'],
                'port' => $ports[$index],
            ];
        }

        return $reservations;
    }

    /**
     * @return array<int, array{key: string, value: string}>
     */
    private function buildEnvVars(Instance $instance): array
    {
        $vars = [];
        $envVars = $instance->getTemplate()->getEnvVars();
        foreach (array_keys($envVars) as $entryKey) {
            $entry = JsonArray::orEmpty($envVars[$entryKey]);
            $key = trim((string) ($entry['key'] ?? ''));
            if ('' === $key) {
                continue;
            }
            $vars[$key] = ScalarValue::text($entry['value'] ?? null);
        }

        $vars = array_replace($vars, SourceServerSetup::defaults($instance));

        $setupVarKeys = [];
        $setupVars = $instance->getSetupVars();
        foreach (array_keys($setupVars) as $key) {
            $normalizedKey = trim((string) $key);
            if ('' === $normalizedKey) {
                continue;
            }
            $setupVarKeys[$normalizedKey] = true;
            $vars[$normalizedKey] = ScalarValue::text($setupVars[$key]);
        }

        if (null !== $instance->getSteamAccount() && '' !== $instance->getSteamAccount()) {
            $vars['STEAM_ACCOUNT'] = $instance->getSteamAccount() ?? '';
        }
        if (null !== $instance->getGslKey() && '' !== $instance->getGslKey()) {
            $vars['STEAM_GSLT'] = $instance->getGslKey() ?? '';
        }
        if (null !== $instance->getServerName() && '' !== $instance->getServerName()) {
            $vars['SERVER_NAME'] = $instance->getServerName() ?? '';
        }

        $steamAccount = $vars['STEAM_ACCOUNT'] ?? '';
        $steamPassword = $vars['STEAM_PASSWORD'] ?? '';
        if ('' !== $steamAccount && '' !== $steamPassword) {
            $vars['STEAM_LOGIN'] = sprintf('%s %s', $steamAccount, $steamPassword);
        } else {
            $vars['STEAM_LOGIN'] = 'anonymous';
        }

        if (!isset($setupVarKeys['SERVER_MEMORY']) && $instance->getRamLimit() > 0) {
            $vars['SERVER_MEMORY'] = (string) $instance->getRamLimit();
        }

        if (!isset($vars['JAVA_BIN']) && str_contains($instance->getTemplate()->getStartParams(), '{{JAVA_BIN}}')) {
            $vars['JAVA_BIN'] = $this->templateInstallResolver->resolveJavaBin($instance) ?? 'java21';
        }

        foreach (['SERVER_PASSWORD', 'RCON_PASSWORD', 'ADMIN_PASSWORD', 'SERVER_ADMIN_PASSWORD'] as $passwordKey) {
            if (!isset($setupVarKeys[$passwordKey]) && isset($vars[$passwordKey]) && 'change-me' === strtolower($vars[$passwordKey])) {
                unset($vars[$passwordKey]);
            }
        }
        foreach (['SERVER_PASSWORD', 'RCON_PASSWORD'] as $optionalPasswordKey) {
            if (!isset($vars[$optionalPasswordKey])) {
                $vars[$optionalPasswordKey] = '';
            }
        }

        $vars = InstanceSlotService::applyStartupVariables($instance, $vars);
        $normalized = [];
        foreach ($vars as $key => $value) {
            $normalized[] = [
                'key' => $key,
                'value' => $value,
            ];
        }

        return $normalized;
    }

    /**
     * @return array<int, array{key: string, placeholder: string}>
     */
    private function buildSecretPlaceholders(Instance $instance): array
    {
        $placeholders = [];
        foreach ($instance->getSetupSecrets() as $key => $_payload) {
            $normalizedKey = trim((string) $key);
            if ('' === $normalizedKey) {
                continue;
            }
            $placeholders[] = [
                'key' => $normalizedKey,
                'placeholder' => sprintf('{{secret:%s}}', $normalizedKey),
            ];
        }

        return $placeholders;
    }

    private function resolveNodeOs(Agent $node): ?string
    {
        $stats = $node->getLastHeartbeatStats();
        $os = is_array($stats) ? (string) ($stats['os'] ?? '') : '';
        $os = strtolower(trim($os));

        return '' !== $os ? $os : null;
    }
}
