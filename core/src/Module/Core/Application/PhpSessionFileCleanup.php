<?php

declare(strict_types=1);

namespace App\Module\Core\Application;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class PhpSessionFileCleanup
{
    public function __construct(
        private AppSettingsServiceInterface $settings,
        #[Autowire('%app.session_save_path%')]
        private string $sessionSavePath,
    ) {
    }

    /** @return array{deleted: int, failed: int} */
    public function run(\DateTimeImmutable $now): array
    {
        $result = ['deleted' => 0, 'failed' => 0];
        if (!is_dir($this->sessionSavePath)) {
            if (file_exists($this->sessionSavePath) || is_link($this->sessionSavePath)) {
                throw new \RuntimeException('PHP session storage is not a directory.');
            }

            return $result;
        }

        $idleInterval = new \DateInterval(sprintf('PT%dM', $this->settings->getSessionIdleTimeoutMinutes()));
        $cutoff = $now->sub($idleInterval)->getTimestamp();
        foreach (new \DirectoryIterator($this->sessionSavePath) as $entry) {
            if (preg_match('/\Asess_[A-Za-z0-9,-]+\z/', $entry->getFilename()) !== 1) {
                continue;
            }
            $path = $entry->getPathname();
            $before = self::expiredFile($path, $cutoff);
            if ($before === null) {
                continue;
            }

            $stream = @fopen($path, 'r+b');
            if ($stream === false) {
                if (self::expiredFile($path, $cutoff) === $before) {
                    ++$result['failed'];
                }

                continue;
            }

            try {
                if (!@flock($stream, LOCK_EX | LOCK_NB, $wouldBlock)) {
                    if ($wouldBlock !== 1) {
                        ++$result['failed'];
                    }

                    continue;
                }
                // A request may have refreshed or replaced the file while cleanup opened it.
                $opened = fstat($stream);
                if ($opened === false || $opened['dev'] !== $before['dev'] || $opened['ino'] !== $before['ino']
                    || $opened['mtime'] !== $before['mtime'] || self::expiredFile($path, $cutoff) !== $before) {
                    continue;
                }

                if (@unlink($path)) {
                    ++$result['deleted'];
                } elseif (self::expiredFile($path, $cutoff) === $before) {
                    ++$result['failed'];
                }
            } finally {
                fclose($stream);
            }
        }

        return $result;
    }

    /** @return array{dev: int, ino: int, mtime: int}|null */
    private static function expiredFile(string $path, int $cutoff): ?array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['mtime'] > $cutoff) {
            return null;
        }

        return ['dev' => $stat['dev'], 'ino' => $stat['ino'], 'mtime' => $stat['mtime']];
    }
}
