<?php

declare(strict_types=1);

namespace App\Module\Core\Application\Webhook;

use App\Module\Core\Application\Scheduler\InternalSchedule;
use App\Module\Core\Application\Scheduler\ScheduleExecutionResult;
use App\Module\Core\Application\Scheduler\ScheduleHandlerInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

final readonly class DeliverOutboundWebhooks implements ScheduleHandlerInterface
{
    private const string TABLE = 'outbound_webhook_deliveries';
    private const int MAX_ATTEMPTS = 4;
    private const int BATCH_SIZE = 5;

    public function __construct(
        private Connection $connection,
        private OutboundWebhookSettings $settings,
        private OutboundWebhookTransport $transport,
        private ClockInterface $clock = new NativeClock(),
    ) {
    }

    #[\Override]
    public function type(): string
    {
        return 'core.outbound_webhooks';
    }

    #[\Override]
    public function schedules(): array
    {
        return [new InternalSchedule(
            'system',
            $this->type(),
            'Webhook-Zustellungen',
            $this->type(),
            'core',
            '* * * * *',
            $this->settings->read()['enabled'],
            payload: ['manual_controls' => false],
        )];
    }

    #[\Override]
    public function runDue(?\DateTimeImmutable $now = null): ScheduleExecutionResult
    {
        $now ??= $this->clock->now();
        $this->connection->executeStatement(
            'DELETE FROM '.self::TABLE.' WHERE created_at < :cutoff',
            ['cutoff' => $now->modify('-7 days')],
            ['cutoff' => Types::DATETIME_IMMUTABLE],
        );
        $processed = 0;
        $openedRevision = null;
        $destination = null;
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, endpoint_revision, event_name, job_type, occurred_at, attempts FROM '.self::TABLE
            .' WHERE status = :pending AND available_at <= :now ORDER BY available_at, id LIMIT '.self::BATCH_SIZE,
            ['pending' => 'pending', 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $previousAttempts = (int) $row['attempts'];
            $attemptAt = $this->clock->now();
            if (!$this->claim($id, $previousAttempts, $attemptAt)) {
                continue;
            }

            ++$processed;
            $attempt = $previousAttempts + 1;
            $settings = $this->settings->read(refresh: true);
            if (!$settings['enabled'] || $row['endpoint_revision'] !== $settings['revision']) {
                $this->finish($id, $attempt, 'skipped', 'settings_changed', $attemptAt, countAttempt: false);
                continue;
            }
            if ($previousAttempts >= self::MAX_ATTEMPTS) {
                $this->finish($id, $attempt, 'failed', 'attempts_exhausted', $attemptAt, countAttempt: false);
                continue;
            }
            if ($openedRevision !== $settings['revision']) {
                try {
                    $destination = $this->settings->open($settings);
                } catch (\RuntimeException|\SodiumException) {
                    $this->connection->update(
                        self::TABLE,
                        ['available_at' => $attemptAt, 'attempts' => $previousAttempts],
                        ['id' => $id, 'attempts' => $attempt],
                        ['available_at' => Types::DATETIME_IMMUTABLE],
                    );

                    return ScheduleExecutionResult::failed('Die Webhook-Zugangsdaten konnten nicht geöffnet werden.');
                }
                $openedRevision = $settings['revision'];
            }
            if (null === $destination) {
                $this->finish($id, $attempt, 'skipped', 'settings_changed', $attemptAt, countAttempt: false);
                continue;
            }

            $result = $this->transport->send(
                $destination['url'], $destination['secret'], $id, (string) $row['event_name'],
                (string) $row['job_type'], new \DateTimeImmutable((string) $row['occurred_at']), $attemptAt,
            );
            if ($result['retry'] && $attempt < self::MAX_ATTEMPTS) {
                $retryAt = $attemptAt->modify(sprintf('+%d minutes', 2 ** $attempt));
                $this->finish($id, $attempt, 'pending', $result['outcome'], $retryAt);
                continue;
            }

            $status = 'delivered' === $result['outcome'] ? 'delivered' : 'failed';
            $this->finish($id, $attempt, $status, $result['outcome'], $attemptAt);
        }

        return $processed > 0
            ? ScheduleExecutionResult::success(sprintf('%d Webhook-Einträge verarbeitet.', $processed))
            : ScheduleExecutionResult::skipped('Keine Webhook-Zustellung fällig.');
    }

    #[\Override]
    public function runNow(string $source, string $id, ?\DateTimeImmutable $now = null): ScheduleExecutionResult
    {
        return ScheduleExecutionResult::failed('Webhook-Zustellungen werden über den Scheduler ausgeführt.');
    }

    /** @return list<array<string, mixed>> */
    public function recent(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id, event_name, job_type, status, attempts, outcome, created_at FROM '.self::TABLE
            .' ORDER BY created_at DESC, id DESC LIMIT 25',
        );
    }

    private function claim(string $id, int $attempts, \DateTimeImmutable $now): bool
    {
        return 1 === (int) $this->connection->executeStatement(
            'UPDATE '.self::TABLE.' SET available_at = :lease, attempts = attempts + 1'
            .' WHERE id = :id AND attempts = :attempts AND status = :pending AND available_at <= :now',
            ['lease' => $now->modify('+5 minutes'), 'id' => $id, 'attempts' => $attempts, 'pending' => 'pending', 'now' => $now],
            ['lease' => Types::DATETIME_IMMUTABLE, 'now' => Types::DATETIME_IMMUTABLE],
        );
    }

    private function finish(
        string $id,
        int $attempt,
        string $status,
        string $outcome,
        \DateTimeImmutable $availableAt,
        bool $countAttempt = true,
    ): void {
        $this->connection->update(
            self::TABLE,
            ['status' => $status, 'outcome' => $outcome, 'available_at' => $availableAt, 'attempts' => $countAttempt ? $attempt : $attempt - 1],
            ['id' => $id, 'attempts' => $attempt],
            ['available_at' => Types::DATETIME_IMMUTABLE],
        );
    }
}
