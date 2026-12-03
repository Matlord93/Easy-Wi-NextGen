<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application\Query;

use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Gameserver\Application\ArkSharedConfiguration;
use App\Module\Gameserver\Application\BohemiaSharedConfiguration;
use App\Module\Gameserver\Application\ConanEnhancedSharedConfiguration;
use App\Module\Gameserver\Application\Configuration\GameSetupProfiles;
use App\Module\Gameserver\Application\Configuration\SourceServerSetup;
use App\Module\Gameserver\Application\Configuration\ValheimServerSetup;
use App\Module\Gameserver\Application\OfficialArchiveGameConfiguration;
use App\Module\Gameserver\Application\SatisfactoryPorts;
use App\Module\Gameserver\Application\SevenDaysToDiePorts;
use App\Module\Gameserver\Application\SquadSharedConfiguration;
use App\Module\Gameserver\Application\WineSharedConfiguration;
use App\Module\Gameserver\Application\WindroseSharedConfiguration;
use App\Module\Ports\Domain\Entity\PortBlock;

final class InstanceQueryResolver
{
    private const DEFAULT_TIMEOUT_MS = 4000;
    private const QUERY_PORT_BEHAVIOR_SAME_AS_GAME_PORT = 'same_as_game_port';
    private const QUERY_PORT_BEHAVIOR_EXPLICIT = 'explicit';
    private const QUERY_PORT_BEHAVIOR_PLUS_ONE = 'plus_one';

    public function __construct(
        private readonly InstanceQueryHostResolver $hostResolver = new InstanceQueryHostResolver(),
    ) {
    }

    /**
     * @throws InvalidInstanceQueryConfiguration
     */
    public function resolve(Instance $instance, ?PortBlock $portBlock): InstanceQuerySpec
    {
        $template = $instance->getTemplate();
        $requirements = $template->getRequirements();
        $queryConfig = JsonMap::fromValue($requirements['query'] ?? null) ?? [];

        $type = $this->resolveQueryType($instance, $requirements, $requirements['query'] ?? null, $queryConfig);
        if ($type === null) {
            return InstanceQuerySpec::unsupported();
        }

        $hostResolution = $this->hostResolver->resolve($instance);
        $host = trim(($hostResolution['host'] ?? ''));
        if ($host === '') {
            $instanceId = $instance->getId();
            $missingFields = implode(', ', $hostResolution['missing_fields']);
            throw new InvalidInstanceQueryConfiguration(sprintf('Query host is missing for instance %s (missing fields: %s).', $instanceId !== null ? (string) $instanceId : 'unknown', $missingFields));
        }

        $reservedPorts = $type === 'steam_a2s' ? $this->reservedSteamPorts($instance, $portBlock) : null;
        $portResolution = $this->resolveQueryPort($instance, $portBlock, $type, $queryConfig, $reservedPorts['query'] ?? null);
        $port = $portResolution['port'];
        if ($port === null || $port < 1 || $port > 65535) {
            throw new InvalidInstanceQueryConfiguration('Query port is invalid.');
        }

        $timeoutMs = (int) ($queryConfig['timeout_ms'] ?? self::DEFAULT_TIMEOUT_MS);
        if ($timeoutMs <= 0) {
            $timeoutMs = self::DEFAULT_TIMEOUT_MS;
        }

        return new InstanceQuerySpec(
            true,
            $type,
            $host,
            $port,
            $timeoutMs,
            [
                'via' => strtolower(trim((string) ($queryConfig['via'] ?? $queryConfig['mode'] ?? 'agent'))),
                'resolved_host_source' => $hostResolution['source'],
                'resolved_port_source' => $portResolution['source'],
                'network_mode' => $hostResolution['network_mode'],
            ],
            $reservedPorts,
        );
    }

    /** @return array{game: int, query: int}|null */
    private function reservedSteamPorts(Instance $instance, ?PortBlock $block): ?array
    {
        if ($block === null) {
            return null;
        }
        $template = $instance->getTemplate();
        $start = trim($template->getStartParams());
        $stock = match ($template->getGameKey()) {
            'valheim' => $template->getSteamAppId() === 896660 && $start === ValheimServerSetup::STOCK_LINUX_START
                && !ValheimServerSetup::usesCrossplay($instance),
            'palworld' => $template->getSteamAppId() === 2394010 && $start === GameSetupProfiles::PALWORLD_START,
            default => false,
        };
        if (!$stock || !in_array($template->getSupportedOs(), [[], ['linux']], true)
            || array_column($template->getRequiredPorts(), 'name') !== ['game', 'query']
            || array_column($template->getRequiredPorts(), 'protocol') !== ['udp', 'udp']) {
            return null;
        }

        $game = $block->getStartPort();
        if ($game < 1 || $game >= 65535 || $block->getEndPort() <= $game) {
            return null;
        }

        return ['game' => $game, 'query' => $game + 1];
    }

    /**
     * @param array<array-key, mixed> $requirements
     * @param array<string, mixed> $queryConfig
     */
    private function resolveQueryType(Instance $instance, array $requirements, mixed $queryConfigRaw, array $queryConfig): ?string
    {
        $declaredType = $this->normalizeQueryType((string) ($queryConfig['type'] ?? ''));
        if ($declaredType === '') {
            $declaredType = $this->normalizeQueryType((string) ($queryConfig['query_type'] ?? $queryConfig['engine'] ?? $queryConfig['driver'] ?? $queryConfig['adapter'] ?? $queryConfig['system'] ?? $requirements['query_type'] ?? ''));
        }
        if ($declaredType === '' && is_string($queryConfigRaw)) {
            $declaredType = $this->normalizeQueryType($queryConfigRaw);
        }

        $queryDisabled = $queryConfigRaw === false
            || ($queryConfig['enabled'] ?? true) === false
            || ($queryConfig['active'] ?? true) === false
            || in_array($declaredType, ['none', 'off', 'disabled', 'disable', 'false'], true);
        if ($queryDisabled) {
            return null;
        }

        if ((
            ($declaredType === '' && $queryConfig === [])
            || (count($queryConfig) === 2 && ($queryConfig['type'] ?? null) === 'steam_a2s'
                && ($queryConfig['query_port_behavior'] ?? null) === self::QUERY_PORT_BEHAVIOR_SAME_AS_GAME_PORT)
        ) && (OfficialArchiveGameConfiguration::usesManagedLauncher($instance) || ValheimServerSetup::usesCrossplay($instance))) {
            // These launch modes do not provide the default Steam query endpoint.
            return null;
        }

        if ($declaredType === SatisfactoryPorts::QUERY_TYPE || ($declaredType === '' && SatisfactoryPorts::usesManagedPorts($instance))) {
            return ($instance->getNode()->getMetadata()[SatisfactoryPorts::QUERY_CAPABILITY] ?? false) === true
                ? SatisfactoryPorts::QUERY_TYPE
                : null;
        }

        if ($declaredType !== '') {
            return $declaredType;
        }

        $gameKey = strtolower(trim($instance->getTemplate()->getGameKey()));
        if (str_contains($gameKey, 'minecraft_bedrock') || str_starts_with($gameKey, 'bedrock')) {
            return 'minecraft_bedrock';
        }
        if (str_contains($gameKey, 'minecraft')) {
            return 'minecraft_java';
        }

        if (WindroseSharedConfiguration::usesManagedStartup($instance)) {
            return null;
        }

        if ($instance->getTemplate()->getSteamAppId() !== null) {
            return 'steam_a2s';
        }

        return null;
    }

    private function normalizeQueryType(string $rawType): string
    {
        $declaredType = strtolower(trim($rawType));

        return match ($declaredType) {
            'source', 'source_engine', 'source-engine', 'source1', 'source_1', 'source-1', 'goldsrc', 'steam', 'valve' => 'steam_a2s',
            'a2s', 'steam_a2s' => 'steam_a2s',
            'minecraft', 'minecraft_java', 'java' => 'minecraft_java',
            'minecraft_bedrock', 'bedrock', 'mcpe' => 'minecraft_bedrock',
            default => $declaredType,
        };
    }

    /**
     * @param array<string, mixed> $queryConfig
     * @return array{port: int|null, source: string}
     */
    private function resolveQueryPort(Instance $instance, ?PortBlock $portBlock, string $queryType, array $queryConfig, ?int $reservedQueryPort): array
    {
        if ($queryType === SatisfactoryPorts::QUERY_TYPE) {
            $reserved = SatisfactoryPorts::reservedGamePort($instance, $portBlock);
            if ($reserved !== null) {
                return ['port' => $reserved, 'source' => 'required_game_port'];
            }
            if (is_numeric($queryConfig['port'] ?? null)) {
                return ['port' => (int) $queryConfig['port'], 'source' => 'template_query_port'];
            }

            return ['port' => $this->resolveGamePortFromSetupVars($instance->getSetupVars())
                ?? $this->resolvePort($portBlock, $instance->getTemplate()->getRequiredPorts(), 'game')
                ?? $instance->getAssignedPort(), 'source' => 'game_port'];
        }
        $hl2dmPort = SourceServerSetup::reservedHl2dmGamePort($instance, $portBlock);
        if ($queryType === 'steam_a2s' && $hl2dmPort !== null) {
            return ['port' => $hl2dmPort, 'source' => 'required_game_port'];
        }
        $bohemiaPorts = BohemiaSharedConfiguration::reservedGameAndQueryPorts($instance, $portBlock);
        if ($queryType === 'steam_a2s' && $bohemiaPorts !== null) {
            return ['port' => $bohemiaPorts['query'], 'source' => 'required_query_port'];
        }
        $arkPorts = ArkSharedConfiguration::reservedGameAndQueryPorts($instance, $portBlock);
        if ($queryType === 'steam_a2s' && $arkPorts !== null) {
            return ['port' => $arkPorts['query'], 'source' => 'required_query_port'];
        }
        $conanPorts = ConanEnhancedSharedConfiguration::reservedGameAndQueryPorts($instance, $portBlock);
        if ($queryType === 'steam_a2s' && $conanPorts !== null) {
            return ['port' => $conanPorts['query'], 'source' => 'required_query_port'];
        }
        $squadPort = SquadSharedConfiguration::reservedQueryPort($instance, $portBlock);
        if ($queryType === 'steam_a2s' && $squadPort !== null) {
            return ['port' => $squadPort, 'source' => 'required_query_port'];
        }
        $winePorts = WineSharedConfiguration::reservedGameAndQueryPorts($instance, $portBlock);
        if ($queryType === 'steam_a2s' && $winePorts !== null) {
            return ['port' => $winePorts['query'], 'source' => $winePorts['query'] === $winePorts['game'] ? 'required_game_port' : 'required_query_port'];
        }

        if (is_numeric($queryConfig['port'] ?? null)) {
            return ['port' => (int) $queryConfig['port'], 'source' => 'template_query_port'];
        }

        $sevenDaysPort = SevenDaysToDiePorts::reservedGamePort($instance->getTemplate(), $portBlock);
        if ('steam_a2s' === $queryType && null !== $sevenDaysPort) {
            return ['port' => $sevenDaysPort, 'source' => 'required_game_port'];
        }

        $setupVars = $instance->getSetupVars();
        $requiredPorts = $instance->getTemplate()->getRequiredPorts();

        $hasDedicatedQueryPort = false;
        foreach (array_keys($requiredPorts) as $definitionKey) {
            $definition = JsonArray::orEmpty($requiredPorts[$definitionKey]);
            $name = strtolower((string) ($definition['name'] ?? ''));
            if ($name === 'query' || str_contains($name, 'query')) {
                $hasDedicatedQueryPort = true;
                break;
            }
        }

        $rawPortBehavior = strtolower(trim((string) ($queryConfig['query_port_behavior'] ?? $queryConfig['port_behavior'] ?? '')));
        $queryPortBehavior = $this->resolveQueryPortBehavior($rawPortBehavior);

        if ($queryType === 'steam_a2s') {
            if (is_numeric($setupVars['SV_QUERYPORT'] ?? null)) {
                return ['port' => (int) $setupVars['SV_QUERYPORT'], 'source' => 'setup_var_sv_queryport'];
            }
            if ($reservedQueryPort !== null && ($queryPortBehavior === self::QUERY_PORT_BEHAVIOR_PLUS_ONE
                || in_array($rawPortBehavior, ['', self::QUERY_PORT_BEHAVIOR_SAME_AS_GAME_PORT], true))) {
                return ['port' => $reservedQueryPort, 'source' => 'required_query_port'];
            }

            $isSource2 = $this->isCs2Template($instance);
            if ($isSource2 || $queryPortBehavior === self::QUERY_PORT_BEHAVIOR_EXPLICIT) {
                $setupPortKeys = ['QUERY_PORT', 'STEAM_QUERY_PORT', 'GAME_PORT'];
            } elseif ($queryPortBehavior === self::QUERY_PORT_BEHAVIOR_PLUS_ONE) {
                $basePort = $this->resolveGamePortFromSetupVars($setupVars);
                if ($basePort !== null) {
                    return ['port' => $basePort + 1, 'source' => 'game_port_plus_one'];
                }
                $setupPortKeys = ['GAME_PORT', 'PORT', 'SERVER_PORT'];
            } else {
                $setupPortKeys = ['GAME_PORT', 'PORT', 'SERVER_PORT', 'QUERY_PORT', 'STEAM_QUERY_PORT'];
            }
        } else {
            $setupPortKeys = ['QUERY_PORT', 'GAME_PORT'];
        }

        foreach ($setupPortKeys as $key) {
            if (is_numeric($setupVars[$key] ?? null)) {
                return ['port' => (int) $setupVars[$key], 'source' => sprintf('setup_var_%s', strtolower($key))];
            }
        }

        foreach (['PORT', 'SERVER_PORT'] as $key) {
            if (is_numeric($setupVars[$key] ?? null)) {
                return ['port' => (int) $setupVars[$key], 'source' => sprintf('setup_var_%s', strtolower($key))];
            }
        }

        $queryPort = $this->resolvePort($portBlock, $requiredPorts, 'query');
        if ($queryPort !== null) {
            if ($queryType !== 'steam_a2s') {
                return ['port' => $queryPort, 'source' => 'required_query_port'];
            }

            if ($this->isCs2Template($instance) || $queryPortBehavior === self::QUERY_PORT_BEHAVIOR_EXPLICIT) {
                return ['port' => $queryPort, 'source' => 'required_query_port'];
            }
        }

        $gamePort = $this->resolvePort($portBlock, $requiredPorts, 'game');
        if ($gamePort !== null) {
            if ($queryType === 'steam_a2s' && $queryPortBehavior === self::QUERY_PORT_BEHAVIOR_PLUS_ONE && !$hasDedicatedQueryPort && !$this->isCs2Template($instance)) {
                return ['port' => $gamePort + 1, 'source' => 'required_game_port_plus_one'];
            }

            return ['port' => $gamePort, 'source' => 'required_game_port'];
        }

        if ($instance->getAssignedPort() !== null) {
            return ['port' => $instance->getAssignedPort(), 'source' => 'instance_assigned_port'];
        }

        return ['port' => null, 'source' => ''];
    }

    private function resolveQueryPortBehavior(string $rawBehavior): string
    {
        return match ($rawBehavior) {
            'explicit', 'query_port', 'configured', 'fixed' => self::QUERY_PORT_BEHAVIOR_EXPLICIT,
            'plus_one', 'port_plus_one', '+1' => self::QUERY_PORT_BEHAVIOR_PLUS_ONE,
            default => self::QUERY_PORT_BEHAVIOR_SAME_AS_GAME_PORT,
        };
    }

    /**
     * @param array<array-key, mixed> $setupVars
     */
    private function resolveGamePortFromSetupVars(array $setupVars): ?int
    {
        foreach (['GAME_PORT', 'PORT', 'SERVER_PORT'] as $key) {
            if (is_numeric($setupVars[$key] ?? null)) {
                return (int) $setupVars[$key];
            }
        }

        return null;
    }


    private function isCs2Template(Instance $instance): bool
    {
        $gameKey = strtolower(trim($instance->getTemplate()->getGameKey()));

        return $gameKey === 'cs2' || str_starts_with($gameKey, 'cs2_') || str_contains($gameKey, '_cs2');
    }

    /**
     * @param array<array-key, mixed> $requiredPorts
     */
    private function resolvePort(?PortBlock $portBlock, array $requiredPorts, string $target): ?int
    {
        if ($portBlock === null) {
            return null;
        }

        $ports = $portBlock->getPorts();

        foreach (array_keys($requiredPorts) as $index) {
            $definition = JsonArray::orEmpty($requiredPorts[$index]);
            if (!isset($ports[$index])) {
                continue;
            }
            $name = strtolower((string) ($definition['name'] ?? ''));
            if ($name === $target || str_contains($name, $target)) {
                return $ports[$index];
            }
        }

        return null;
    }
}
