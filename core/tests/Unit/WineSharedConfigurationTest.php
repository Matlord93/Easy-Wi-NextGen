<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Module\Core\Application\GameTemplateSeedCatalog;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\Configuration\GameSetupProfiles;
use App\Module\Gameserver\Application\MinecraftPortPlan;
use App\Module\Gameserver\Application\Query\InstanceQueryResolver;
use App\Module\Gameserver\Application\WineSharedConfiguration;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use PHPUnit\Framework\TestCase;

final class WineSharedConfigurationTest extends TestCase
{
    public function testVRisingSharedUsesTheWindowsDepotAndReservedPorts(): void
    {
        $instance = $this->instance('v_rising');
        $instance->setCurrentSlots(24);
        $instance->setSetupVars(['GAME_PORT' => '9999', 'SV_QUERYPORT' => '9998']);

        self::assertSame(
            ['steam_app_id' => 1829350, 'platforms' => ['windows']],
            (new GameTemplateSeedCatalog())->trustedDepotCacheRecipe($instance->getTemplate(), true),
        );
        self::assertSame(
            ['game' => 'udp', 'query' => 'udp', 'rcon' => 'tcp'],
            array_column(MinecraftPortPlan::forInstance($instance), 'protocol', 'name'),
        );
        self::assertSame(['wine_shared_slots' => '24'], WineSharedConfiguration::payload($instance));
        self::assertSame(27001, (new InstanceQueryResolver())->resolve($instance, $this->portBlock($instance, 27002))->getPort());
        self::assertNull(WineSharedConfiguration::reservedGameAndQueryPorts($instance, $this->portBlock($instance, 27001)));

        $start = GameSetupProfiles::startupParameters($instance);
        self::assertStringContainsString('WINEPREFIX="${HOME:?}/.wine-vrising"', $start);
        self::assertStringContainsString('xvfb-run -a wine ./VRisingServer.exe', $start);
        self::assertStringContainsString('-persistentDataPath ./save-data -serverName {{arg:SERVER_NAME}}', $start);
        self::assertStringContainsString('-gamePort {{PORT_GAME}} -queryPort {{PORT_QUERY}} -rconPort {{PORT_RCON}}', $start);

        foreach ([GameserverStorageMode::Dedicated, GameserverStorageMode::Auto] as $mode) {
            $instance->setStorageMode($mode);
            self::assertSame(['v_rising_wine_slots' => '24'], WineSharedConfiguration::payload($instance));
            self::assertSame(['game' => 'udp', 'query' => 'udp'], array_column(MinecraftPortPlan::forInstance($instance), 'protocol', 'name'));
            self::assertStringNotContainsString('-rconPort', GameSetupProfiles::startupParameters($instance));
        }
        self::assertNull((new GameTemplateSeedCatalog())->trustedDepotCacheRecipe($instance->getTemplate()));

        $template = $instance->getTemplate();
        $template->setStartParams('/opt/operator-vrising-launcher');
        self::assertSame([], WineSharedConfiguration::payload($instance));
        self::assertSame($template->getStartParams(), GameSetupProfiles::startupParameters($instance));

        $nativeWindows = $this->instance('v_rising_windows');
        $nativeWindows->setStorageMode(GameserverStorageMode::Dedicated);
        self::assertSame([], WineSharedConfiguration::payload($nativeWindows));
    }

    public function testEnshroudedSharedUsesOneUdpPortAndThePublishedCapacityLimit(): void
    {
        $instance = $this->instance('enshrouded');
        $instance->setCurrentSlots(20);
        $instance->setSetupVars(['GAME_PORT' => '9999', 'SV_QUERYPORT' => '9998']);

        self::assertSame(
            ['steam_app_id' => 2278520, 'platforms' => ['windows']],
            (new GameTemplateSeedCatalog())->trustedDepotCacheRecipe($instance->getTemplate(), true),
        );
        self::assertSame(['game' => 'udp'], array_column(MinecraftPortPlan::forInstance($instance), 'protocol', 'name'));
        self::assertSame(['wine_shared_slots' => '16'], WineSharedConfiguration::payload($instance));
        self::assertSame(27000, (new InstanceQueryResolver())->resolve($instance, $this->portBlock($instance, 27000))->getPort());
        self::assertStringContainsString('WINEPREFIX="${HOME:?}/.wine-enshrouded"', GameSetupProfiles::startupParameters($instance));
        self::assertStringEndsWith('xvfb-run -a wine ./enshrouded_server.exe', GameSetupProfiles::startupParameters($instance));

        $template = $instance->getTemplate();
        $template->setUpdateCommand($template->getUpdateCommand().' && custom-update');
        self::assertFalse(WineSharedConfiguration::matchesStockTemplate($template));
        self::assertNull((new GameTemplateSeedCatalog())->trustedDepotCacheRecipe($template, true));
        self::assertSame([], WineSharedConfiguration::payload($instance));
        self::assertSame($template->getStartParams(), GameSetupProfiles::startupParameters($instance));
    }

    public function testStockEnshroudedRunsThroughWineWithoutChangingLegacyPortReservations(): void
    {
        $instance = $this->instance('enshrouded');
        $instance->setCurrentSlots(12);
        $instance->setSetupVars(['GAME_PORT' => '9999', 'SV_QUERYPORT' => '9998']);
        $block = $this->portBlock($instance, 27001);

        foreach ([GameserverStorageMode::Dedicated, GameserverStorageMode::Auto] as $mode) {
            $instance->setStorageMode($mode);
            self::assertSame(['game' => 'udp', 'query' => 'udp'], array_column(MinecraftPortPlan::forInstance($instance), 'protocol', 'name'));
            self::assertSame(['game_key' => 'enshrouded', 'steam_app_id' => '2278520', 'enshrouded_wine_slots' => '12'], WineSharedConfiguration::payload($instance));
            self::assertStringEndsWith('xvfb-run -a wine ./enshrouded_server.exe', GameSetupProfiles::startupParameters($instance));
            self::assertSame(27000, (new InstanceQueryResolver())->resolve($instance, $block)->getPort());
        }

        $template = $instance->getTemplate();
        $template->setInstallCommand($template->getInstallCommand().' && custom-install');
        self::assertSame([], WineSharedConfiguration::payload($instance));
        self::assertSame($template->getStartParams(), GameSetupProfiles::startupParameters($instance));

        $nativeWindows = $this->instance('enshrouded_windows');
        $nativeWindows->setStorageMode(GameserverStorageMode::Dedicated);
        self::assertSame([], WineSharedConfiguration::payload($nativeWindows));
        self::assertSame($nativeWindows->getTemplate()->getStartParams(), GameSetupProfiles::startupParameters($nativeWindows));
    }

    private function portBlock(Instance $instance, int $lastPort): PortBlock
    {
        $pool = new PortPool($instance->getNode(), 'pool', 'GAME_UDP', 27000, $lastPort);

        return new PortBlock($pool, $instance->getCustomer(), 27000, $lastPort);
    }

    private function instance(string $gameKey): Instance
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === $gameKey);
        self::assertNotNull($seed);
        $template = new Template(
            $gameKey, $seed['display_name'], null, $seed['steam_app_id'], 'steam', $seed['required_ports'],
            $seed['start_params'], $seed['env_vars'], [], [], [], $seed['install_command'], $seed['update_command'], [], [],
            supportedOs: $seed['supported_os'] ?? ['linux'],
        );
        $node = new Agent('node-wine', []);
        $node->recordHeartbeat(['os' => 'linux'], '1.0.0', '203.0.113.10');
        $instance = new Instance(
            new User('wine@example.test', UserType::Customer), $template, $node,
            1, 8192, 20, null, InstanceStatus::Stopped, InstanceUpdatePolicy::Manual, 64,
        );
        $instance->setStorageMode(GameserverStorageMode::Shared);

        return $instance;
    }
}
