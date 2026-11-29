<?php

declare(strict_types=1);

namespace App\Tests\Application;

use App\Module\Core\Application\GamePluginSeedCatalog;
use App\Module\Core\Domain\Entity\GamePlugin;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Application\GithubReleaseAssetUrlResolver;
use App\Module\Gameserver\Application\InstanceAddonResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class GithubReleaseAssetUrlResolverTest extends TestCase
{
    public function testLegacyCounterStrikeSharpUrlSelectsCurrentLinuxPackageWithRuntime(): void
    {
        $base = 'https://github.com/roflmuffin/CounterStrikeSharp/releases/download/v1.0.381/';
        $expected = 'counterstrikesharp-with-runtime-linux-1.0.381.zip';
        $checksum = 'sha256:'.str_repeat('a', 64);
        $requests = 0;
        $client = new MockHttpClient(static function (string $method, string $url) use ($base, $expected, $checksum, &$requests): JsonMockResponse {
            ++$requests;
            self::assertSame('GET', $method);
            self::assertSame('https://api.github.com/repos/roflmuffin/CounterStrikeSharp/releases/latest', $url);

            return new JsonMockResponse([
                'tag_name' => 'v1.0.381',
                'assets' => [
                    ['name' => 'counterstrikesharp-with-runtime-windows-1.0.381.zip', 'browser_download_url' => $base.'windows.zip'],
                    ['name' => 'counterstrikesharp-linux-1.0.381.zip', 'browser_download_url' => $base.'no-runtime.zip'],
                    ['name' => $expected, 'browser_download_url' => $base.$expected, 'digest' => $checksum],
                ],
            ]);
        });
        $resolver = new GithubReleaseAssetUrlResolver($client, new ArrayAdapter());
        $release = ['url' => $base.$expected, 'version' => 'v1.0.381', 'checksum' => $checksum];
        self::assertSame($release, $resolver->resolve(GamePluginSeedCatalog::COUNTERSTRIKESHARP_LEGACY_URL));
        self::assertSame($release, $resolver->resolve(GamePluginSeedCatalog::COUNTERSTRIKESHARP_LATEST_URL));
        self::assertSame(1, $requests);
    }

    public function testUnavailableReleaseDoesNotCauseFalseUpdateOrDowngrade(): void
    {
        $resolver = new GithubReleaseAssetUrlResolver(new MockHttpClient(new JsonMockResponse([], ['http_code' => 404])));
        self::assertNull($resolver->resolve(GamePluginSeedCatalog::COUNTERSTRIKESHARP_LATEST_URL));
        self::assertTrue(InstanceAddonResolver::isNewerVersion('v1.0.381', '1.0.380'));
        self::assertTrue(InstanceAddonResolver::isNewerVersion('v1.0.381', 'latest'));
        self::assertFalse(InstanceAddonResolver::isNewerVersion('v1.0.381', '1.0.381'));
        self::assertFalse(InstanceAddonResolver::isNewerVersion('v1.0.381', '1.0.400'));
    }

    public function testCs2UsesMetaModTwoEvenWhenFirstReleaseIsSourceOne(): void
    {
        $legacy = GamePluginSeedCatalog::METAMOD_LEGACY_URL;
        $cs2 = new Template('cs2', 'CS2', null, null, null, [], '', [], [], [], [], '', '', [], []);
        $tf2 = new Template('tf2', 'Team Fortress 2', null, null, null, [], '', [], [], [], [], '', '', [], []);
        $addon = new GamePlugin($cs2, 'MetaMod:Source', '2.0.0-dev', '', $legacy);
        self::assertSame($legacy, GithubReleaseAssetUrlResolver::sourceFor(new GamePlugin($tf2, 'MetaMod:Source', '2.0.0-dev', '', $legacy)));

        $base = 'https://github.com/alliedmodders/metamod-source/releases/download/';
        $url = $base.'2.0.0.1493/mmsource-2.0.0-git1493-linux.tar.gz';
        $response = new MockHttpClient(static function (string $method, string $apiUrl) use ($base, $url): JsonMockResponse {
            self::assertSame('https://api.github.com/repos/alliedmodders/metamod-source/releases?per_page=30', $apiUrl);
            return new JsonMockResponse([
                ['tag_name' => '1.12.0.1231', 'assets' => [['name' => 'mmsource-1.12.0-git1231-linux.tar.gz', 'browser_download_url' => $base.'source1-linux.tar.gz']]],
                ['tag_name' => '2.0.0.1493', 'prerelease' => true, 'assets' => [
                    ['name' => 'mmsource-2.0.0-git1493-windows.zip', 'browser_download_url' => $base.'windows.zip'],
                    ['name' => 'mmsource-2.0.0-git1493-linux.tar.gz', 'browser_download_url' => $url],
                ]],
            ]);
        });
        $resolver = new GithubReleaseAssetUrlResolver($response);
        self::assertSame(['url' => $url, 'version' => '2.0.0.1493', 'checksum' => ''], $resolver->resolve(GithubReleaseAssetUrlResolver::sourceFor($addon)));
    }
}
