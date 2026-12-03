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
use App\Module\Gameserver\Application\SquadSharedConfiguration;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SquadSharedConfigurationTest extends TestCase
{
    public function testSharedSquadBindsTheInstanceSlotsAndSixReservedPortNumbers(): void
    {
        $instance = $this->instance('squad');
        $instance->setStorageMode(GameserverStorageMode::Shared);
        $instance->setSetupVars(['GAME_PORT' => '9999', 'SV_QUERYPORT' => '9998']);
        $instance->setCurrentSlots(42);

        self::assertSame(
            'exec {{arg:INSTANCE_DIR}}/SquadGame/Binaries/Linux/SquadGameServer SquadGame Port={{PORT_GAME}} QueryPort={{PORT_QUERY}}'
                .' RCONPORT={{PORT_RCON}} beaconport={{PORT_BEACON}} FIXEDMAXPLAYERS=42 RANDOM=NONE -log',
            GameSetupProfiles::startupParameters($instance),
        );
        $definitions = MinecraftPortPlan::forInstance($instance);
        self::assertSame(['game', 'game_follower', 'query', 'query_follower', 'rcon', 'beacon'], array_column($definitions, 'name'));
        self::assertSame(['udp', 'udp', 'udp', 'udp', 'tcp', 'udp'], array_column($definitions, 'protocol'));

        $reservations = [];
        foreach ($definitions as $offset => $definition) {
            $reservations[] = ['role' => $definition['name'], 'protocol' => $definition['protocol'], 'port' => 27000 + $offset];
        }
        $withAliases = SquadSharedConfiguration::withAdditionalProtocols($instance, $reservations);
        self::assertSame([
            ...$reservations,
            ['role' => 'query_tcp', 'protocol' => 'tcp', 'port' => 27002],
            ['role' => 'query_follower_tcp', 'protocol' => 'tcp', 'port' => 27003],
            ['role' => 'rcon_udp', 'protocol' => 'udp', 'port' => 27004],
            ['role' => 'beacon_tcp', 'protocol' => 'tcp', 'port' => 27005],
        ], $withAliases);
        self::assertSame($withAliases, SquadSharedConfiguration::withAdditionalProtocols($instance, $withAliases));

        $pool = new PortPool($instance->getNode(), 'pool', 'GAME_UDP', 27000, 27005);
        $block = new PortBlock($pool, $instance->getCustomer(), 27000, 27005);
        $spec = (new InstanceQueryResolver())->resolve($instance, $block);
        self::assertSame('steam_a2s', $spec->getType());
        self::assertSame(27002, $spec->getPort());
    }

    #[TestWith([GameserverStorageMode::Dedicated])]
    #[TestWith([GameserverStorageMode::Auto])]
    public function testStandaloneSquadRequiresSixPortRolesToUseManagedStartup(GameserverStorageMode $mode): void
    {
        $instance = $this->instance('squad');
        $stockStart = $instance->getTemplate()->getStartParams();
        $legacyStart = 'cd -- {{arg:INSTANCE_DIR}} && exec /bin/sh ./SquadGameServer.sh Port={{PORT_GAME}} QueryPort={{PORT_QUERY}}'
            .' RCONPort={{PORT_RCON}} -log -MaxPlayers={{MAX_PLAYERS}}';
        $instance->setStorageMode($mode);
        $definitions = MinecraftPortPlan::forInstance($instance);
        self::assertSame(['game', 'game_follower', 'query', 'query_follower', 'rcon', 'beacon'], array_column($definitions, 'name'));
        self::assertSame(['game', 'query', 'rcon'], array_column(MinecraftPortPlan::forInstance($instance, 3), 'name'));
        self::assertSame($legacyStart, GameSetupProfiles::startupParameters($instance));

        $reservations = [];
        foreach ($definitions as $offset => $definition) {
            $reservations[] = ['role' => $definition['name'], 'protocol' => $definition['protocol'], 'port' => 27000 + $offset];
        }
        self::assertStringStartsWith('cd -- {{arg:INSTANCE_DIR}} && exec /bin/sh ./SquadGameServer.sh ', GameSetupProfiles::startupParameters($instance, $reservations));
        $incomplete = array_slice($reservations, 0, 5);
        self::assertSame($legacyStart, GameSetupProfiles::startupParameters($instance, $incomplete));
        self::assertSame($incomplete, SquadSharedConfiguration::withAdditionalProtocols($instance, $incomplete));

        $stockUpdate = $instance->getTemplate()->getUpdateCommand();
        $instance->getTemplate()->setUpdateCommand('./custom-update.sh');
        self::assertSame(['game', 'query', 'rcon'], array_column(MinecraftPortPlan::forInstance($instance), 'name'));
        self::assertSame($stockStart, GameSetupProfiles::startupParameters($instance, $reservations));
        $instance->getTemplate()->setUpdateCommand($stockUpdate);

        $customStart = $stockStart.' -custom';
        $instance->getTemplate()->setStartParams($customStart);
        self::assertSame(['game', 'query', 'rcon'], array_column(MinecraftPortPlan::forInstance($instance), 'name'));
        self::assertSame($customStart, GameSetupProfiles::startupParameters($instance, $reservations));
    }

    public function testCurrentLinuxDayZDepotUsesTheNativeExecutable(): void
    {
        $instance = $this->instance('dayz');
        $template = $instance->getTemplate();
        $current = $template->getStartParams();
        self::assertSame('{{INSTANCE_DIR}}/DayZServer -config=serverDZ.cfg -port={{PORT_GAME}}', $current);

        $legacy = str_replace('/DayZServer ', '/DayZServer_x64 ', $current);
        $template->setStartParams($legacy);
        self::assertSame($current, GameSetupProfiles::startupParameters($instance));
        $template->setStartParams($legacy.' -custom');
        self::assertSame($legacy.' -custom', GameSetupProfiles::startupParameters($instance));
    }

    public function testArmaThreeAllocatesItsFixedUdpFollowersWithoutExpandingOldLeases(): void
    {
        $instance = $this->instance('arma3');
        $definitions = MinecraftPortPlan::forInstance($instance);
        self::assertSame(['game', 'query', 'steam_master', 'voice_reserved', 'battleye'], array_column($definitions, 'name'));
        self::assertSame(['udp', 'udp', 'udp', 'udp', 'udp'], array_column($definitions, 'protocol'));
        self::assertSame(['game', 'query'], array_column(MinecraftPortPlan::forInstance($instance, 2), 'name'));
        self::assertSame($definitions, MinecraftPortPlan::forInstance($instance, 5));

        $template = $instance->getTemplate();
        $template->setStartParams($template->getStartParams().' -custom');
        self::assertSame(['game', 'query'], array_column(MinecraftPortPlan::forInstance($instance), 'name'));
    }

    private function instance(string $gameKey): Instance
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === $gameKey);
        self::assertNotNull($seed);
        $template = new Template(
            $gameKey, $seed['display_name'], null, $seed['steam_app_id'], 'steam', $seed['required_ports'],
            $seed['start_params'], $seed['env_vars'], [], [], [], $seed['install_command'], $seed['update_command'], [], [],
        );
        $node = new Agent('node-squad', []);
        $node->recordHeartbeat([], '1.0.0', '203.0.113.9');

        return new Instance(
            new User('squad@example.test', UserType::Customer), $template, $node,
            1, 8192, 20, null, InstanceStatus::Stopped, InstanceUpdatePolicy::Manual, 64,
        );
    }
}
