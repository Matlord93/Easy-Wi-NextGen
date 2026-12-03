<?php

declare(strict_types=1);

namespace App\Repository;

use App\Module\Core\Application\AuditLogFilter;
use App\Module\Core\Domain\Entity\AuditLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AuditLog>
 */
final class AuditLogRepository extends ServiceEntityRepository implements AuditLogRepositoryInterface
{
    private const int PAYLOAD_PREVIEW_LENGTH = 4000;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditLog::class);
    }

    #[\Override]
    public function findLatestHash(): ?string
    {
        $result = ScalarQueryResult::nullableRow($this->createQueryBuilder('audit')
            ->select('audit.hashCurrent')
            ->orderBy('audit.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult());

        if ($result === null) {
            return null;
        }

        return ScalarQueryResult::nullableString($result['hashCurrent'] ?? null);
    }

    /** @return list<array<string, mixed>> */
    #[\Override]
    public function searchSummaries(AuditLogFilter $filter, int $limit = 100): array
    {
        $limit = max(1, min(10000, $limit));
        $conditions = [];
        $parameters = ['payloadLimit' => self::PAYLOAD_PREVIEW_LENGTH, 'limit' => $limit];
        $types = ['payloadLimit' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER];
        if ($filter->action !== null) {
            $conditions[] = "audit.action LIKE :action ESCAPE '!'";
            $parameters['action'] = strtr($filter->action, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        }
        if ($filter->actorId !== null) {
            $conditions[] = 'audit.actor_id = :actorId';
            $parameters['actorId'] = $filter->actorId;
            $types['actorId'] = ParameterType::INTEGER;
        }
        if ($filter->actorEmail !== null) {
            $conditions[] = 'LOWER(actor.email) = :actorEmail';
            $parameters['actorEmail'] = strtolower($filter->actorEmail);
        }
        if ($filter->since !== null) {
            $conditions[] = 'audit.created_at >= :since';
            $parameters['since'] = $filter->since->format('Y-m-d H:i:s');
        }
        if ($filter->until !== null) {
            $conditions[] = 'audit.created_at <= :until';
            $parameters['until'] = $filter->until->format('Y-m-d H:i:s');
        }
        if ($filter->before !== null) {
            $conditions[] = 'audit.id < :before';
            $parameters['before'] = $filter->before;
            $types['before'] = ParameterType::INTEGER;
        }
        if ($filter->after !== null) {
            $conditions[] = 'audit.id > :after';
            $parameters['after'] = $filter->after;
            $types['after'] = ParameterType::INTEGER;
        }
        $where = [] === $conditions ? '' : 'WHERE '.implode(' AND ', $conditions);
        $direction = $filter->after === null ? 'DESC' : 'ASC';

        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT audit.id, audit.action, audit.created_at, audit.hash_prev, audit.hash_current, SUBSTRING(audit.payload, 1, :payloadLimit) AS payload_preview, actor.email AS actor_email, actor.type AS actor_type FROM audit_logs audit LEFT JOIN users actor ON actor.id = audit.actor_id '.$where.' ORDER BY audit.id '.$direction.' LIMIT :limit',
            $parameters,
            $types,
        );
    }

    /** @param list<string> $actions */
    #[\Override]
    public function deleteRoutineActionsOlderThan(array $actions, \DateTimeImmutable $cutoff): int
    {
        if ($actions === []) {
            return 0;
        }

        return (int) $this->createQueryBuilder('audit')
            ->delete()
            ->andWhere('audit.action IN (:actions)')
            ->andWhere('audit.createdAt < :cutoff')
            ->setParameter('actions', $actions)
            ->setParameter('cutoff', $cutoff, \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    /**
     * @param list<string> $actions
     * @return AuditLog[]
     */
    #[\Override]
    public function findRecentByActions(array $actions, int $limit = 50): array
    {
        if ($actions === []) {
            return [];
        }

        return EntityQueryResult::all($this->createQueryBuilder('audit')
            ->andWhere('audit.action IN (:actions)')
            ->setParameter('actions', $actions)
            ->orderBy('audit.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery(), \App\Module\Core\Domain\Entity\AuditLog::class);
    }
}
