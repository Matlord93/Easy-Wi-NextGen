<?php

declare(strict_types=1);

namespace App\Tests\Module\Core\Application;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\PhpSessionFileCleanup;
use App\Module\Core\Application\Scheduler\SessionFilesCleanupScheduleHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;

final class PhpSessionFileCleanupTest extends TestCase
{
    private string $workspace;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir().'/easywi-php-sessions-'.bin2hex(random_bytes(8));
        (new Filesystem())->mkdir($this->workspace.'/shared/var/sessions/prod');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->workspace);
    }

    public function testConfiguredIdleAgeOnlyRemovesUnlockedSessionFilesInCurrentEnvironment(): void
    {
        $now = new \DateTimeImmutable('2026-03-29T03:15:00', new \DateTimeZone('Europe/Berlin'));
        $cutoff = $now->getTimestamp() - 45 * 60;
        $shared = $this->workspace.'/shared/var';
        self::assertTrue(symlink($shared, $this->workspace.'/var'));
        $savePath = $this->workspace.'/var/sessions/prod';
        $session = $this->writeStaleFile($savePath.'/sess_Az0,-14', $cutoff);
        $recent = $this->writeStaleFile($savePath.'/sess_recent', $cutoff + 1);
        $locked = $this->writeStaleFile($savePath.'/sess_locked', $cutoff - 1);
        $ignored = $this->writeStaleFile($savePath.'/prefs', $cutoff - 1);
        $invalid = $this->writeStaleFile($savePath.'/sess_invalid.php', $cutoff - 1);
        $outside = $this->writeStaleFile($this->workspace.'/sess_outside', $cutoff - 1);
        $link = $savePath.'/sess_link';
        self::assertTrue(symlink($outside, $link));
        $directory = $savePath.'/sess_nested';
        $otherEnvironment = $shared.'/sessions/dev';
        (new Filesystem())->mkdir([$directory, $otherEnvironment]);
        $nested = $this->writeStaleFile($directory.'/sess_nested', $cutoff - 1);
        $dev = $this->writeStaleFile($otherEnvironment.'/sess_dev', $cutoff - 1);

        $stream = fopen($locked, 'r+b');
        self::assertIsResource($stream);
        try {
            self::assertTrue(flock($stream, LOCK_EX | LOCK_NB));
            self::assertSame(['deleted' => 1, 'failed' => 0], $this->cleanup($savePath)->run($now));
            self::assertFileDoesNotExist($session);
            foreach ([$recent, $locked, $ignored, $invalid, $outside, $link, $nested, $dev] as $path) {
                self::assertFileExists($path);
            }
        } finally {
            fclose($stream);
        }

        self::assertSame(['deleted' => 1, 'failed' => 0], $this->cleanup($savePath)->run($now));
        self::assertFileDoesNotExist($locked);
    }

    public function testSchedulerChecksEveryFifteenMinutesAndSupportsManualCleanup(): void
    {
        $now = new \DateTimeImmutable('2026-12-01T10:01:00+00:00');
        $cutoff = $now->modify('-45 minutes')->getTimestamp();
        $savePath = $this->workspace.'/shared/var/sessions/prod';
        $handler = new SessionFilesCleanupScheduleHandler($this->cleanup($savePath), new ArrayAdapter());
        $schedule = $handler->schedules()[0];

        self::assertTrue($schedule->enabled);
        self::assertSame('*/15 * * * *', $schedule->cronExpression);
        self::assertSame('success', $handler->runDue($now)->status);
        $manual = $this->writeStaleFile($savePath.'/sess_manual', $cutoff);
        self::assertSame('skipped', $handler->runDue($now->modify('+1 minute'))->status);
        self::assertFileExists($manual);
        self::assertSame('failed', $handler->runNow('system', 'other', $now)->status);
        self::assertSame('success', $handler->runNow('system', $schedule->id, $now)->status);
        self::assertFileDoesNotExist($manual);

        $automatic = $this->writeStaleFile($savePath.'/sess_automatic', $cutoff);
        self::assertSame('success', $handler->runDue($now->modify('+14 minutes'))->status);
        self::assertFileDoesNotExist($automatic);
    }

    public function testMissingDirectoryDoesNotNeedCleanup(): void
    {
        self::assertSame(['deleted' => 0, 'failed' => 0], $this->cleanup($this->workspace.'/absent')->run(new \DateTimeImmutable()));
    }

    private function cleanup(string $savePath): PhpSessionFileCleanup
    {
        $settings = $this->createStub(AppSettingsServiceInterface::class);
        $settings->method('getSessionIdleTimeoutMinutes')->willReturn(45);

        return new PhpSessionFileCleanup($settings, $savePath);
    }

    private function writeStaleFile(string $path, int $mtime): string
    {
        self::assertSame(4, file_put_contents($path, 'test'));
        self::assertTrue(touch($path, $mtime));

        return $path;
    }
}
