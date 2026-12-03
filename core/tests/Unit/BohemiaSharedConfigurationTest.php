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
use App\Module\Gameserver\Application\BohemiaSharedConfiguration;
use App\Module\Gameserver\Application\Configuration\GameSetupProfiles;
use App\Module\Gameserver\Application\MinecraftPortPlan;
use App\Module\Gameserver\Application\Query\InstanceQueryResolver;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use PHPUnit\Framework\TestCase;

final class BohemiaSharedConfigurationTest extends TestCase
{
    public function testDayZSharedPortPlanAndQueryAcceptOldStockTemplate(): void
    {
        $instance = $this->instance('dayz');
        $template = $instance->getTemplate();
        $template->setStartParams(str_replace('/DayZServer ', '/DayZServer_x64 ', $template->getStartParams()));
        self::assertTrue(BohemiaSharedConfiguration::matchesStockRuntime($template));
        self::assertSame(['game', 'query'], array_column(MinecraftPortPlan::forInstance($instance), 'name'));

        $instance->setStorageMode(GameserverStorageMode::Shared);
        $instance->setSetupVars(['GAME_PORT' => '9999', 'SV_QUERYPORT' => '9998']);
        $definitions = MinecraftPortPlan::forInstance($instance);
        self::assertSame(['game', 'steam_network', 'client', 'query'], array_column($definitions, 'name'));
        self::assertSame(['udp', 'udp', 'udp', 'udp'], array_column($definitions, 'protocol'));
        self::assertStringContainsString('exec ./DayZServer -config=serverDZ.cfg -port={{PORT_GAME}}', GameSetupProfiles::startupParameters($instance));
        self::assertStringContainsString(' -profiles=profiles -BEpath=battleye', GameSetupProfiles::startupParameters($instance));
        self::assertSame(27003, (new InstanceQueryResolver())->resolve($instance, $this->portBlock($instance, 27003))->getPort());

        $template->setStartParams($template->getStartParams().' -custom');
        self::assertFalse(BohemiaSharedConfiguration::usesManagedStartup($instance));
        self::assertSame(['game', 'query'], array_column(MinecraftPortPlan::forInstance($instance), 'name'));
    }

    public function testLegacyArmaPairRemainsDedicatedAndSharedUsesFullReservations(): void
    {
        $instance = $this->instance('arma3');
        self::assertSame(['game', 'query'], array_column(MinecraftPortPlan::forInstance($instance, 2), 'name'));
        $instance->setStorageMode(GameserverStorageMode::Shared);
        self::assertSame(
            ['game', 'query', 'steam_master', 'voice_reserved', 'battleye'],
            array_column(MinecraftPortPlan::forInstance($instance, 2), 'name'),
        );
        self::assertNull(BohemiaSharedConfiguration::reservedGameAndQueryPorts($instance, $this->portBlock($instance, 27001)));
        self::assertSame(27001, (new InstanceQueryResolver())->resolve($instance, $this->portBlock($instance, 27004))->getPort());
        self::assertStringContainsString(
            'exec ./arma3server_x64 -config=server.cfg -port={{PORT_GAME}} -name=server',
            GameSetupProfiles::startupParameters($instance),
        );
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
            $seed['start_params'], $seed['env_vars'], [], [], [], '', '', [], [],
        );
        $node = new Agent('node-bohemia', []);
        $node->recordHeartbeat([], '1.0.0', '203.0.113.9');

        return new Instance(
            new User('bohemia@example.test', UserType::Customer), $template, $node,
            1, 8192, 20, null, InstanceStatus::Stopped, InstanceUpdatePolicy::Manual, 64,
        );
    }
}
