<?php

declare(strict_types=1);

namespace App\Repository;

use App\Module\Core\Domain\Entity\AuditLog;
use App\Module\Core\Application\AuditLogFilter;

/** @extends \App\Repository\EntityRepositoryQueryInterface<AuditLog> */
interface AuditLogRepositoryInterface extends \App\Repository\EntityRepositoryQueryInterface
{
    public function findLatestHash(): ?string;

    /** @return list<array<string, mixed>> */
    public function searchSummaries(AuditLogFilter $filter, int $limit = 100): array;

    /** @param list<string> $actions */
    public function deleteRoutineActionsOlderThan(array $actions, \DateTimeImmutable $cutoff): int;

    /**
     * @param list<string> $actions
     * @return AuditLog[]
     */
    public function findRecentByActions(array $actions, int $limit = 50): array;
}
