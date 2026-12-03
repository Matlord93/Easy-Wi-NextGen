<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Config\ScalarValue;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Gameserver\Application\Configuration\SourceServerSetup;
use App\Module\Gameserver\Application\Query\A2sQueryAdapter;
use App\Module\Gameserver\Application\Query\HttpQueryAdapter;
use App\Module\Gameserver\Application\Query\InstanceQueryResolver;
use App\Module\Gameserver\Application\Query\InstanceQuerySpec;
use App\Module\Gameserver\Application\Query\InvalidInstanceQueryConfiguration;
use App\Module\Gameserver\Application\Query\NoneQueryAdapter;
use App\Module\Gameserver\Application\Query\QueryAdapterInterface;
use App\Module\Gameserver\Application\Query\QueryContext;
use App\Module\Gameserver\Application\Query\QueryResult;
use App\Module\Gameserver\Application\Query\QueryResultNormalizer;
use App\Module\Gameserver\Application\Query\RconQueryAdapter;
use App\Module\Ports\Domain\Entity\PortBlock;
use Doctrine\ORM\EntityManagerInterface;

/** @psalm-type ResolvedQueryConfig = array{type: string, via: string, config: array{timeout_ms: int}} */
final class InstanceQueryService
{
    private const CACHE_TTL_SECONDS = 15;
    private const QUEUE_TTL_SECONDS = 12;
    private const RUNTIME_TTL_SECONDS = 90;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly HttpQueryAdapter $httpQueryAdapter,
        private readonly A2sQueryAdapter $a2sQueryAdapter,
        private readonly RconQueryAdapter $rconQueryAdapter,
        private readonly NoneQueryAdapter $noneQueryAdapter,
        private readonly InstanceQueryResolver $instanceQueryResolver,
        private readonly GameServerPathResolver $gameServerPathResolver,
    ) {
    }

    /**
     * @throws InvalidInstanceQueryConfiguration
     */
    public function resolveQuerySpec(Instance $instance, ?PortBlock $portBlock): InstanceQuerySpec
    {
        return $this->instanceQueryResolver->resolve($instance, $portBlock);
    }

    /**
     * @return array<string, mixed>
     */
    public function getSnapshot(Instance $instance, ?PortBlock $portBlock, bool $queueIfStale = false): array
    {
        try {
            $spec = $this->resolveQuerySpec($instance, $portBlock);
        } catch (InvalidInstanceQueryConfiguration $exception) {
            return [
                'available' => false,
                'status' => 'error',
                'display_status' => null,
                'runtime_status' => null,
                'players' => null,
                'max_players' => null,
                'map' => null,
                'error' => $exception->getMessage(),
                'result' => QueryResultNormalizer::build(null, null, null, $exception->getMessage(), [], []),
                'checked_at' => null,
                'fresh' => false,
                'queued_at' => null,
            ];
        }

        $type = $spec->isSupported() ? (string) $spec->getType() : 'none';
        $config = [
            'type' => $type,
            'via' => strtolower((string) ($spec->getExtra()['via'] ?? 'agent')),
            'config' => ['timeout_ms' => $spec->getTimeoutMs()],
        ];
        $checkedAt = $instance->getQueryCheckedAt();

        $cache = $instance->getQueryStatusCache();
        $cached = $this->buildSnapshot($cache, $checkedAt, $type);
        $runtimeProbe = $this->supportsRuntimeProbe($instance) && !($type === 'http' && $this->shouldRunHttpQuery($config));
        if ($this->isFresh($checkedAt) && (!$runtimeProbe || $this->isFresh($this->parseTime($cache['runtime_checked_at'] ?? null)))) {
            return $cached;
        }

        if (!$queueIfStale || ($type === 'none' && !$runtimeProbe)) {
            return $cached;
        }

        if ($type === 'http' && $this->shouldRunHttpQuery($config)) {
            return $this->runHttpQuery($instance, $portBlock, $config);
        }

        $status = $instance->getStatus();
        if ($status !== InstanceStatus::Running && !($runtimeProbe && $status === InstanceStatus::Error)) {
            if ($type === 'none') {
                return $cached;
            }
            $offline = $cached;
            $offline['status'] = 'offline';
            $offline['display_status'] = 'offline';
            $offline['runtime_status'] = null;
            $offlineResult = JsonArray::fromValue($offline['result'] ?? null);
            if ($offlineResult !== null) {
                $offlineResult['online'] = false;
                $offlineResult['status'] = 'offline';
                $offline['result'] = $offlineResult;
            }
            return $offline;
        }

        if ($this->isQueueCooldown($cache)) {
            return $cached;
        }

        $this->queueQueryJob($instance, $portBlock, $config, $runtimeProbe);

        return $this->buildSnapshot($instance->getQueryStatusCache(), $instance->getQueryCheckedAt(), $type);
    }

    /** @param ResolvedQueryConfig $config */
    private function shouldRunHttpQuery(array $config): bool
    {
        return ($config['via'] ?? 'agent') === 'backend';
    }

    /**
     * @param ResolvedQueryConfig $config
     * @return array<string, mixed>
     */
    private function runHttpQuery(Instance $instance, ?PortBlock $portBlock, array $config): array
    {
        $spec = $this->resolveQuerySpec($instance, $portBlock);
        $context = $this->buildContext($instance, $portBlock, $spec, $config['config']);
        $adapter = $this->resolveAdapter($config['type']);
        $result = $adapter->query($instance, $context);
        $this->persistResult($instance, $result, 'backend');

        return $this->buildSnapshot($instance->getQueryStatusCache(), $instance->getQueryCheckedAt(), $config['type']);
    }

    private function isFresh(?\DateTimeImmutable $checkedAt): bool
    {
        if ($checkedAt === null) {
            return false;
        }

        $cutoff = new \DateTimeImmutable(sprintf('-%d seconds', self::CACHE_TTL_SECONDS));

        return $checkedAt >= $cutoff;
    }

    /**
     * @param array<array-key, mixed> $cache
     */
    private function isQueueCooldown(array $cache): bool
    {
        $queuedAt = $this->parseTime($cache['queued_at'] ?? null);
        if ($queuedAt === null) {
            return false;
        }

        $cutoff = new \DateTimeImmutable(sprintf('-%d seconds', self::QUEUE_TTL_SECONDS));

        return $queuedAt >= $cutoff;
    }

    private function parseTime(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param ResolvedQueryConfig $config
     */
    private function queueQueryJob(Instance $instance, ?PortBlock $portBlock, array $config, bool $runtimeProbe): void
    {
        $spec = $this->resolveQuerySpec($instance, $portBlock);
        $context = $this->buildContext($instance, $portBlock, $spec, $config['config']);
        $reservedPorts = $spec->getReservedPorts();
        $fallbackPorts = match (true) {
            $config['type'] === SatisfactoryPorts::QUERY_TYPE => [],
            $reservedPorts !== null => array_values(array_diff($reservedPorts, [$context->getQueryPort()])),
            default => $this->resolveFallbackQueryPorts($instance, $portBlock, $context->getQueryPort(), $context->getGamePort()),
        };

        $payload = [
            'instance_id' => (string) ($instance->getId() ?? ''),
            'customer_id' => (string) $instance->getCustomer()->getId(),
            'agent_id' => $instance->getNode()->getId(),
            'query_type' => $config['type'],
            'protocol' => $config['type'],
            'host' => $context->getHost(),
            'ip' => $context->getHost(),
            'timeout_ms' => ($config['config']['timeout_ms'] ?? 4000),
            'network_mode' => (string) ($spec->getExtra()['network_mode'] ?? 'isolated'),
            'resolved_host_source' => (string) ($spec->getExtra()['resolved_host_source'] ?? 'instance_ip'),
            'port' => $context->getGamePort() !== null ? (string) $context->getGamePort() : null,
            'game_port' => $context->getGamePort() !== null ? (string) $context->getGamePort() : null,
            'query_port' => $context->getQueryPort() !== null ? (string) $context->getQueryPort() : null,
            'rcon_port' => $context->getRconPort() !== null ? (string) $context->getRconPort() : null,
            'fallback_query_ports' => $fallbackPorts,
            'config' => $config['config'],
        ];
        if ($runtimeProbe) {
            $payload['runtime_status_check'] = true;
            $payload += $this->resolveSourceRuntimeConfig($instance);
        }

        $job = new Job('instance.query.check', $payload);
        $this->entityManager->persist($job);

        $cache = $instance->getQueryStatusCache();
        $cache['queued_at'] = (new \DateTimeImmutable())->format(DATE_ATOM);
        $instance->setQueryStatusCache($cache);
        $this->entityManager->persist($instance);

        $this->auditLogger->log($instance->getCustomer(), 'instance.query.queued', [
            'instance_id' => $instance->getId(),
            'job_id' => $job->getId(),
            'query_type' => $config['type'],
        ]);

        $this->entityManager->flush();
    }

    private function supportsRuntimeProbe(Instance $instance): bool
    {
        return ($instance->getNode()->getMetadata()['gameserver_runtime_status'] ?? false) === true;
    }

    /** @return array{instance_dir?:string,source_config_path?:string} */
    private function resolveSourceRuntimeConfig(Instance $instance): array
    {
        $template = $instance->getTemplate();
        if (!SourceServerSetup::supports($template)) {
            return [];
        }

        $customParameters = preg_replace('/(?:^|\s)\+(?:exec|execifexists|servercfgfile)\s+(?:"server\.cfg"|server\.cfg)(?=\s|$)/i', '', $template->getStartParams());
        if ($customParameters === null || preg_match('/(?:^|\s)\+(?:sv_lan|exec|execifexists|exec_async|servercfgfile)(?=\s|$)/i', $customParameters) === 1) {
            return [];
        }

        $paths = [];
        $configFiles = $template->getConfigFiles();
        foreach (array_keys($configFiles) as $index) {
            $path = ScalarValue::text(JsonArray::orEmpty($configFiles[$index])['path'] ?? null);
            if (preg_match('~^(?:[A-Za-z0-9_-][A-Za-z0-9_.-]*/)*cfg/server\.cfg$~iD', $path) === 1) {
                $paths[$path] = $path;
            }
        }
        if (count($paths) !== 1) {
            return [];
        }

        try {
            $root = $this->gameServerPathResolver->resolveRoot($instance);
        } catch (\RuntimeException) {
            return [];
        }

        return ['instance_dir' => $root, 'source_config_path' => array_values($paths)[0]];
    }

    /** @param array<string, mixed> $config */
    private function buildContext(Instance $instance, ?PortBlock $portBlock, InstanceQuerySpec $spec, array $config): QueryContext
    {
        $host = $spec->getHost();
        $queryPort = $spec->getPort();
        $gamePort = $spec->getReservedPorts()['game'] ?? $this->resolveGamePort($instance, $portBlock, $queryPort);
        $rconPort = null;

        return new QueryContext($host, $gamePort, $queryPort, $rconPort, $config + ['query_type' => $spec->getType()]);
    }

    private function resolveGamePort(Instance $instance, ?PortBlock $portBlock, ?int $fallback): ?int
    {
        $satisfactoryPort = SatisfactoryPorts::reservedGamePort($instance, $portBlock);
        if ($satisfactoryPort !== null) {
            return $satisfactoryPort;
        }
        $hl2dmPort = SourceServerSetup::reservedHl2dmGamePort($instance, $portBlock);
        if ($hl2dmPort !== null) {
            return $hl2dmPort;
        }
        $managedPorts = BohemiaSharedConfiguration::reservedGameAndQueryPorts($instance, $portBlock)
            ?? ArkSharedConfiguration::reservedGameAndQueryPorts($instance, $portBlock)
            ?? ConanEnhancedSharedConfiguration::reservedGameAndQueryPorts($instance, $portBlock)
            ?? WineSharedConfiguration::reservedGameAndQueryPorts($instance, $portBlock);
        if ($managedPorts !== null) {
            return $managedPorts['game'];
        }
        if (SquadSharedConfiguration::reservedQueryPort($instance, $portBlock) !== null) {
            return $portBlock?->getStartPort();
        }

        $sevenDaysPort = SevenDaysToDiePorts::reservedGamePort($instance->getTemplate(), $portBlock);
        if (null !== $sevenDaysPort) {
            return $sevenDaysPort;
        }

        $setupVars = $instance->getSetupVars();
        if (is_numeric($setupVars['GAME_PORT'] ?? null)) {
            return (int) $setupVars['GAME_PORT'];
        }

        $requiredPorts = $instance->getTemplate()->getRequiredPorts();
        if ($portBlock !== null) {
            $ports = $portBlock->getPorts();
            foreach (array_keys($requiredPorts) as $index) {
                $definition = JsonArray::orEmpty($requiredPorts[$index]);
                if (!isset($ports[$index])) {
                    continue;
                }

                $name = strtolower(ScalarValue::text($definition['name'] ?? null));
                if ($name === 'game' || str_contains($name, 'game')) {
                    return $ports[$index];
                }
            }
        }

        foreach (['PORT', 'SERVER_PORT'] as $setupPortKey) {
            if (is_numeric($setupVars[$setupPortKey] ?? null)) {
                return (int) $setupVars[$setupPortKey];
            }
        }

        if ($instance->getAssignedPort() !== null) {
            return $instance->getAssignedPort();
        }

        return $fallback;
    }

    /**
     * @return list<int>
     */
    private function resolveFallbackQueryPorts(Instance $instance, ?PortBlock $portBlock, ?int $queryPort, ?int $gamePort): array
    {
        if (BohemiaSharedConfiguration::reservedGameAndQueryPorts($instance, $portBlock) !== null
            || ArkSharedConfiguration::reservedGameAndQueryPorts($instance, $portBlock) !== null
            || ConanEnhancedSharedConfiguration::reservedGameAndQueryPorts($instance, $portBlock) !== null
            || WineSharedConfiguration::reservedGameAndQueryPorts($instance, $portBlock) !== null
            || SourceServerSetup::reservedHl2dmGamePort($instance, $portBlock) !== null
            || SquadSharedConfiguration::reservedQueryPort($instance, $portBlock) !== null
            || SevenDaysToDiePorts::reservedGamePort($instance->getTemplate(), $portBlock) !== null) {
            return [];
        }

        $setupVars = $instance->getSetupVars();
        $requiredPorts = $instance->getTemplate()->getRequiredPorts();
        $portCandidates = [];

        if ($gamePort !== null) {
            $portCandidates[] = $gamePort;
        }

        foreach (['GAME_PORT', 'PORT', 'SERVER_PORT', 'QUERY_PORT', 'STEAM_QUERY_PORT', 'SV_QUERYPORT'] as $setupPortKey) {
            if (is_numeric($setupVars[$setupPortKey] ?? null)) {
                $portCandidates[] = (int) $setupVars[$setupPortKey];
            }
        }

        if ($portBlock !== null) {
            $ports = $portBlock->getPorts();
            foreach (array_keys($requiredPorts) as $index) {
                $definition = JsonArray::orEmpty($requiredPorts[$index]);
                if (!isset($ports[$index])) {
                    continue;
                }

                $name = strtolower(ScalarValue::text($definition['name'] ?? null));
                if ($name === 'game' || str_contains($name, 'game') || $name === 'query' || str_contains($name, 'query')) {
                    $portCandidates[] = $ports[$index];
                }
            }
        }

        if ($instance->getAssignedPort() !== null) {
            $portCandidates[] = $instance->getAssignedPort();
        }

        $fallbackPorts = [];
        foreach ($portCandidates as $port) {
            if ($port < 1 || $port > 65535) {
                continue;
            }
            if ($queryPort !== null && $port === $queryPort) {
                continue;
            }
            if (in_array($port, $fallbackPorts, true)) {
                continue;
            }

            $fallbackPorts[] = $port;
        }

        return $fallbackPorts;
    }

    /**
     * @param array<array-key, mixed> $cache
     * @return array<string, mixed>
     */
    private function buildSnapshot(array $cache, ?\DateTimeImmutable $checkedAt, string $type): array
    {
        $network = $type === 'none' ? [] : $cache;
        $normalized = JsonArray::fromValue($network['result'] ?? null)
            ?? QueryResultNormalizer::fromLegacyCache(JsonMap::fromValue($network) ?? [], $type);
        $status = isset($network['status']) && is_string($network['status']) ? $network['status'] : 'unknown';
        $runtimeCheckedAt = array_key_exists('runtime_checked_at', $cache) ? $this->parseTime($cache['runtime_checked_at']) : $checkedAt;
        $runtimeStatus = isset($cache['runtime_status']) && is_string($cache['runtime_status']) ? $cache['runtime_status'] : null;
        if ($runtimeCheckedAt === null || $runtimeCheckedAt < new \DateTimeImmutable(sprintf('-%d seconds', self::RUNTIME_TTL_SECONDS))) {
            $runtimeStatus = null;
        }
        $error = isset($network['message']) && is_string($network['message']) ? $network['message'] : null;

        if ($status === 'queued') {
            $status = match ($normalized['status'] ?? $normalized['online'] ?? null) {
                'online', 'running', true => 'running',
                'offline', 'stopped', false => 'offline',
                'lan' => 'lan',
                'crashed' => 'crashed',
                default => 'unknown',
            };

            if ($error === 'Primary query port unreachable, retrying with fallback port.') {
                $measuredError = isset($normalized['error']) && is_string($normalized['error']) ? $normalized['error'] : null;
                if ($measuredError === $error) {
                    $normalized['error'] = null;
                }
                $error = $measuredError !== $error ? $measuredError : null;
            }
        }

        return [
            'available' => $type !== 'none',
            'status' => $status,
            'display_status' => $checkedAt === null ? null : $this->resolveDisplayStatus($status, $runtimeStatus, $type),
            'runtime_status' => $runtimeStatus,
            'players' => isset($network['players']) && is_numeric($network['players']) ? (int) $network['players'] : null,
            'max_players' => isset($network['max_players']) && is_numeric($network['max_players']) ? (int) $network['max_players'] : null,
            'map' => is_string($network['map'] ?? null) ? (string) $network['map'] : null,
            'error' => $error,
            'result' => $normalized,
            'checked_at' => $checkedAt?->format(DATE_ATOM),
            'fresh' => $type !== 'none' && $this->isFresh($checkedAt),
            'queued_at' => $cache['queued_at'] ?? null,
        ];
    }

    private function resolveDisplayStatus(string $status, ?string $runtimeStatus, string $type): ?string
    {
        if ($type === 'none' || $runtimeStatus === 'starting') {
            return null;
        }
        if (in_array($runtimeStatus, ['crashed', 'lan', 'offline'], true)) {
            return $runtimeStatus;
        }

        return match ($status) {
            'running', 'online', 'up' => 'online',
            'stopped', 'offline', 'down' => $runtimeStatus === 'running' ? 'unreachable' : 'offline',
            'lan', 'crashed' => $status,
            default => null,
        };
    }

    private function persistResult(Instance $instance, QueryResult $result, string $source): void
    {
        $checkedAt = new \DateTimeImmutable();
        $instance->setQueryCheckedAt($checkedAt);
        $instance->setQueryStatusCache($result->toCacheArray($checkedAt, $source));
        $this->entityManager->persist($instance);
        $this->entityManager->flush();
    }

    private function resolveAdapter(string $type): QueryAdapterInterface
    {
        $adapters = [
            $this->httpQueryAdapter,
            $this->a2sQueryAdapter,
            $this->rconQueryAdapter,
            $this->noneQueryAdapter,
        ];

        foreach ($adapters as $adapter) {
            if ($adapter->supports($type)) {
                return $adapter;
            }
        }

        return $this->noneQueryAdapter;
    }
}
