<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application\Query;

use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Gameserver\Application\InstanceQueryService;
use App\Module\Ports\Infrastructure\Repository\PortBlockRepositoryInterface;

final class QuerySmokeService implements QuerySmokeRunnerInterface
{
    public function __construct(
        private readonly InstanceQueryService $instanceQueryService,
        private readonly PortBlockRepositoryInterface $portBlockRepository,
        private readonly TemplateEngineFamilyResolver $engineFamilyResolver,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    #[\Override]
    public function run(Instance $instance, bool $retryOnTimeout = true): array
    {
        $attempts = [];
        $attempt = $this->runAttempt($instance, 1);
        $attempts[] = $attempt;

        if ($retryOnTimeout && ($attempt['error_code'] ?? null) === 'QUERY_TIMEOUT') {
            $attempts[] = $this->runAttempt($instance, 2);
        }

        $final = $attempts[count($attempts) - 1];

        return [
            'engine' => $this->engineFamilyResolver->resolve($instance->getTemplate()),
            'instance_id' => $instance->getId(),
            'game' => $instance->getTemplate()->getGameKey(),
            'ok' => (bool) ($final['ok'] ?? false),
            'players' => $final['players'] ?? null,
            'max_players' => $final['max_players'] ?? null,
            'map' => $final['map'] ?? null,
            'latency_ms' => $final['latency_ms'] ?? null,
            'request_id' => $final['request_id'] ?? '',
            'debug' => $final['debug'] ?? [],
            'attempts' => $attempts,
            'error_code' => $final['error_code'] ?? null,
            'error_message' => $final['error_message'] ?? null,
        ];
    }

    /** @return array<string,mixed> */
    private function runAttempt(Instance $instance, int $attempt): array
    {
        $portBlock = $this->portBlockRepository->findByInstance($instance);
        $requestId = sprintf('query-smoke-%d-%d-%d', ($instance->getId() ?? 0), $attempt, time());

        try {
            $spec = $this->instanceQueryService->resolveQuerySpec($instance, $portBlock);
        } catch (\Throwable $e) {
            return [
                'attempt' => $attempt,
                'ok' => false,
                'error_code' => 'INVALID_INSTANCE_HOST',
                'error_message' => $e->getMessage(),
                'request_id' => $requestId,
                'debug' => [],
            ];
        }

        $snapshot = $spec->isSupported() ? $this->instanceQueryService->getSnapshot($instance, $portBlock, true) : [];
        $result = JsonArray::orEmpty($snapshot['result'] ?? null);
        $reported = JsonArray::orEmpty($result['reported'] ?? null);
        $message = JsonMap::strings($result)['error'] ?? null;
        if ($message !== null && trim($message) === '') {
            $message = null;
        }
        $online = match ($result['online'] ?? null) {
            true => true,
            false => false,
            default => null,
        };
        [$errorCode, $errorMessage] = match (true) {
            !$spec->isSupported() => ['QUERY_UNSUPPORTED', 'No supported network query is configured.'],
            ($snapshot['fresh'] ?? false) !== true || ($online === null && $message === null) => is_string($snapshot['queued_at'] ?? null)
                ? ['QUERY_PENDING', 'Waiting for an agent query result.']
                : ['QUERY_NO_RESULT', 'No current network query result is available.'],
            $message !== null => [$this->resolveErrorCode($message), $message],
            $online === false => ['INSTANCE_OFFLINE', 'The network query could not reach the server.'],
            default => [null, null],
        };

        return [
            'attempt' => $attempt,
            'ok' => $errorCode === null,
            'players' => isset($reported['players']) && is_numeric($reported['players']) ? (int) $reported['players'] : null,
            'max_players' => isset($reported['max_players']) && is_numeric($reported['max_players']) ? (int) $reported['max_players'] : null,
            'map' => is_string($reported['map'] ?? null) ? (string) $reported['map'] : null,
            'latency_ms' => isset($result['latency_ms']) && is_numeric($result['latency_ms']) ? (int) $result['latency_ms'] : null,
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
            'request_id' => $requestId,
            'debug' => [
                'resolved_host' => $spec->getHost(),
                'resolved_port' => $spec->getPort(),
                'resolved_protocol' => $spec->getType(),
                'timeout_ms' => $spec->getTimeoutMs(),
                'host_source' => $spec->getExtra()['resolved_host_source'] ?? null,
                'port_source' => $spec->getExtra()['resolved_port_source'] ?? null,
                'last_error_code' => $errorCode,
                'last_error_message' => $errorMessage,
            ],
        ];
    }

    private function resolveErrorCode(?string $message): ?string
    {
        $error = strtolower(trim((string) $message));
        if ($error === '') {
            return null;
        }
        if (str_contains($error, 'timeout')) {
            return 'QUERY_TIMEOUT';
        }
        if (str_contains($error, 'connection refused')) {
            return 'CONNECTION_REFUSED';
        }

        return 'INSTANCE_OFFLINE';
    }
}
