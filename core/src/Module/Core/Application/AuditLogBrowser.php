<?php

declare(strict_types=1);

namespace App\Module\Core\Application;

use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Config\ScalarValue;
use App\Repository\AuditLogRepositoryInterface;

/**
 * @phpstan-type AuditEntry array{id: int, action: string, actor: ?string, actorType: ?string, agentSource: bool, agentId: ?string, createdAt: \DateTimeImmutable, payload: ?string, payloadHidden: bool, hashPrev: ?string, hashCurrent: string}
 * @psalm-type AuditEntry = array{id: int, action: string, actor: ?string, actorType: ?string, agentSource: bool, agentId: ?string, createdAt: \DateTimeImmutable, payload: ?string, payloadHidden: bool, hashPrev: ?string, hashCurrent: string}
 */
final readonly class AuditLogBrowser
{
    public function __construct(private AuditLogRepositoryInterface $repository, private JobPayloadMasker $payloadMasker)
    {
    }

    /** @return array{entries: list<AuditEntry>, older: ?int, newer: ?int} */
    public function page(AuditLogFilter $filter, int $size, bool $includePayload = true): array
    {
        $rows = $this->repository->searchSummaries($filter, $size + 1);
        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        if ($filter->after !== null) {
            $rows = array_reverse($rows);
        }
        $entries = array_map(fn (array $row): array => $this->normalize($row, $filter->actorId !== null, $includePayload), $rows);
        if ($entries === []) {
            return ['entries' => [], 'older' => null, 'newer' => null];
        }
        $first = $entries[0]['id'];
        $last = $entries[count($entries) - 1]['id'];

        return [
            'entries' => $entries,
            'older' => $filter->after !== null || $hasMore ? $last : null,
            'newer' => $filter->before !== null || ($filter->after !== null && $hasMore) ? $first : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return AuditEntry
     */
    private function normalize(array $row, bool $customerView, bool $includePayload): array
    {
        $strings = JsonMap::strings($row);
        $action = $strings['action'] ?? '';
        $actor = $strings['actor_email'] ?? null;
        $preview = $strings['payload_preview'] ?? '{}';
        $metricsRecorded = $action === 'agent.metrics.batch_recorded';
        $agentSource = !$customerView && $metricsRecorded && $actor === null;
        $data = $includePayload || $agentSource ? JsonMap::decode($preview) : null;
        $agentId = $agentSource ? (JsonMap::strings($data)['agent_id'] ?? null) : null;
        if ($agentId === null || trim($agentId) === '' || mb_strlen($agentId) > 64 || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $agentId) !== 0) {
            $agentId = null;
        }
        if ($customerView && $metricsRecorded && $data !== null) {
            unset($data['agent_id']);
        }
        $hidePayload = !$includePayload || ($customerView && ($data === null || ($data['_truncated'] ?? false) === true));
        $payload = match (true) {
            $hidePayload => null,
            $data === null => $this->payloadMasker->maskText($preview),
            default => json_encode($this->payloadMasker->maskPayload($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };

        return [
            'id' => ScalarValue::integer($row['id'] ?? null, 0),
            'action' => $action,
            'actor' => $actor,
            'actorType' => $strings['actor_type'] ?? null,
            'agentSource' => $agentSource,
            'agentId' => $agentId,
            'createdAt' => new \DateTimeImmutable($strings['created_at'] ?? ''),
            'payload' => is_string($payload) && $payload !== '[]' ? $payload : null,
            'payloadHidden' => $hidePayload,
            'hashPrev' => $strings['hash_prev'] ?? null,
            'hashCurrent' => $strings['hash_current'] ?? '',
        ];
    }
}
