<?php

declare(strict_types=1);

namespace App\Module\Core\Application\Scheduler;

use App\Module\Core\Application\PhpSessionFileCleanup;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final readonly class SessionFilesCleanupScheduleHandler implements ScheduleHandlerInterface
{
    private const int INTERVAL_SECONDS = 900;

    public function __construct(private PhpSessionFileCleanup $cleanup, private CacheInterface $cache)
    {
    }

    #[\Override]
    public function type(): string
    {
        return 'cleanup.session_files';
    }

    #[\Override]
    public function schedules(): array
    {
        return [new InternalSchedule('system', $this->type(), 'PHP-Sitzungsdateien bereinigen', $this->type(), 'core', '*/15 * * * *', true)];
    }

    #[\Override]
    public function runDue(?\DateTimeImmutable $now = null): ScheduleExecutionResult
    {
        $now ??= new \DateTimeImmutable();
        $executed = false;
        $result = $this->cache->get('retention.session_files.'.intdiv($now->getTimestamp(), self::INTERVAL_SECONDS), function (ItemInterface $item) use ($now, &$executed): ScheduleExecutionResult {
            $item->expiresAfter(self::INTERVAL_SECONDS * 2);
            $executed = true;

            return $this->runCleanup($now);
        });

        return $executed ? $result : ScheduleExecutionResult::skipped('PHP session files already checked in this interval.');
    }

    #[\Override]
    public function runNow(string $source, string $id, ?\DateTimeImmutable $now = null): ScheduleExecutionResult
    {
        return $source === 'system' && $id === $this->type()
            ? $this->runCleanup($now ?? new \DateTimeImmutable())
            : ScheduleExecutionResult::failed('Unknown PHP session file cleanup schedule.');
    }

    private function runCleanup(\DateTimeImmutable $now): ScheduleExecutionResult
    {
        $result = $this->cleanup->run($now);
        if ($result['failed'] > 0) {
            return ScheduleExecutionResult::failed(sprintf('Deleted %d expired PHP session files. Could not clean up %d files.', $result['deleted'], $result['failed']));
        }

        return ScheduleExecutionResult::success(sprintf('Deleted %d expired PHP session files.', $result['deleted']));
    }
}
