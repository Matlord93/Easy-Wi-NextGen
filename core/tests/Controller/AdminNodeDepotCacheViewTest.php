<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\PanelAdmin\UI\Controller\Admin\AdminNodeController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

final class AdminNodeDepotCacheViewTest extends TestCase
{
    /** @return iterable<string, array{array<array-key, mixed>, bool, list<string>, 3?: bool, 4?: list<string>}> */
    public static function evidence(): iterable
    {
        yield 'older agent' => [[], false, []];
        yield 'capability alone' => [['gameserver_depot_cache' => true], false, []];
        yield 'empty test list' => [['gameserver_depot_cache' => true, 'gameserver_depot_reflink_dirs' => []], false, []];
        yield 'malformed evidence' => [['gameserver_depot_cache' => true, 'gameserver_depot_reflink_dirs' => [true, [], null, '', "bad\npath"]], false, []];
        yield 'string bool is not evidence' => [['gameserver_depot_cache' => 'true', 'gameserver_depot_reflink_dirs' => ['/srv/games']], false, ['/srv/games']];
        yield 'no capability' => [['gameserver_depot_reflink_dirs' => ['/srv/games']], false, ['/srv/games']];
        yield 'positive evidence' => [['gameserver_depot_cache' => true, 'gameserver_depot_reflink_dirs' => ['/srv/games', ' /srv/games ', '/srv/other']], true, ['/srv/games', '/srv/other']];
        yield 'source 1 evidence' => [['gameserver_depot_cache' => true, 'gameserver_depot_source1' => true, 'gameserver_depot_reflink_dirs' => ['/srv/games']], true, ['/srv/games'], true];
        yield 'source 1 capability without tested directory' => [['gameserver_depot_cache' => true, 'gameserver_depot_source1' => true], false, []];
        yield 'source 1 string does not enable it' => [['gameserver_depot_cache' => true, 'gameserver_depot_source1' => 'true', 'gameserver_depot_reflink_dirs' => ['/srv/games']], true, ['/srv/games']];
        yield 'legacy native evidence' => [['gameserver_depot_cache' => true, 'gameserver_depot_source1' => true, 'gameserver_depot_native' => true, 'gameserver_depot_reflink_dirs' => ['/srv/games']], true, ['/srv/games'], true, ['rust', 'palworld', 'satisfactory']];
        yield 'explicit native list' => [[
            'gameserver_depot_cache' => true,
            'gameserver_depot_native' => true,
            'gameserver_depot_native_apps' => ['896660', 380870, 'unknown'],
            'gameserver_depot_reflink_dirs' => ['/srv/games'],
        ], true, ['/srv/games'], false, ['valheim']];
        yield 'explicit ARK and 7 Days to Die support' => [[
            'gameserver_depot_cache' => true,
            'gameserver_depot_native' => true,
            'gameserver_depot_native_apps' => ['376030', '294420'],
            'gameserver_depot_reflink_dirs' => ['/srv/games'],
        ], true, ['/srv/games'], false, ['ark', 'seven_days_to_die']];
        yield 'empty explicit list does not use legacy fallback' => [['gameserver_depot_cache' => true, 'gameserver_depot_native' => true, 'gameserver_depot_native_apps' => [], 'gameserver_depot_reflink_dirs' => ['/srv/games']], true, ['/srv/games']];
        yield 'malformed explicit list does not use legacy fallback' => [['gameserver_depot_cache' => true, 'gameserver_depot_native' => true, 'gameserver_depot_native_apps' => '896660', 'gameserver_depot_reflink_dirs' => ['/srv/games']], true, ['/srv/games']];
        yield 'native capability without tested directory' => [['gameserver_depot_cache' => true, 'gameserver_depot_native' => true], false, []];
        yield 'native string does not enable it' => [['gameserver_depot_cache' => true, 'gameserver_depot_native' => 'true', 'gameserver_depot_reflink_dirs' => ['/srv/games']], true, ['/srv/games']];
        yield 'windows directory' => [['gameserver_depot_cache' => true, 'gameserver_depot_reflink_dirs' => ['C:\\Games']], true, ['C:\\Games']];
        yield 'escape untrusted path' => [['gameserver_depot_cache' => true, 'gameserver_depot_reflink_dirs' => ['/srv/<script>alert(1)</script>']], true, ['/srv/<script>alert(1)</script>']];
    }

    #[DataProvider('evidence')]
    public function testSharedStorageAppearsOnlyWithPositiveTestEvidence(array $metadata, bool $available, array $directories, bool $source1Available = false, array $nativeTemplates = []): void
    {
        $reflection = new \ReflectionClass(AdminNodeController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $status = $reflection->getMethod('buildDepotCacheStatus')->getClosure($controller)($metadata);
        self::assertSame(['available' => $available, 'source1Available' => $source1Available, 'nativeTemplates' => $nativeTemplates, 'directories' => $directories], $status);
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 2).'/templates'), ['autoescape' => 'html']);
        $twig->addFilter(new TwigFilter('trans', static fn (string $key, array $parameters): string => isset($parameters['%games%']) ? $key.': '.$parameters['%games%'] : $key));
        $html = $twig->render('admin/nodes/_depot_cache.html.twig', ['depotNode' => [
            'depotCacheAvailable' => $status['available'],
            'depotCacheSource1Available' => $status['source1Available'],
            'depotCacheNativeTemplates' => $status['nativeTemplates'],
            'depotReflinkDirectories' => $status['directories'],
        ]]);
        if ($available) {
            self::assertStringContainsString('shared_storage_ready', $html);
            self::assertStringContainsString('tested_directories', $html);
            self::assertStringContainsString($source1Available ? '>source1_and_cs2_supported<' : '>cs2_supported<', $html);
        } else {
            self::assertStringNotContainsString('shared_storage_ready', $html);
            self::assertSame('', trim($html));
        }
        self::assertSame($nativeTemplates !== [], str_contains($html, '>native_templates_supported:'));
        foreach ($nativeTemplates as $gameKey) {
            self::assertStringContainsString('native_game_'.$gameKey, $html);
        }
        self::assertStringNotContainsString('<script>', $html);
    }
}
