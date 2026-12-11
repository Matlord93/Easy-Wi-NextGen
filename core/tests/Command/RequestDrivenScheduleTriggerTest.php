<?php

declare(strict_types=1);

namespace App\Tests\Command;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class RequestDrivenScheduleTriggerTest extends TestCase
{
    public function testWebFallbackRunsAfterTheRequestProcessExits(): void
    {
        $directory = sys_get_temp_dir().'/easywi-schedule-trigger-'.bin2hex(random_bytes(6));
        $filesystem = new Filesystem();
        $filesystem->mkdir([$directory.'/bin', $directory.'/var/cache', $directory.'/tmp']);

        $binary = $directory.'/php cli; fixture';
        file_put_contents($binary, '#!/bin/sh'."\n".'exec '.escapeshellarg(PHP_BINARY).' "$@"'."\n");
        chmod($binary, 0700);
        file_put_contents($directory.'/db.json', '{}');
        file_put_contents($directory.'/router.php', <<<'PHP'
            <?php
            require getenv('EASYWI_TEST_AUTOLOAD');

            if ($_SERVER['REQUEST_URI'] === '/run') {
                $keys = new \App\Infrastructure\Security\SecretKeyLoader(__DIR__.'/unused.key');
                $config = new \App\Infrastructure\Config\DbConfigProvider(new \App\Infrastructure\Security\CryptoService($keys), $keys, __DIR__.'/db.json');
                $installer = (new \ReflectionClass(\App\Module\Setup\Application\InstallerService::class))->newInstanceWithoutConstructor();
                (new \ReflectionProperty($installer, 'projectDir'))->setValue($installer, __DIR__);
                $subscriber = new \App\Module\Core\Application\Scheduler\RequestDrivenScheduleTriggerSubscriber(
                    __DIR__, 'test config', $config, new \Psr\Log\NullLogger(), $installer, getenv('EASYWI_TEST_PHP'),
                );
                $subscriber->onTerminate();
            }
            echo 'ok';
            PHP);
        file_put_contents($directory.'/bin/console', <<<'PHP'
            <?php
            $directory = dirname(__DIR__);
            file_put_contents($directory.'/worker-started', "started\n", FILE_APPEND | LOCK_EX);
            for ($attempt = 0; $attempt < 250 && !is_file($directory.'/request-process-stopped'); ++$attempt) {
                usleep(20000);
            }
            if (is_file($directory.'/request-process-stopped')) {
                file_put_contents($directory.'/worker-completed', json_encode([$argv, getenv('EASYWI_PHP_BIN')], JSON_THROW_ON_ERROR));
            }
            PHP);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($address);
        $server = new Process([PHP_BINARY, '-d', 'sys_temp_dir='.$directory.'/tmp', '-S', $address, $directory.'/router.php'], $directory, [
            'EASYWI_TEST_AUTOLOAD' => dirname(__DIR__, 2).'/vendor/autoload.php',
            'EASYWI_TEST_PHP' => $binary,
        ]);

        try {
            $server->start();
            $context = stream_context_create(['http' => ['timeout' => 5]]);
            self::waitUntil(static fn (): bool => @file_get_contents('http://'.$address.'/ready', false, $context) === 'ok');

            self::assertSame('ok', file_get_contents('http://'.$address.'/run', false, $context));
            self::assertFileDoesNotExist($directory.'/var/cache/.run_schedules_last_trigger');
            $filesystem->mkdir($directory.'/srv/setup/state');
            touch($directory.'/srv/setup/state/install.lock');

            $cronLock = $directory.'/tmp/easywi-run-schedules.lock';
            touch($cronLock);
            self::assertSame('ok', file_get_contents('http://'.$address.'/run', false, $context));
            self::assertFileDoesNotExist($directory.'/var/cache/.run_schedules_last_trigger');
            unlink($cronLock);

            self::assertSame('ok', file_get_contents('http://'.$address.'/run', false, $context));
            self::waitUntil(static fn (): bool => is_file($directory.'/worker-started'));
            self::assertSame('ok', file_get_contents('http://'.$address.'/run', false, $context));
            self::assertFileDoesNotExist($directory.'/worker-completed');

            $server->stop(0);
            self::assertFalse($server->isRunning());
            touch($directory.'/request-process-stopped');
            self::waitUntil(static fn (): bool => is_file($directory.'/worker-completed') && filesize($directory.'/worker-completed') > 0);
            self::assertSame("started\n", file_get_contents($directory.'/worker-started'));
            self::assertSame([
                [$directory.'/bin/console', 'app:run-schedules', '--once', '--no-interaction', '--env=test config'],
                $binary,
            ], json_decode((string) file_get_contents($directory.'/worker-completed'), true, flags: JSON_THROW_ON_ERROR));
        } finally {
            $server->stop(0);
            $filesystem->remove($directory);
        }
    }

    /** @param callable(): bool $condition */
    private static function waitUntil(callable $condition): void
    {
        for ($attempt = 0; $attempt < 250; ++$attempt) {
            clearstatcache();
            if ($condition()) {
                return;
            }
            usleep(20000);
        }

        self::fail('Timed out waiting for the scheduler test process.');
    }
}
