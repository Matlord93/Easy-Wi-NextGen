<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Module\Core\Application\GamePluginSeedCatalog;
use App\Module\Core\Domain\Entity\GamePlugin;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class GithubReleaseAssetUrlResolver
{
    private const LATEST_DOWNLOAD = '~^https://github\.com/([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+)/releases/latest/download/([A-Za-z0-9._+-]+)$~D';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ?CacheInterface $cache = null,
    ) {
    }

    public static function requiresResolution(string $downloadUrl): bool
    {
        return str_starts_with($downloadUrl, 'github://') || preg_match(self::LATEST_DOWNLOAD, $downloadUrl) === 1;
    }

    public static function sourceFor(GamePlugin $plugin): string
    {
        $url = $plugin->getDownloadUrl();

        return $url === GamePluginSeedCatalog::METAMOD_LEGACY_URL && strcasecmp(trim($plugin->getTemplate()->getGameKey()), 'cs2') === 0
            ? GamePluginSeedCatalog::CS2_METAMOD_LATEST_URL : $url;
    }

    /** @return array{url: string, version: ?string, checksum: string}|null */
    public function resolve(string $downloadUrl): ?array
    {
        if ($downloadUrl === GamePluginSeedCatalog::COUNTERSTRIKESHARP_LEGACY_URL) {
            $downloadUrl = GamePluginSeedCatalog::COUNTERSTRIKESHARP_LATEST_URL;
        } elseif (preg_match(self::LATEST_DOWNLOAD, $downloadUrl, $direct) === 1) {
            $downloadUrl = sprintf('github://%s/%s/releases/latest?asset=%s', $direct[1], $direct[2], rawurlencode($direct[3]));
        }

        if (!preg_match('#^github://([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+)/releases/latest\?(.*)$#', $downloadUrl, $matches)) {
            return null;
        }

        parse_str($matches[3], $query);
        $params = JsonMap::strings($query);
        $assetPattern = trim($params['asset'] ?? '');
        $tagPrefix = trim($params['tag_prefix'] ?? '');
        if ($assetPattern === '' || ($tagPrefix !== '' && preg_match('/^[A-Za-z0-9._-]+$/D', $tagPrefix) !== 1)) {
            return null;
        }

        $endpoint = $tagPrefix === '' ? 'releases/latest' : 'releases?per_page=30';
        $apiUrl = sprintf('https://api.github.com/repos/%s/%s/%s', $matches[1], $matches[2], $endpoint);
        $data = $this->cache?->get('gameserver.addon-release.'.hash('sha256', $apiUrl), function (ItemInterface $item) use ($apiUrl): ?array {
            $release = $this->fetch($apiUrl);
            $item->expiresAfter($release === null ? 60 : 300);

            return $release;
        });
        if ($this->cache === null) {
            $data = $this->fetch($apiUrl);
        }
        if (!is_array($data)) {
            return null;
        }
        foreach ($tagPrefix === '' ? [$data] : $data as $release) {
            if (!is_array($release) || ($release['draft'] ?? false) === true) {
                continue;
            }
            $version = JsonMap::strings($release)['tag_name'] ?? null;
            if ($tagPrefix !== '' && ($version === null || !str_starts_with($version, $tagPrefix))) {
                continue;
            }
            $matched = $this->findAsset($release, $assetPattern, $version);
            if ($matched !== null) {
                return $matched;
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $release
     * @return array{url: string, version: ?string, checksum: string}|null
     */
    private function findAsset(array $release, string $assetPattern, ?string $version): ?array
    {
        $assets = JsonArray::orEmpty($release['assets'] ?? null);
        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                continue;
            }

            $strings = JsonMap::strings($asset);
            $name = $strings['name'] ?? '';
            $url = trim($strings['browser_download_url'] ?? '');
            if (!str_starts_with($url, 'https://github.com/') || ($strings['state'] ?? 'uploaded') !== 'uploaded' || !fnmatch($assetPattern, $name)) {
                continue;
            }

            $digest = $strings['digest'] ?? '';

            return ['url' => $url, 'version' => $version, 'checksum' => preg_match('/^sha256:[a-f0-9]{64}$/iD', $digest) === 1 ? $digest : ''];
        }

        return null;
    }

    /** @return array<mixed>|null */
    private function fetch(string $apiUrl): ?array
    {
        try {
            $response = $this->httpClient->request('GET', $apiUrl, [
                'headers' => [
                    'Accept' => 'application/vnd.github+json',
                ],
                'timeout' => 5,
                'max_duration' => 8,
            ]);
            return $response->toArray();
        } catch (\Throwable) {
            return null;
        }
    }
}
