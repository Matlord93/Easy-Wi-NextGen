<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application\Status;

use App\Repository\InstanceRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;

final class StatusBatchUpdater
{
    public function __construct(
        private readonly InstanceRepositoryInterface $instanceRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    public function apply(array $items): int
    {
        $ids = [];
        foreach ($items as $item) {
            if (is_numeric($item['server_id'] ?? null)) {
                $ids[] = (int) $item['server_id'];
            }
        }

        if ($ids === []) {
            return 0;
        }

        $instances = $this->instanceRepository->findBy(['id' => array_values(array_unique($ids))]);
        $indexed = [];
        foreach ($instances as $instance) {
            $indexed[(int) $instance->getId()] = $instance;
        }

        $updated = 0;
        foreach ($items as $item) {
            $instanceId = is_numeric($item['server_id'] ?? null) ? (int) $item['server_id'] : null;
            if ($instanceId === null || !isset($indexed[$instanceId])) {
                continue;
            }

            $instance = $indexed[$instanceId];
            $observedAt = $this->parseDateTime($item['observed_at'] ?? null) ?? new \DateTimeImmutable();
            if ($instance->getQueryCheckedAt() > $observedAt) {
                continue;
            }

            $cache = $instance->getQueryStatusCache();
            if ($this->parseDateTime($cache['invalidated_at'] ?? null) > $observedAt) {
                continue;
            }
            $cache['reachable'] = (bool) ($item['reachable'] ?? false);
            $cache['status'] = is_string($item['status'] ?? null) ? strtolower((string) $item['status']) : 'offline';
            $cache['players'] = is_numeric($item['players_online'] ?? null) ? (int) $item['players_online'] : null;
            $cache['max_players'] = is_numeric($item['players_max'] ?? null) ? (int) $item['players_max'] : null;
            $cache['map'] = is_string($item['map'] ?? null) && trim((string) $item['map']) !== '' ? (string) $item['map'] : null;
            $cache['latency_ms'] = is_numeric($item['latency_ms'] ?? null) ? (int) $item['latency_ms'] : null;
            $cache['error'] = is_string($item['error'] ?? null) ? (string) $item['error'] : null;
            $cache['raw'] = \App\Infrastructure\Config\JsonArray::fromValue($item['raw'] ?? null);
            $cache['message'] = $cache['error'];
            unset($cache['result']);
            if ($cache['reachable'] && in_array($cache['runtime_status'] ?? null, ['offline', 'crashed', 'starting'], true)) {
                unset($cache['runtime_status'], $cache['runtime_checked_at']);
            }

            $cache['observed_at'] = $observedAt->format(DATE_ATOM);

            $instance->setQueryStatusCache($cache);
            $instance->setQueryCheckedAt($observedAt);
            $this->entityManager->persist($instance);
            $updated++;
        }

        if ($updated > 0) {
            $this->entityManager->flush();
        }

        return $updated;
    }

    private function parseDateTime(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
