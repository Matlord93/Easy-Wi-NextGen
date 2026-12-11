<?php

declare(strict_types=1);

namespace App\Module\Core\Application\Scheduler;

use App\Infrastructure\Config\DbConfigProvider;
use App\Module\Setup\Application\InstallerService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

final class RequestDrivenScheduleTriggerSubscriber implements EventSubscriberInterface
{
    private const int TRIGGER_INTERVAL_SECONDS = 60;

    public function __construct(
        private readonly string $projectDir,
        private readonly string $kernelEnvironment,
        private readonly DbConfigProvider $configProvider,
        private readonly LoggerInterface $logger,
        private readonly InstallerService $installer,
        #[Autowire('%env(default:app.php_cli_binary_default:EASYWI_PHP_BIN)%')] private readonly string $phpCliBinary = '',
    ) {
    }

    /** @return array{'kernel.terminate': string} */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => 'onTerminate'];
    }

    public function onTerminate(): void
    {
        if (\PHP_SAPI === 'cli' || !$this->installer->isLocked() || !$this->configProvider->exists()) {
            return;
        }

        $cacheDir = rtrim($this->projectDir, '/') . '/var/cache';
        if (!is_dir($cacheDir)) {
            return;
        }

        $lockPath = $cacheDir . '/.run_schedules_trigger.lock';
        $lockHandle = @fopen($lockPath, 'c+e');
        if ($lockHandle === false) {
            return;
        }
        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            return;
        }

        try {
            $now = time();
            $marker = $cacheDir . '/.run_schedules_last_trigger';
            $last = is_file($marker) ? (int) @file_get_contents($marker) : 0;
            if ($last > 0 && ($now - $last) < self::TRIGGER_INTERVAL_SECONDS) {
                return;
            }

            $schedulerLockPath = sprintf('%s/easywi-run-schedules.lock', sys_get_temp_dir());
            if (is_file($schedulerLockPath) && $now - (int) @filemtime($schedulerLockPath) < self::TRIGGER_INTERVAL_SECONDS) {
                return;
            }

            @file_put_contents($marker, (string) $now);
            $this->launchScheduler();
        } catch (\Throwable $exception) {
            $this->logger->warning('scheduler.request_trigger_failed', ['exception' => $exception]);
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    private function launchScheduler(): void
    {
        $binary = $this->resolvePhpCliBinary();
        $console = $this->projectDir . '/bin/console';
        if (!is_file($console) || !is_readable($console)) {
            throw new \RuntimeException('The scheduler console entry point is unavailable.');
        }

        // The launcher exits immediately. The worker inherits neither request I/O nor a hangup handler.
        (new Process([
            '/bin/sh', '-c', 'trap \'\' HUP; "$@" </dev/null >/dev/null 2>&1 &', 'easywi-scheduler',
            $binary, $console, 'app:run-schedules', '--once', '--no-interaction', '--env=' . $this->kernelEnvironment,
        ], $this->projectDir, ['EASYWI_PHP_BIN' => $binary], null, 5))->mustRun();
    }

    private function resolvePhpCliBinary(): string
    {
        $finder = new ExecutableFinder();
        $candidates = [
            trim($this->phpCliBinary),
            PHP_BINDIR . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            (new PhpExecutableFinder())->find(false),
        ];
        foreach ($candidates as $candidate) {
            if (!is_string($candidate) || $candidate === '') {
                continue;
            }
            if (!str_starts_with($candidate, '/')) {
                $candidate = str_contains($candidate, '/') ? realpath($candidate) : $finder->find($candidate);
            }
            if (!is_string($candidate) || !is_file($candidate) || !is_executable($candidate)) {
                continue;
            }

            try {
                $probe = new Process([$candidate, '-r', 'exit(PHP_SAPI === "cli" && PHP_VERSION_ID >= 80401 ? 0 : 1);'], timeout: 3);
                if ($probe->run() === 0) {
                    return $candidate;
                }
            } catch (ExceptionInterface) {
                continue;
            }
        }

        throw new \RuntimeException('No supported PHP CLI binary available. Configure EASYWI_PHP_BIN.');
    }
}
