<?php

declare(strict_types=1);

namespace App\Repository;

use App\Infrastructure\Config\ScalarValue;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Application\JobHistoryPolicy;
use App\Module\Core\Domain\Enum\JobStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Job>
 */
final class JobRepository extends ServiceEntityRepository implements JobRepositoryInterface
{
    // Let an agent upgrade restore capabilities even with a full queue of blocked installs.
    private const string DISPATCH_PRIORITY = "CASE WHEN %s IN ('agent.update', 'agent.self_update') THEN 0 WHEN %s = 'gameserver_depot_capability_missing' THEN 2 ELSE 1 END";

    public function __construct(ManagerRegistry $registry, private readonly JobHistoryPolicy $history)
    {
        parent::__construct($registry, Job::class);
    }

    /**
     * @return Job[]
     */
    #[\Override]
    public function findLatest(int $limit = 50): array
    {
        // Operational consumers use these rows for action/state reconciliation.
        return EntityQueryResult::all($this->createQueryBuilder('job')
            ->andWhere('job.type <> :background')->setParameter('background', 'instance.query.check')
            ->orderBy('job.createdAt', 'DESC')->setMaxResults($limit)->getQuery(), Job::class);
    }

    #[\Override]
    public function findLatestForInstance(int $instanceId, int $limit = 100, array $types = [], array $statuses = []): array
    {
        $connection = $this->getEntityManager()->getConnection();
        // Both integer and string IDs are present in historical job payloads.
        $instance = match (true) {
            $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform => "JSON_UNQUOTE(JSON_EXTRACT(payload, '$.instance_id'))",
            $connection->getDatabasePlatform() instanceof PostgreSQLPlatform => "payload ->> 'instance_id'",
            $connection->getDatabasePlatform() instanceof SQLitePlatform => "CASE WHEN JSON_TYPE(payload, '$.instance_id') IN ('text', 'integer') THEN CAST(JSON_EXTRACT(payload, '$.instance_id') AS TEXT) END",
            default => throw new \LogicException('Unsupported database platform for instance job history.'),
        };
        $query = $connection->createQueryBuilder()->select('id')->from('jobs')
            ->where($instance.' = :instance')->setParameter('instance', (string) $instanceId)
            ->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults($limit);
        if ($types === []) {
            $query->andWhere('type <> :background')->setParameter('background', 'instance.query.check');
        } else {
            $query->andWhere('type IN (:types)')->setParameter('types', $types, ArrayParameterType::STRING);
        }
        if ($statuses !== []) {
            $query->andWhere('status IN (:statuses)')->setParameter('statuses', array_map(static fn (JobStatus $status): string => $status->value, $statuses), ArrayParameterType::STRING);
        }

        $ids = $query->fetchFirstColumn();
        if ($ids === []) {
            return [];
        }

        return EntityQueryResult::all($this->createQueryBuilder('job')
            ->where('job.id IN (:ids)')->setParameter('ids', $ids, ArrayParameterType::STRING)
            ->orderBy('job.createdAt', 'DESC')->addOrderBy('job.id', 'DESC')->getQuery(), Job::class);
    }

    #[\Override]
    public function findLatestHistory(int $limit = 50): array
    {
        return EntityQueryResult::all($this->history->filterJobs($this->createQueryBuilder('job'))
            ->orderBy('job.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery(), \App\Module\Core\Domain\Entity\Job::class);
    }

    /**
     * @return array{jobs: Job[], total: int}
     */
    #[\Override]
    public function findPaginatedLatest(int $page, int $perPage = 25): array
    {
        $query = $this->history->filterJobs($this->createQueryBuilder('job'))
            ->orderBy('job.createdAt', 'DESC')
            ->setFirstResult(max(0, ($page - 1) * $perPage))
            ->setMaxResults($perPage)
            ->getQuery();

        /** @var list<Job> $jobs */
        $jobs = $query->getResult();

        return [
            'jobs' => $jobs,
            'total' => $this->countAll(),
        ];
    }

    #[\Override]
    public function countAll(): int
    {
        return (int) $this->history->filterJobs($this->createQueryBuilder('job'))
            ->select('COUNT(job.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    #[\Override]
    public function countByStatus(JobStatus $status): int
    {
        return (int) $this->history->filterJobs($this->createQueryBuilder('job'))
            ->select('COUNT(job.id)')
            ->andWhere('job.status = :status')
            ->setParameter('status', $status->value)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return Job[]
     */
    #[\Override]
    public function findQueuedForDispatchForUpdate(string $agentId, int $limit = 20): array
    {
        $connection = $this->getEntityManager()->getConnection();
        // Jobs without a string target are eligible for any agent, as in the dispatch check.
        $target = self::agentTargetExpression($connection->getDatabasePlatform());
        $ids = $connection->createQueryBuilder()->select('id')->from('jobs')
            ->where('status = :status')->setParameter('status', JobStatus::Queued->value)
            ->andWhere("COALESCE($target, '') IN ('', :agent)")->setParameter('agent', $agentId)
            ->orderBy(sprintf(self::DISPATCH_PRIORITY, 'type', 'last_error_code'), 'ASC')
            ->addOrderBy('created_at', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults($limit)
            ->fetchFirstColumn();
        if ($ids === []) {
            return [];
        }

        // A competing poll can claim a candidate between selecting IDs and locking the rows.
        $query = $this->createQueryBuilder('job')
            ->addSelect(sprintf(self::DISPATCH_PRIORITY, 'job.type', 'job.lastErrorCode').' AS HIDDEN dispatchPriority')
            ->where('job.id IN (:ids)')->setParameter('ids', $ids, ArrayParameterType::STRING)
            ->andWhere('job.status = :status')->setParameter('status', JobStatus::Queued)
            ->orderBy('dispatchPriority', 'ASC')->addOrderBy('job.createdAt', 'ASC')->addOrderBy('job.id', 'ASC')
            ->getQuery();

        $query->setLockMode(LockMode::PESSIMISTIC_WRITE);

        return EntityQueryResult::all($query, \App\Module\Core\Domain\Entity\Job::class);
    }

    /**
     * @return Job[]
     */
    #[\Override]
    public function findLatestByType(string $type, int $limit = 100): array
    {
        return EntityQueryResult::all($this->createQueryBuilder('job')
            ->andWhere('job.type = :type')
            ->setParameter('type', $type)
            ->orderBy('job.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery(), \App\Module\Core\Domain\Entity\Job::class);
    }

    #[\Override]
    public function countRunningByAgentAndTypes(string $agentId, array $types): int
    {
        if ($types === []) {
            return 0;
        }

        return (int) $this->createQueryBuilder('job')
            ->select('COUNT(job.id)')
            ->andWhere('job.status IN (:statuses)')
            ->andWhere('job.lockedBy = :agent')
            ->andWhere('job.type IN (:types)')
            ->setParameter('statuses', [JobStatus::Running->value, JobStatus::Claimed->value])
            ->setParameter('agent', $agentId)
            ->setParameter('types', $types)
            ->getQuery()
            ->getSingleScalarResult();
    }

    #[\Override]
    public function countRunningByAgent(string $agentId): int
    {
        return (int) $this->createQueryBuilder('job')
            ->select('COUNT(job.id)')
            ->andWhere('job.status IN (:statuses)')
            ->andWhere('job.lockedBy = :agent')
            ->setParameter('statuses', [JobStatus::Running->value, JobStatus::Claimed->value])
            ->setParameter('agent', $agentId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param array<int, string> $excludedTypes
     */
    #[\Override]
    public function countRunningByAgentExcludingTypes(string $agentId, array $excludedTypes): int
    {
        $builder = $this->createQueryBuilder('job')
            ->select('COUNT(job.id)')
            ->andWhere('job.status IN (:statuses)')
            ->andWhere('job.lockedBy = :agent')
            ->setParameter('statuses', [JobStatus::Running->value, JobStatus::Claimed->value])
            ->setParameter('agent', $agentId);

        if ($excludedTypes !== []) {
            $builder
                ->andWhere('job.type NOT IN (:excludedTypes)')
                ->setParameter('excludedTypes', $excludedTypes);
        }

        return (int) $builder
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return Job[]
     */
    #[\Override]
    public function findRunningWithExpiredLock(\DateTimeImmutable $now, int $limit = 200): array
    {
        return EntityQueryResult::all($this->createQueryBuilder('job')
            ->andWhere('job.status IN (:statuses)')
            ->andWhere('job.lockExpiresAt IS NOT NULL')
            ->andWhere('job.lockExpiresAt < :now')
            ->setParameter('statuses', [JobStatus::Running->value, JobStatus::Claimed->value])
            ->setParameter('now', $now, \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE)
            ->orderBy('job.lockExpiresAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery(), \App\Module\Core\Domain\Entity\Job::class);
    }

    #[\Override]
    public function findActiveByTypeAndPayloadField(string $type, string $field, string $value, int $limit = 40): ?Job
    {
        $jobs = $this->findLatestByType($type, $limit);
        foreach ($jobs as $job) {
            if ($job->getStatus()->isTerminal()) {
                continue;
            }
            $payload = $job->getPayload();
            if ((string) ($payload[$field] ?? '') !== $value) {
                continue;
            }

            return $job;
        }

        return null;
    }

    #[\Override]
    public function findActiveForAgentByType(string $agentId, string $type): ?Job
    {
        $connection = $this->getEntityManager()->getConnection();
        $target = self::agentTargetExpression($connection->getDatabasePlatform());
        $id = ScalarValue::text($connection->createQueryBuilder()->select('id')->from('jobs')
            ->where('type = :type')->setParameter('type', $type)
            ->andWhere('status IN (:active)')->setParameter('active', [JobStatus::Queued->value, JobStatus::Claimed->value, JobStatus::Running->value], ArrayParameterType::STRING)
            ->andWhere($target.' = :agent')->setParameter('agent', $agentId)
            ->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults(1)->fetchOne());

        return $id !== '' ? $this->find($id) : null;
    }

    private static function agentTargetExpression(AbstractPlatform $platform): string
    {
        return match (true) {
            $platform instanceof AbstractMySQLPlatform => "CASE WHEN JSON_TYPE(JSON_EXTRACT(payload, '$.agent_id')) = 'STRING' THEN JSON_UNQUOTE(JSON_EXTRACT(payload, '$.agent_id')) END",
            $platform instanceof PostgreSQLPlatform => "CASE WHEN json_typeof(CAST(payload AS json) -> 'agent_id') = 'string' THEN payload ->> 'agent_id' END",
            $platform instanceof SQLitePlatform => "CASE WHEN JSON_TYPE(payload, '$.agent_id') = 'text' THEN JSON_EXTRACT(payload, '$.agent_id') END",
            default => throw new \LogicException('Unsupported database platform for agent job targets.'),
        };
    }

    #[\Override]
    public function findActivePayloadValues(string $type, string $field): array
    {
        $rows = $this->createQueryBuilder('job')->select('job.payload AS payload')
            ->andWhere('job.type = :type')->andWhere('job.status IN (:statuses)')
            ->setParameter('type', $type)
            ->setParameter('statuses', [JobStatus::Queued->value, JobStatus::Claimed->value, JobStatus::Running->value])
            ->getQuery()->getArrayResult();
        $values = [];
        foreach (MetricSampleRow::map($rows, static fn (array $row): array => \App\Infrastructure\Config\JsonMap::fromValue($row['payload'] ?? null) ?? []) as $payload) {
            $value = \App\Infrastructure\Config\ScalarValue::text($payload[$field] ?? null);
            if ($value !== '') {
                $values[$value] = true;
            }
        }

        return $values;
    }

    #[\Override]
    public function findLatestByTypeAndInstanceId(string $type, int $instanceId, int $limit = 50): ?Job
    {
        $jobs = $this->findLatestByType($type, $limit);
        foreach ($jobs as $job) {
            $payload = $job->getPayload();
            if ((int) ($payload['instance_id'] ?? 0) === $instanceId) {
                return $job;
            }
        }

        return null;
    }

    #[\Override]
    public function findLatestActiveByTypeInstanceIdAndScheduleId(string $type, int $instanceId, string $scheduleId, int $limit = 100): ?Job
    {
        if ($instanceId <= 0 || $scheduleId === '') {
            return null;
        }

        foreach ($this->findLatestByType($type, $limit) as $job) {
            if ($job->getStatus()->isTerminal()) {
                continue;
            }

            $payload = $job->getPayload();
            if ((int) ($payload['instance_id'] ?? 0) !== $instanceId) {
                continue;
            }

            if ((string) ($payload['schedule_id'] ?? '') !== $scheduleId) {
                continue;
            }

            return $job;
        }

        return null;
    }

    /** @param list<string> $types */
    #[\Override]
    public function findLatestActiveByTypesAndInstanceId(array $types, int $instanceId, int $limitPerType = 40): ?Job
    {
        if (in_array('instance.game.switch', $types, true)) {
            return $this->findLatestForInstance($instanceId, 1, $types, [JobStatus::Queued, JobStatus::Claimed, JobStatus::Running])[0] ?? null;
        }

        $active = [];
        foreach ($types as $type) {
            $jobs = $this->findLatestByType($type, $limitPerType);
            foreach ($jobs as $job) {
                $payload = $job->getPayload();
                if ((int) ($payload['instance_id'] ?? 0) !== $instanceId) {
                    continue;
                }
                if ($job->getStatus()->isTerminal()) {
                    continue;
                }
                $active[] = $job;
                break;
            }
        }

        if ($active === []) {
            return null;
        }

        usort($active, static fn (Job $a, Job $b): int => $b->getCreatedAt() <=> $a->getCreatedAt());

        return $active[0] ?? null;
    }
}
