<?php

declare(strict_types=1);

namespace App\Module\Core\Application;



final class CoreReleaseChecker
{
    private const CHECKSUMS_ASSET = 'checksums-core.txt';
    private const SIGNATURE_ASSET = 'checksums-core.txt.asc';
    private const STATIC_CORE_ASSETS = ['easywi-core.tar.gz', 'easywi-core.zip'];

    public const CHANNEL_STABLE = GithubReleaseResolver::CHANNEL_STABLE;
    public const CHANNEL_BETA = GithubReleaseResolver::CHANNEL_BETA;
    public const CHANNEL_DEV = GithubReleaseResolver::CHANNEL_DEV;
    /** @deprecated use CHANNEL_DEV */
    public const CHANNEL_ALPHA = GithubReleaseResolver::CHANNEL_ALPHA;

    public function __construct(
        private readonly string $repository,
        private readonly string $channel = self::CHANNEL_STABLE,
        private readonly ?GithubReleaseResolver $releaseResolver = null,
    ) {
    }

    public function getRepository(): string
    {
        return $this->repository;
    }

    public function getChannel(): string
    {
        return $this->resolver()->normalizeChannel($this->channel);
    }

    /**
     * @return array{version:string,download_url:string,checksums_url:string,signature_url:?string,asset_name:string,channel:string,release_notes:?string}|null
     */
    public function getReleasePackageForChannel(string $channel, ?string $targetVersion = null, bool $force = false): ?array
    {
        if (trim($this->getRepository()) === '') {
            return null;
        }

        return $this->resolver()->getLatestAssetMatching(
            $this->getRepository(),
            $channel,
            self::coreAssetMatcher(),
            self::CHECKSUMS_ASSET,
            self::SIGNATURE_ASSET,
            $targetVersion,
            'core',
            $force,
        );
    }

    public function describeReleasePackageSelectionFailure(string $channel, ?string $targetVersion = null, bool $force = false): string
    {
        if (trim($this->getRepository()) === '') {
            return 'Kein GitHub Repository für Core-Updates konfiguriert.';
        }

        return $this->resolver()->describeLatestAssetSelectionFailure(
            $this->repository,
            $channel,
            self::coreAssetMatcher(),
            self::CHECKSUMS_ASSET,
            $targetVersion,
            'core',
            $force,
        );
    }

    /** @return string[] */
    public static function allowedCoreAssetPatterns(): array
    {
        return [
            'easywi-webinterface-<version>.zip',
            'easywi-webinterface-v<version>.zip',
            'easywi-core.zip',
            'easywi-core-<version>.zip',
            'easywi-core-v<version>.zip',
            'easywi-core.tar.gz',
            'easywi-core-<version>.tar.gz',
            'easywi-core-v<version>.tar.gz',
            'easywi-webinterface-<version>.tar.gz',
            'easywi-webinterface-v<version>.tar.gz',
        ];
    }

    /** @return callable(string,string):(bool|int) */
    public static function coreAssetMatcher(): callable
    {
        return static function (string $assetName, string $releaseTag): bool|int {
            $assetName = trim($assetName);
            if ($assetName === '' || self::isForbiddenCoreAssetName($assetName)) {
                return false;
            }

            if ($assetName === 'easywi-core.zip') {
                return 10;
            }
            if ($assetName === 'easywi-core.tar.gz') {
                return 50;
            }

            $version = ltrim(trim($releaseTag), 'vV');
            if ($version === '') {
                return false;
            }

            return match ($assetName) {
                sprintf('easywi-webinterface-%s.zip', $version) => 0,
                sprintf('easywi-webinterface-v%s.zip', $version) => 1,
                sprintf('easywi-core-%s.zip', $version) => 20,
                sprintf('easywi-core-v%s.zip', $version) => 21,
                sprintf('easywi-core-%s.tar.gz', $version) => 60,
                sprintf('easywi-core-v%s.tar.gz', $version) => 61,
                sprintf('easywi-webinterface-%s.tar.gz', $version) => 70,
                sprintf('easywi-webinterface-v%s.tar.gz', $version) => 71,
                default => false,
            };
        };
    }

    public static function isForbiddenCoreAssetName(string $assetName): bool
    {
        $lower = strtolower(basename(trim($assetName)));
        if ($lower === '' || str_ends_with($lower, '.asc') || str_starts_with($lower, 'checksums-')) {
            return true;
        }

        return preg_match('/(?:^|[-_.])(update-agent|agent|patch|delta)(?:$|[-_.])/', $lower) === 1;
    }

    /** @return array<string, mixed> */
    public function getCacheStatus(?string $channel = null): array
    {
        return $this->resolver()->getCacheStatus($this->repository, $channel ?? $this->getChannel(), 'core');
    }

    /** @return array<string, string> */
    public static function channels(): array
    {
        return [
            self::CHANNEL_STABLE => 'Stable',
            self::CHANNEL_BETA => 'Beta',
            self::CHANNEL_DEV => 'Dev',
        ];
    }

    private function resolver(): GithubReleaseResolver
    {
        if ($this->releaseResolver !== null) {
            return $this->releaseResolver;
        }

        throw new \LogicException('GithubReleaseResolver service is not configured.');
    }
}
