<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Module\Core\Application\InstanceBaseDirectory;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Repository\AgentRepositoryInterface;
use App\Repository\JobRepositoryInterface;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class GameserverStorageDiagnostics
{
    public const string JOB_TYPE = 'gameserver.storage.diagnostics';
    private const int PATH_LIMIT = 4096;

    /** @psalm-api Symfony constructs this autowired service. */
    public function __construct(
        private AgentRepositoryInterface $agents,
        private JobRepositoryInterface $jobs,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @return list<array{name: string, issue: ?string, targets: list<array{node: string, path: string}>}> */
    public function nodes(): array
    {
        $options = [];
        foreach ($this->agents->findBy([], ['name' => 'ASC', 'id' => 'ASC']) as $agent) {
            if ($agent->getStatus() === Agent::STATUS_DECOMMISSIONED) {
                continue;
            }
            $paths = $this->configuredPaths($agent);
            $issue = $this->nodeIssue($agent, $paths);
            $options[] = [
                'name' => $agent->getName() ?? $agent->getId(),
                'issue' => $issue,
                'targets' => $issue === null ? array_map(static fn (string $path): array => ['node' => $agent->getId(), 'path' => $path], $paths) : [],
            ];
        }

        return $options;
    }

    public function queue(string $nodeId, string $path): Job
    {
        $path = self::normalizePath($path);
        if ($path === null || $nodeId === '' || strlen($nodeId) > 64) {
            throw new \DomainException('target');
        }

        $outcome = $this->entityManager->wrapInTransaction(function () use ($nodeId, $path): Job|string {
            $agent = $this->entityManager->find(Agent::class, $nodeId, LockMode::PESSIMISTIC_WRITE);
            if ($agent === null || $agent->getStatus() === Agent::STATUS_DECOMMISSIONED) {
                return 'target';
            }
            $paths = $this->configuredPaths($agent);
            $issue = $this->nodeIssue($agent, $paths);
            if ($issue !== null) {
                return $issue;
            }
            if (!in_array($path, $paths, true)) {
                return 'path';
            }

            $pending = $this->jobs->findActiveForAgentByType($nodeId, self::JOB_TYPE);
            if ($pending !== null) {
                if (($pending->getPayload()['path'] ?? null) === $path) {
                    return $pending;
                }
                return 'busy';
            }

            $job = new Job(self::JOB_TYPE, ['agent_id' => $nodeId, 'path' => $path]);
            $this->entityManager->persist($job);

            return $job;
        });
        if (is_string($outcome)) {
            throw new \DomainException($outcome);
        }

        return $outcome;
    }

    /**
     * @return array{id: string, agent: string, path: string, status: string, pending: bool, poll: bool,
     *     finishedAt: ?\DateTimeImmutable, info: array<string, string>,
     *     devices: list<array{device: string, type: string, parents: list<string>, raid_level: string}>, controllers: list<string>,
     *     btrfsDevices: list<string>, btrfsProfiles: array<string, list<string>>}|null
     */
    public function result(string $jobId): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $jobId) !== 1) {
            return null;
        }
        $job = $this->jobs->find($jobId);
        if ($job === null || $job->getType() !== self::JOB_TYPE) {
            return null;
        }
        $payload = JsonMap::strings($job->getPayload());
        $agentId = $payload['agent_id'] ?? '';
        $path = self::normalizePath($payload['path'] ?? '');
        if ($agentId === '' || $path === null) {
            return null;
        }
        $agent = $this->agents->find($agentId);
        $result = $job->getResult();
        $status = $job->getStatus();
        $output = JsonMap::strings($result?->getOutput());
        $verified = $status === JobStatus::Succeeded && ($output['path'] ?? null) === $path;
        $info = [];
        if ($verified) {
            foreach (['resolved_path', 'mount_point', 'filesystem', 'device_source', 'device_number', 'kernel', 'reflink', 'atomic_exchange',
                'probe_reason', 'depot_cache_supported', 'builder_access', 'virtualization', 'storage_scope', 'software_raid', 'hardware_raid', 'btrfs_membership'] as $field) {
                $info[$field] = self::boundedText($output[$field] ?? '');
            }
        } elseif ($status === JobStatus::Failed && ($output['error_code'] ?? '') === 'path_not_configured') {
            $info['probe_reason'] = 'path_not_configured';
        }

        return [
            'id' => $jobId,
            'agent' => $agent?->getName() ?? $agentId,
            'path' => $path,
            'status' => $status === JobStatus::Succeeded && !$verified ? 'incomplete' : $status->value,
            'pending' => !$status->isTerminal(),
            'poll' => !$status->isTerminal() && $job->getCreatedAt() > new \DateTimeImmutable('-2 minutes'),
            'finishedAt' => $result?->getCompletedAt(),
            'info' => $info,
            'devices' => $verified ? self::devices($output['backing_devices'] ?? '') : [],
            'controllers' => $verified ? self::stringList(self::decode($output['raid_controllers'] ?? '')) : [],
            'btrfsDevices' => $verified ? self::stringList(self::decode($output['btrfs_devices'] ?? '')) : [],
            'btrfsProfiles' => $verified ? self::btrfsProfiles($output['btrfs_profiles'] ?? '') : [],
        ];
    }

    /** @param list<string> $paths */
    private function nodeIssue(Agent $agent, array $paths): ?string
    {
        $metadata = $agent->getMetadata();

        return match (true) {
            !$agent->isActive() => 'offline',
            strtolower(JsonMap::strings($metadata)['os'] ?? '') === 'windows' => 'linux',
            ($metadata['gameserver_storage_diagnostics'] ?? false) !== true => 'upgrade',
            $paths === [] => 'no_paths',
            default => null,
        };
    }

    /** @return list<string> */
    private function configuredPaths(Agent $agent): array
    {
        $paths = array_map(self::normalizePath(...), array_filter(JsonArray::orEmpty($agent->getMetadata()['gameserver_storage_diagnostics_dirs'] ?? null), 'is_string'));

        return array_values(array_unique(array_filter($paths, 'is_string')));
    }

    private static function normalizePath(string $path): ?string
    {
        if (strlen($path) > self::PATH_LIMIT || !str_starts_with($path, '/') || preg_match('/\p{Cc}/u', $path) !== 0) {
            return null;
        }
        try {
            InstanceBaseDirectory::normalize($path);

            return $path;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @return list<array{device: string, type: string, parents: list<string>, raid_level: string}> */
    private static function devices(string $json): array
    {
        $devices = [];
        foreach (array_filter(array_slice(self::decode($json), 0, 64), 'is_array') as $record) {
            $fields = JsonMap::strings($record);
            $device = self::boundedText($fields['device'] ?? '');
            if ($device !== '') {
                $devices[] = [
                    'device' => $device,
                    'type' => self::boundedText($fields['type'] ?? ''),
                    'parents' => self::stringList(JsonArray::orEmpty($record['parents'] ?? null)),
                    'raid_level' => self::boundedText($fields['raid_level'] ?? ''),
                ];
            }
        }

        return $devices;
    }

    /** @return array<string, list<string>> */
    private static function btrfsProfiles(string $json): array
    {
        $profiles = self::decode($json);
        $result = [];
        foreach (['data', 'metadata', 'system', 'mixed'] as $type) {
            $values = self::stringList(JsonArray::orEmpty($profiles[$type] ?? null));
            if ($values !== []) {
                $result[$type] = $values;
            }
        }

        return $result;
    }

    /** @return array<array-key, mixed> */
    private static function decode(string $json): array
    {
        return strlen($json) <= 32_768 ? JsonArray::decode($json) ?? [] : [];
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    private static function stringList(array $values): array
    {
        $strings = [];
        foreach (array_filter(array_slice($values, 0, 64), 'is_string') as $value) {
            $text = self::boundedText($value);
            if ($text !== '') {
                $strings[] = $text;
            }
        }

        return $strings;
    }

    private static function boundedText(string $value): string
    {
        return substr(preg_replace('/[\x00-\x1f\x7f]/', '', $value) ?? '', 0, self::PATH_LIMIT);
    }
}
