<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\Application;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Application\SshHostKeyVerifier;
use App\Module\Core\Domain\Entity\Webspace;
use App\Repository\WebspaceSftpCredentialRepository;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use Psr\Log\LoggerInterface;

final class SftpFilesystemService implements SftpFilesystemServiceInterface
{
    public function __construct(
        private readonly AppSettingsServiceInterface $settingsService,
        private readonly WebspaceSftpCredentialRepository $credentialRepository,
        private readonly EncryptionServiceInterface $encryptionService,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<int, array{name: string, path: string, type: string, size: ?int, last_modified: ?int}>
     */
    #[\Override]
    public function list(Webspace $webspace, string $path): array
    {
        $storage = $this->buildFilesystem($webspace);
        $path = $this->normalizePath($path);
        $entries = [];

        foreach ($storage->listContents($path, false) as $item) {
            $entries[] = [
                'name' => basename($item->path()),
                'path' => $item->path(),
                'type' => $item->type(),
                'size' => $item instanceof \League\Flysystem\FileAttributes ? $item->fileSize() : null,
                'last_modified' => $item->lastModified(),
            ];
        }

        usort($entries, static function (array $left, array $right): int {
            if ($left['type'] !== $right['type']) {
                return $left['type'] === 'dir' ? -1 : 1;
            }

            return strcasecmp($left['name'], $right['name']);
        });

        return $entries;
    }

    #[\Override]
    public function read(Webspace $webspace, string $path): string
    {
        return $this->buildFilesystem($webspace)->read($this->normalizePath($path));
    }

    /**
     * @param resource $stream
     */
    #[\Override]
    public function writeStream(Webspace $webspace, string $path, $stream): void
    {
        $this->buildFilesystem($webspace)->writeStream($this->normalizePath($path), self::requireStream($stream));
    }

    #[\Override]
    public function write(Webspace $webspace, string $path, string $content): void
    {
        $this->buildFilesystem($webspace)->write($this->normalizePath($path), $content);
    }

    #[\Override]
    public function delete(Webspace $webspace, string $path): void
    {
        $path = $this->normalizePath($path);
        $storage = $this->buildFilesystem($webspace);

        if ($storage->fileExists($path)) {
            $storage->delete($path);
            return;
        }

        if ($storage->directoryExists($path)) {
            $storage->deleteDirectory($path);
            return;
        }

        throw new \RuntimeException('Entry not found.');
    }

    #[\Override]
    public function move(Webspace $webspace, string $source, string $destination): void
    {
        $this->buildFilesystem($webspace)->move(
            $this->normalizePath($source),
            $this->normalizePath($destination),
        );
    }

    #[\Override]
    public function fileSize(Webspace $webspace, string $path): int
    {
        return $this->buildFilesystem($webspace)->fileSize($this->normalizePath($path));
    }

    #[\Override]
    public function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));

        if ($path === '' || $path === '/') {
            return '';
        }

        if (str_contains($path, "\0")) {
            throw new \InvalidArgumentException('Invalid path.');
        }

        if (str_starts_with($path, '/')) {
            throw new \InvalidArgumentException('Absolute paths are not allowed.');
        }

        if (preg_match('/^[A-Za-z]:/', $path) === 1) {
            throw new \InvalidArgumentException('Absolute paths are not allowed.');
        }

        $segments = array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== '');
        $safe = [];

        foreach ($segments as $segment) {
            if ($segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw new \InvalidArgumentException('Path traversal is not allowed.');
            }

            $safe[] = $segment;
        }

        return implode('/', $safe);
    }

    private function buildFilesystem(Webspace $webspace): FilesystemOperator
    {
        try {
            $credential = $this->credentialRepository->findOneByWebspace($webspace);
            if ($credential === null) {
                throw new \RuntimeException('SFTP credentials are not provisioned yet.');
            }

            $host = $this->settingsService->getSftpHost();
            if ($host === null || $host === '') {
                throw new \RuntimeException('SFTP host is not configured.');
            }

            $port = $this->settingsService->getSftpPort();
            $username = $credential->getUsername();
            $password = $this->encryptionService->decrypt($credential->getEncryptedPassword());
            $root = rtrim($webspace->getPath(), '/');

            $fingerprint = (new SshHostKeyVerifier())->requireFingerprint($webspace->getNode()->getSftpHostFingerprint());
            $provider = new SftpConnectionProvider(
                host: $host,
                username: $username,
                password: $password,
                port: $port,
                useAgent: false,
                timeout: 10,
                hostFingerprint: $fingerprint,
            );

            $adapter = new SftpAdapter($provider, $root);

            return new Filesystem($adapter);
        } catch (\Throwable $exception) {
            $this->logger->error('sftp.filesystem_build_failed', [
                'webspace_id' => $webspace->getId(),
                'exception' => $exception,
            ]);

            throw new \RuntimeException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @param mixed $value A supplied stream may be invalid or already closed.
     * @return resource
     */
    private static function requireStream(mixed $value)
    {
        if (!is_resource($value)) {
            throw new \InvalidArgumentException('Upload stream is invalid.');
        }

        return $value;
    }
}
