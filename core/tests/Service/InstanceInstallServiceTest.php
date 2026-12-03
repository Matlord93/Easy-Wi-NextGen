<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Module\Core\Application\GameTemplateSeedCatalog;
use App\Module\Core\Application\SetupChecker;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\ConanEnhancedSharedConfiguration;
use App\Module\Gameserver\Application\GameserverDepotCache;
use App\Module\Gameserver\Application\InstanceInstallService;
use App\Module\Gameserver\Application\InstanceJobPayloadBuilder;
use App\Module\Gameserver\Application\MinecraftPortPlan;
use App\Module\Gameserver\Application\OfficialArchiveGameConfiguration;
use App\Module\Gameserver\Application\Query\InstanceQueryResolver;
use App\Module\Gameserver\Application\TemplateInstallResolver;
use App\Module\Gameserver\Application\TemplateInstallResolverInterface;
use App\Module\Gameserver\Application\WindroseSharedConfiguration;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Application\PortLeaseManagerInterface;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use App\Module\Ports\Infrastructure\Repository\PortBlockRepositoryInterface;
use App\Module\Ports\Infrastructure\Repository\PortPoolRepositoryInterface;
use App\Repository\SharedStorageTemplateLocatorInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** @psalm-import-type TemplateSeed from GameTemplateSeedCatalog */
final class InstanceInstallServiceTest extends TestCase
{
    public function testSevenDaysInstallationAndRestartUseTheSameExistingPortBlock(): void
    {
        $instance = $this->buildInstance([], ['linux'], 'linux', startParams: '{{INSTANCE_DIR}}/startserver.sh -configfile=serverconfig.xml -quit -batchmode -nographics -dedicated');
        $template = $instance->getTemplate();
        $template->setGameKey('seven_days_to_die');
        $template->setSteamAppId(294420);
        $template->setRequiredPorts([
            ['name' => 'game', 'protocol' => 'udp'],
            ['name' => 'query', 'protocol' => 'udp'],
            ['name' => 'rcon', 'protocol' => 'tcp'],
        ]);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], '1.0.0', '192.0.2.1');
        $pool = new PortPool($instance->getNode(), '7DTD', 'games', 27000, 27100);
        $block = new PortBlock($pool, $instance->getCustomer(), 27021, 27023);
        $instance->setPortBlockId($block->getId());
        $blocks = $this->createStub(PortBlockRepositoryInterface::class);
        $blocks->method('find')->willReturn($block);
        $blocks->method('findByInstance')->willReturn($block);
        $resolver = $this->createStub(TemplateInstallResolverInterface::class);
        $resolver->method('resolveInstallCommand')->willReturn('install');
        $resolver->method('resolveUpdateCommand')->willReturn('update');
        $locator = $this->createStub(SharedStorageTemplateLocatorInterface::class);
        $installer = new InstanceInstallService(new SetupChecker(), $this->createStub(PortPoolRepositoryInterface::class), $blocks, $this->createStub(PortLeaseManagerInterface::class), $resolver, $locator, $this->createStub(EntityManagerInterface::class));
        $builder = new InstanceJobPayloadBuilder($resolver, $blocks, $locator);

        $install = $installer->prepareInstall($instance);
        self::assertTrue($install['ok']);
        $runtime = $builder->buildRuntimePayload($instance);
        foreach ([$install['payload'], $runtime, $builder->buildSniperUpdatePayload($instance)] as $payload) {
            self::assertSame('seven_days_to_die', $payload['game_key']);
            self::assertStringStartsWith('output_log="./output_log__$(date +%Y-%m-%d__%H-%M-%S).txt"', $payload['start_params']);
            self::assertStringContainsString("trap '' HUP\nexec > >(trap '' TERM INT; exec tee -a --output-error=warn -- \"\$output_log\") 2>&1\ntrap - HUP", $payload['start_params']);
            self::assertStringEndsWith('LD_LIBRARY_PATH=. exec {{arg:INSTANCE_DIR}}/7DaysToDieServer.x86_64 -logfile - -configfile=serverconfig.xml -quit -batchmode -nographics -dedicated', $payload['start_params']);
            self::assertSame('true', $payload['seven_days_to_die_managed_ports']);
            self::assertSame([27021, 27022, 27023], $payload['ports']);
            $ports = array_column($payload['port_reservations'], null, 'role');
            self::assertSame(['role' => 'game', 'protocol' => 'udp', 'port' => 27021], $ports['game']);
            self::assertSame(['role' => 'game_tcp', 'protocol' => 'tcp', 'port' => 27021], $ports['game_tcp']);
            self::assertSame(['role' => 'webdashboard', 'protocol' => 'tcp', 'port' => 27022], $ports['webdashboard']);
            self::assertSame(['role' => 'telnet', 'protocol' => 'tcp', 'port' => 27023], $ports['telnet']);
            self::assertSame(['role' => 'litenetlib', 'protocol' => 'udp', 'port' => 27023], $ports['litenetlib']);
        }
        $instance->setSetupVars(['GAME_PORT' => '26900', 'SV_QUERYPORT' => '27022']);
        self::assertSame(27021, (new InstanceQueryResolver())->resolve($instance, $block)->getPort());

        $template->setStartParams('custom-wrapper --config settings.xml');
        $custom = $builder->buildRuntimePayload($instance);
        self::assertSame('custom-wrapper --config settings.xml', $custom['start_params']);
        self::assertArrayNotHasKey('seven_days_to_die_managed_ports', $custom);
        self::assertSame(['game', 'query', 'rcon'], array_column($custom['port_reservations'], 'role'));
    }

    /** @param array<string,string> $protocols */
    #[TestWith(['satisfactory', 'sh {{arg:INSTANCE_DIR}}/Engine/Binaries/Linux/FactoryServer-Linux-Shipping FactoryGame -log -unattended -Port={{PORT_GAME}} -ReliablePort={{PORT_QUERY}}', ['game' => 'udp', 'query' => 'tcp', 'game_tcp' => 'tcp']])]
    #[TestWith(['palworld', '-port={{PORT_GAME}} -queryport={{PORT_QUERY}}', ['game' => 'udp', 'query' => 'udp']])]
    public function testNativeSharedInstallationAndRestartUseTheReservedPorts(string $gameKey, string $expectedArguments, array $protocols): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === $gameKey);
        self::assertNotNull($seed);
        [$instance, $blocks] = $this->buildSharedDepotInstance($seed);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'native-agent', null, [], [
            GameserverDepotCache::CAPABILITY => true,
            GameserverDepotCache::NATIVE_CAPABILITY => true,
            'gameserver_depot_reflink_dirs' => ['/srv/games'],
        ]);
        $builder = new InstanceJobPayloadBuilder($this->createStub(TemplateInstallResolverInterface::class), $blocks, $this->createStub(SharedStorageTemplateLocatorInterface::class));
        $install = $this->buildService(portBlocks: $blocks)->prepareInstall($instance);
        self::assertTrue($install['ok']);
        $runtime = $builder->buildRuntimePayload($instance);
        self::assertSame($gameKey === 'satisfactory' ? 'true' : null, $runtime['satisfactory_shared_stop_policy'] ?? null);
        foreach ([$install['payload'], $runtime, $builder->buildSniperUpdatePayload($instance)] as $payload) {
            self::assertStringContainsString($expectedArguments, $payload['start_params']);
            self::assertSame([27021, 27022], $payload['ports']);
            self::assertSame($protocols, array_column($payload['port_reservations'], 'protocol', 'role'));
            $ports = array_column($payload['port_reservations'], 'port', 'role');
            self::assertSame(27021, $ports['game']);
            self::assertSame(27022, $ports['query']);
            if ($gameKey === 'satisfactory') {
                self::assertSame(27021, $ports['game_tcp']);
                self::assertStringStartsWith('exec /bin/sh -c ', $payload['start_params']);
                self::assertStringContainsString('chmod u+x -- "$handler"; fi; exec "$@"', $payload['start_params']);
            } else {
                self::assertStringEndsWith(' -players=16', $payload['start_params']);
            }
        }

        foreach ([GameserverStorageMode::Auto, GameserverStorageMode::Dedicated] as $mode) {
            $instance->setStorageMode($mode);
            $ordinary = $this->buildService(portBlocks: $blocks)->prepareInstall($instance);
            self::assertTrue($ordinary['ok']);
            foreach ([$ordinary['payload'], $builder->buildRuntimePayload($instance)] as $payload) {
                self::assertArrayNotHasKey('satisfactory_shared_stop_policy', $payload);
                if ($gameKey === 'satisfactory') {
                    self::assertSame('exec /bin/sh {{arg:INSTANCE_DIR}}/FactoryServer.sh -log -unattended -Port={{PORT_GAME}} -ReliablePort={{PORT_QUERY}}', $payload['start_params']);
                } else {
                    self::assertStringStartsWith("cd -- {{arg:INSTANCE_DIR}} || exit\n", $payload['start_params']);
                    self::assertStringContainsString('exec /bin/sh ./PalServer.sh -useperfthreads -NoAsyncLoadingThread -UseMultithreadForDS '.$expectedArguments, $payload['start_params']);
                    self::assertStringEndsWith(' -players=16', $payload['start_params']);
                }
                self::assertSame($gameKey === 'satisfactory' ? $protocols : ['game' => 'udp', 'query' => 'udp'], array_column($payload['port_reservations'], 'protocol', 'role'));
            }
        }

        $instance->setStorageMode(GameserverStorageMode::Shared);
        $instance->getTemplate()->setStartParams('/opt/custom/start');
        $custom = $builder->buildRuntimePayload($instance);
        self::assertArrayNotHasKey('satisfactory_shared_stop_policy', $custom);
        self::assertSame('/opt/custom/start', $custom['start_params']);
        self::assertSame(['game' => 'udp', 'query' => 'udp'], array_column($custom['port_reservations'], 'protocol', 'role'));

        if ($gameKey === 'satisfactory') {
            $template = $instance->getTemplate();
            $template->setStartParams($seed['start_params']);
            $template->setRequiredPorts([['name' => 'game', 'protocol' => 'udp']]);
            self::assertFalse((new GameserverDepotCache())->supportsSharedStorage($instance->getNode(), $template, '/srv/games/customer'));
            self::assertSame('GAMESERVER_SHARED_STORAGE_UNAVAILABLE', $this->buildService(portBlocks: $blocks)->prepareInstall($instance)['error_code']);
        }
    }

    public function testSharedArkInstallAndRestartUseTheLinuxDepotAndReservedPeerPort(): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'ark');
        self::assertNotNull($seed);
        [$instance, $blocks] = $this->buildSharedDepotInstance($seed);
        $instance->setMaxSlots(24);
        $instance->setCurrentSlots(24);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'native-agent', null, [], [
            GameserverDepotCache::CAPABILITY => true,
            GameserverDepotCache::NATIVE_CAPABILITY => true,
            GameserverDepotCache::NATIVE_APPS => ['376030'],
            'gameserver_depot_reflink_dirs' => ['/srv/games'],
        ]);
        $builder = new InstanceJobPayloadBuilder($this->createStub(TemplateInstallResolverInterface::class), $blocks, $this->createStub(SharedStorageTemplateLocatorInterface::class));
        $install = $this->buildService(portBlocks: $blocks)->prepareInstall($instance);
        self::assertTrue($install['ok']);
        $expectedReservations = [
            ['role' => 'game', 'protocol' => 'udp', 'port' => 27021],
            ['role' => 'rcon', 'protocol' => 'tcp', 'port' => 27022],
            ['role' => 'query', 'protocol' => 'udp', 'port' => 27023],
            ['role' => 'peer', 'protocol' => 'udp', 'port' => 27022],
        ];
        $runtime = $builder->buildRuntimePayload($instance);
        foreach ([$install['payload'], $builder->buildSniperUpdatePayload($instance)] as $payload) {
            self::assertSame($runtime['start_params'], $payload['start_params']);
            self::assertSame([27021, 27022, 27023], $payload['ports']);
            self::assertSame($expectedReservations, $payload['port_reservations']);
        }
        self::assertSame($expectedReservations, $runtime['port_reservations']);
        self::assertSame('game,rcon,query', $runtime['required_ports']);
        self::assertStringStartsWith('cd -- {{arg:INSTANCE_DIR}}/ShooterGame/Binaries/Linux && exec ./ShooterGameServer ', $runtime['start_params']);
        self::assertStringContainsString('?QueryPort={{PORT_QUERY}}?RCONEnabled=True?RCONPort={{PORT_RCON}}?MaxPlayers=24', $runtime['start_params']);
        self::assertStringContainsString('{{depot-password:ARK_ADMIN_PASSWORD}}', $runtime['start_params']);

        $instance->setStorageMode(GameserverStorageMode::Dedicated);
        $dedicated = $builder->buildRuntimePayload($instance);
        self::assertSame(str_replace('MaxPlayers=70', 'MaxPlayers=24', $seed['start_params']), $dedicated['start_params']);
        self::assertSame(['game' => 27021, 'query' => 27022, 'rcon' => 27023], array_column($dedicated['port_reservations'], 'port', 'role'));
    }

    public function testSharedSquadKeepsTheSameReservationsAcrossInstallUpdateAndRestart(): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'squad');
        self::assertNotNull($seed);
        [$instance, $blocks] = $this->buildSharedDepotInstance($seed);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'native-agent', null, [], [
            GameserverDepotCache::CAPABILITY => true,
            GameserverDepotCache::NATIVE_CAPABILITY => true,
            GameserverDepotCache::NATIVE_APPS => ['403240'],
            'gameserver_depot_reflink_dirs' => ['/srv/games'],
        ]);
        $builder = new InstanceJobPayloadBuilder($this->createStub(TemplateInstallResolverInterface::class), $blocks, $this->createStub(SharedStorageTemplateLocatorInterface::class));
        $install = $this->buildService(portBlocks: $blocks)->prepareInstall($instance);
        self::assertTrue($install['ok']);
        $runtime = $builder->buildRuntimePayload($instance);
        $update = $builder->buildSniperUpdatePayload($instance);
        $expectedReservations = [
            'game' => 27021, 'game_follower' => 27022, 'query' => 27023, 'query_follower' => 27024,
            'rcon' => 27025, 'beacon' => 27026, 'query_tcp' => 27023, 'query_follower_tcp' => 27024,
            'rcon_udp' => 27025, 'beacon_tcp' => 27026,
        ];
        foreach ([$install['payload'], $runtime, $update] as $payload) {
            self::assertSame(range(27021, 27026), $payload['ports']);
            self::assertSame($expectedReservations, array_column($payload['port_reservations'], 'port', 'role'));
            self::assertSame($runtime['start_params'], $payload['start_params']);
        }
        self::assertSame('403240', GameserverDepotCache::recipeIdentity($update[GameserverDepotCache::PAYLOAD_KEY]));
    }

    #[TestWith([GameserverStorageMode::Dedicated, false])]
    #[TestWith([GameserverStorageMode::Auto, false])]
    #[TestWith([GameserverStorageMode::Dedicated, true])]
    #[TestWith([GameserverStorageMode::Auto, true])]
    public function testStockLinuxStandaloneSquadUsesOnlyItsReservedPorts(GameserverStorageMode $mode, bool $legacyBlock): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'squad');
        self::assertNotNull($seed);
        [$instance, $blocks] = $this->buildSharedDepotInstance($seed, $mode, $legacyBlock ? 3 : null);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'native-agent', '203.0.113.9');
        $instance->setMaxSlots(80);
        $instance->setCurrentSlots(42);
        $instance->setSetupVars(['SV_QUERYPORT' => '27022']);
        $builder = new InstanceJobPayloadBuilder($this->createStub(TemplateInstallResolverInterface::class), $blocks, $this->createStub(SharedStorageTemplateLocatorInterface::class));
        $install = $this->buildService(portBlocks: $blocks)->prepareInstall($instance);
        self::assertTrue($install['ok']);

        $expectedReservations = $legacyBlock ? ['game' => 27021, 'query' => 27022, 'rcon' => 27023] : [
            'game' => 27021, 'game_follower' => 27022, 'query' => 27023, 'query_follower' => 27024,
            'rcon' => 27025, 'beacon' => 27026, 'query_tcp' => 27023, 'query_follower_tcp' => 27024,
            'rcon_udp' => 27025, 'beacon_tcp' => 27026,
        ];
        $expectedStart = $legacyBlock
            ? 'cd -- {{arg:INSTANCE_DIR}} && exec /bin/sh ./SquadGameServer.sh Port={{PORT_GAME}} QueryPort={{PORT_QUERY}} RCONPort={{PORT_RCON}} -log -MaxPlayers={{MAX_PLAYERS}}'
            : 'cd -- {{arg:INSTANCE_DIR}} && exec /bin/sh ./SquadGameServer.sh Port={{PORT_GAME}} QueryPort={{PORT_QUERY}}'
                .' RCONPORT={{PORT_RCON}} beaconport={{PORT_BEACON}} FIXEDMAXPLAYERS=42 RANDOM=NONE -log';
        foreach ([$install['payload'], $builder->buildRuntimePayload($instance), $builder->buildSniperUpdatePayload($instance), $builder->buildSniperInstallPayload($instance, allowDepotCache: true)] as $payload) {
            self::assertSame(range(27021, $legacyBlock ? 27023 : 27026), $payload['ports']);
            self::assertSame($expectedReservations, array_column($payload['port_reservations'], 'port', 'role'));
            self::assertSame($expectedStart, $payload['start_params']);
            self::assertArrayNotHasKey(GameserverDepotCache::PAYLOAD_KEY, $payload);
        }
        self::assertSame($legacyBlock ? 27022 : 27023, (new InstanceQueryResolver())->resolve($instance, $blocks->findByInstance($instance))->getPort());
    }

    #[TestWith([ConanEnhancedSharedConfiguration::NATIVE_START])]
    #[TestWith([ConanEnhancedSharedConfiguration::LEGACY_START])]
    public function testSharedConanInstallAndRestartUseNativeLauncherAndReservedPorts(string $storedStartup): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'conan_exiles');
        self::assertNotNull($seed);
        $seed['start_params'] = $storedStartup;
        [$instance, $blocks] = $this->buildSharedDepotInstance($seed);
        $instance->setMaxSlots(24);
        $instance->setCurrentSlots(24);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'native-agent', '203.0.113.9', [], [
            GameserverDepotCache::CAPABILITY => true,
            GameserverDepotCache::NATIVE_CAPABILITY => true,
            GameserverDepotCache::NATIVE_APPS => ['443030'],
            'gameserver_depot_reflink_dirs' => ['/srv/games'],
        ]);
        $builder = new InstanceJobPayloadBuilder($this->createStub(TemplateInstallResolverInterface::class), $blocks, $this->createStub(SharedStorageTemplateLocatorInterface::class));
        $install = $this->buildService(portBlocks: $blocks)->prepareInstall($instance);
        self::assertTrue($install['ok']);
        $expectedReservations = [
            ['role' => 'game', 'protocol' => 'udp', 'port' => 27021],
            ['role' => 'pinger', 'protocol' => 'udp', 'port' => 27022],
            ['role' => 'query', 'protocol' => 'udp', 'port' => 27023],
            ['role' => 'rcon', 'protocol' => 'tcp', 'port' => 27024],
            ['role' => 'mod_download', 'protocol' => 'tcp', 'port' => 27021],
        ];
        foreach ([$install['payload'], $builder->buildRuntimePayload($instance), $builder->buildSniperUpdatePayload($instance)] as $payload) {
            self::assertSame([27021, 27022, 27023, 27024], $payload['ports']);
            self::assertSame($expectedReservations, $payload['port_reservations']);
            self::assertStringStartsWith('exec {{arg:INSTANCE_DIR}}/ConanSandbox/Binaries/Linux/ConanSandboxServer-Linux-Shipping ConanSandbox ', $payload['start_params']);
            self::assertStringContainsString('-Port={{PORT_GAME}} -QueryPort={{PORT_QUERY}}', $payload['start_params']);
            self::assertStringContainsString('-RconPort={{PORT_RCON}} -MaxPlayers=24', $payload['start_params']);
        }
        $block = $blocks->findByInstance($instance);
        $instance->setSetupVars(['GAME_PORT' => '7777', 'SV_QUERYPORT' => '27015']);
        self::assertSame(27023, (new InstanceQueryResolver())->resolve($instance, $block)->getPort());

        foreach ([GameserverStorageMode::Dedicated, GameserverStorageMode::Auto] as $mode) {
            $instance->setStorageMode($mode);
            $standaloneInstall = $this->buildService(portBlocks: $blocks)->prepareInstall($instance);
            self::assertTrue($standaloneInstall['ok']);
            foreach ([$standaloneInstall['payload'], $builder->buildRuntimePayload($instance), $builder->buildSniperUpdatePayload($instance)] as $payload) {
                self::assertStringContainsString('chmod u+x -- {{arg:INSTANCE_DIR}}/ConanSandbox/Binaries/Linux/ConanSandboxServer-Linux-Shipping', $payload['start_params']);
                self::assertStringEndsWith("\nexec ".ConanEnhancedSharedConfiguration::NATIVE_START, $payload['start_params']);
                self::assertSame(['game' => 27021, 'pinger' => 27022, 'query' => 27023], array_column($payload['port_reservations'], 'port', 'role'));
            }
        }

        $customStart = 'exec ./start-own-conan.sh';
        $instance->getTemplate()->setStartParams($customStart);
        self::assertSame($customStart, $builder->buildRuntimePayload($instance)['start_params']);
    }

    #[TestWith([GameserverStorageMode::Dedicated])]
    #[TestWith([GameserverStorageMode::Auto])]
    public function testStockLinuxVRisingUsesWineWithBookedSlotsAndStandalonePorts(GameserverStorageMode $mode): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'v_rising');
        self::assertNotNull($seed);
        [$instance, $blocks] = $this->buildSharedDepotInstance($seed, $mode);
        $instance->setMaxSlots(12);
        $instance->setCurrentSlots(12);
        $builder = new InstanceJobPayloadBuilder($this->createStub(TemplateInstallResolverInterface::class), $blocks, $this->createStub(SharedStorageTemplateLocatorInterface::class));
        $install = $this->buildService(portBlocks: $blocks)->prepareInstall($instance);
        self::assertTrue($install['ok']);
        $payloads = [$install['payload'], $builder->buildRuntimePayload($instance), $builder->buildSniperUpdatePayload($instance), $builder->buildSniperInstallPayload($instance, allowDepotCache: true)];
        foreach ($payloads as $payload) {
            self::assertSame('v_rising', $payload['game_key']);
            self::assertSame('1829350', $payload['steam_app_id']);
            self::assertSame('12', $payload['v_rising_wine_slots']);
            self::assertArrayNotHasKey('wine_shared_slots', $payload);
            self::assertStringContainsString('WINEPREFIX="${HOME:?}/.wine-vrising"', $payload['start_params']);
            self::assertStringContainsString('xvfb-run -a wine ./VRisingServer.exe -batchmode -nographics -persistentDataPath ./save-data', $payload['start_params']);
            self::assertStringContainsString('-serverName {{arg:SERVER_NAME}} -gamePort {{PORT_GAME}} -queryPort {{PORT_QUERY}}', $payload['start_params']);
            self::assertSame(['game' => 27021, 'query' => 27022], array_column($payload['port_reservations'], 'port', 'role'));
            self::assertArrayNotHasKey(GameserverDepotCache::PAYLOAD_KEY, $payload);
        }

        $instance->getTemplate()->setStartParams('/opt/operator-vrising-launcher');
        $customPayload = $builder->buildRuntimePayload($instance);
        self::assertSame('/opt/operator-vrising-launcher', $customPayload['start_params']);
        self::assertArrayNotHasKey('v_rising_wine_slots', $customPayload);
    }

    #[TestWith([GameserverStorageMode::Dedicated])]
    #[TestWith([GameserverStorageMode::Auto])]
    public function testStockLinuxEnshroudedUsesWineAndQueriesTheFirstReservedPort(GameserverStorageMode $mode): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'enshrouded');
        self::assertNotNull($seed);
        [$instance, $blocks] = $this->buildSharedDepotInstance($seed, $mode);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'wine-agent', '203.0.113.9');
        $instance->setMaxSlots(16);
        $instance->setCurrentSlots(12);
        $builder = new InstanceJobPayloadBuilder($this->createStub(TemplateInstallResolverInterface::class), $blocks, $this->createStub(SharedStorageTemplateLocatorInterface::class));
        $install = $this->buildService(portBlocks: $blocks)->prepareInstall($instance);
        self::assertTrue($install['ok']);
        $payloads = [$install['payload'], $builder->buildRuntimePayload($instance), $builder->buildSniperUpdatePayload($instance), $builder->buildSniperInstallPayload($instance, allowDepotCache: true)];
        foreach ($payloads as $payload) {
            self::assertSame('enshrouded', $payload['game_key']);
            self::assertSame('2278520', $payload['steam_app_id']);
            self::assertSame('12', $payload['enshrouded_wine_slots']);
            self::assertStringContainsString('xvfb-run -a wine ./enshrouded_server.exe', $payload['start_params']);
            self::assertSame(['game' => 27021, 'query' => 27022], array_column($payload['port_reservations'], 'port', 'role'));
            self::assertArrayNotHasKey(GameserverDepotCache::PAYLOAD_KEY, $payload);
        }
        self::assertSame(27021, (new InstanceQueryResolver())->resolve($instance, $blocks->findByInstance($instance))->getPort());
    }

    #[TestWith([GameserverStorageMode::Dedicated, true])]
    #[TestWith([GameserverStorageMode::Auto, false])]
    public function testStockLinuxWindrosePreparesStandaloneInstallAndRuntime(GameserverStorageMode $mode, bool $legacy): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'windrose');
        self::assertNotNull($seed);
        if ($legacy) {
            $seed['start_params'] = WindroseSharedConfiguration::LEGACY_WINE_START;
            $seed['install_command'] = WindroseSharedConfiguration::LEGACY_WINE_INSTALL;
            $seed['update_command'] = WindroseSharedConfiguration::LEGACY_WINE_UPDATE;
        }
        [$instance, $blocks] = $this->buildSharedDepotInstance($seed, $mode);
        $builder = new InstanceJobPayloadBuilder($this->createStub(TemplateInstallResolverInterface::class), $blocks, $this->createStub(SharedStorageTemplateLocatorInterface::class));
        $install = $this->buildService(portBlocks: $blocks)->prepareInstall($instance);
        self::assertTrue($install['ok']);
        foreach ([$install['payload'], $builder->buildRuntimePayload($instance), $builder->buildSniperUpdatePayload($instance), $builder->buildSniperInstallPayload($instance, allowDepotCache: true)] as $payload) {
            self::assertSame('windrose', $payload['game_key']);
            self::assertSame('4129620', $payload['steam_app_id']);
            self::assertSame(WindroseSharedConfiguration::WINE_START, $payload['start_params']);
            self::assertSame(['game' => 27021, 'beacon' => 27022, 'game_tcp' => 27021], array_column($payload['port_reservations'], 'port', 'role'));
            self::assertSame('true', $payload['windrose_wine_managed_config']);
            self::assertArrayNotHasKey('windrose_managed_config', $payload);
            self::assertArrayNotHasKey(GameserverDepotCache::PAYLOAD_KEY, $payload);
        }
    }

    public function testStockLinuxHl2dmUsesItsGamePortForRconAndKeepsTheReservedBlock(): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'hl2dm');
        self::assertNotNull($seed);
        [$instance, $blocks] = $this->buildSharedDepotInstance($seed);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'source1-agent', '203.0.113.9', [], [
            GameserverDepotCache::CAPABILITY => true,
            GameserverDepotCache::SOURCE1_CAPABILITY => true,
            'gameserver_depot_reflink_dirs' => ['/srv/games'],
        ]);
        $install = $this->buildService(portBlocks: $blocks)->prepareInstall($instance);
        self::assertTrue($install['ok']);
        $builder = new InstanceJobPayloadBuilder($this->createStub(TemplateInstallResolverInterface::class), $blocks, $this->createStub(SharedStorageTemplateLocatorInterface::class));
        foreach ([$install['payload'], $builder->buildRuntimePayload($instance), $builder->buildSniperUpdatePayload($instance)] as $payload) {
            self::assertSame([27021, 27022, 27023], $payload['ports']);
            self::assertContains(['role' => 'rcon', 'protocol' => 'tcp', 'port' => 27021], $payload['port_reservations']);
            self::assertStringNotContainsString('+sv_queryport', $payload['start_params']);
            self::assertStringNotContainsString('+rcon_port', $payload['start_params']);
        }
        self::assertSame(27021, (new InstanceQueryResolver())->resolve($instance, $blocks->findByInstance($instance))->getPort());
    }

    #[TestWith(['cs2', '{{INSTANCE_DIR}}/game/cs2.sh', '+host_workshop_map'])]
    #[TestWith(['csgo_legacy', '{{INSTANCE_DIR}}/srcds_run -game csgo', '+workshop_start_map'])]
    public function testSourceInstallationOnlyPassesConfiguredWorkshopArguments(string $game, string $command, string $mapFlag): void
    {
        $instance = $this->buildInstance([], ['linux'], 'linux', startParams: $command.' +map de_dust2 +host_workshop_collection {{ WORKSHOP_COLLECTION }} +host_workshop_map {{ WORKSHOP_MAP }}');
        $instance->getTemplate()->setGameKey($game);
        $instance->setInstanceBaseDir('/srv/games');
        $instance->setInstallPath('/srv/games/gs342/counter-strike');
        $service = $this->buildService();

        $result = $service->prepareInstall($instance);
        self::assertTrue($result['ok']);
        self::assertSame('/srv/games', $result['payload']['base_dir']);
        self::assertSame('/srv/games/gs342/counter-strike', $result['payload']['install_path']);
        self::assertStringNotContainsString('workshop_', $result['payload']['start_params']);
        self::assertStringNotContainsString('WORKSHOP_', $result['payload']['start_params']);
        self::assertStringContainsString('+map {{MAP}}', $result['payload']['start_params']);
        self::assertStringContainsString('+exec server.cfg', $result['payload']['start_params']);
        self::assertSame('de_dust2', array_column($result['payload']['env_vars'], 'value', 'key')['MAP']);

        $instance->setSetupVars(['WORKSHOP_COLLECTION' => '123456', 'WORKSHOP_MAP' => '234567']);
        $result = $service->prepareInstall($instance);
        self::assertTrue($result['ok']);
        self::assertStringContainsString('+host_workshop_collection {{WORKSHOP_COLLECTION}}', $result['payload']['start_params']);
        self::assertStringContainsString($mapFlag.' {{WORKSHOP_MAP}}', $result['payload']['start_params']);
        $vars = array_column($result['payload']['env_vars'], 'value', 'key');
        self::assertSame('123456', $vars['WORKSHOP_COLLECTION']);
        self::assertSame('234567', $vars['WORKSHOP_MAP']);
    }

    public function testInstallStatusRequiresSetupCompletion(): void
    {
        $service = $this->buildService();
        $instance = $this->buildInstance(
            requirementVars: [
                [
                    'key' => 'server_name',
                    'label' => 'Server Name',
                    'type' => 'text',
                    'required' => true,
                    'scope' => 'customer_allowed',
                ],
            ],
            supportedOs: ['linux'],
            nodeOs: 'linux',
        );

        $status = $service->getInstallStatus($instance);

        self::assertFalse($status['is_ready']);
        self::assertSame('MISSING_REQUIREMENTS', $status['error_code'] ?? null);
    }

    public function testInstallStatusRejectsUnsupportedOs(): void
    {
        $service = $this->buildService();
        $instance = $this->buildInstance(
            requirementVars: [],
            supportedOs: ['linux'],
            nodeOs: 'windows',
        );

        $status = $service->getInstallStatus($instance);

        self::assertFalse($status['is_ready']);
        self::assertSame('TEMPLATE_OS_MISMATCH', $status['error_code'] ?? null);
    }

    public function testPrepareInstallWithSharedStorageReturnsErrorWhenNotSupported(): void
    {
        $locator = $this->createStub(SharedStorageTemplateLocatorInterface::class);
        $locator->method('findSharedStorageVariantForIdentity')->willReturn(null);

        $service = $this->buildService(sharedStorageLocator: $locator);
        $instance = $this->buildInstance(
            requirementVars: [],
            supportedOs: ['linux'],
            nodeOs: 'linux',
            installCommand: 'install',
            startParams: 'start',
        );

        $result = $service->prepareInstall($instance, true);

        self::assertFalse($result['ok']);
        self::assertSame('SHARED_STORAGE_NOT_SUPPORTED', $result['error_code'] ?? null);
    }

    public function testPrepareInstallWithSharedStorageIncludesPayloadWhenSupported(): void
    {
        $sharedTemplate = new Template(
            'game',
            'Game',
            null,
            null,
            null,
            [],
            'start',
            [],
            [],
            [],
            [],
            'install',
            'update',
            [],
            [],
            [],
            [],
            ['linux'],
            [],
            ['shared_paths' => [['source' => 'maps', 'target' => 'maps', 'mode' => 'symlink', 'readonly' => true]]],
        );

        $locator = $this->createStub(SharedStorageTemplateLocatorInterface::class);
        $locator->method('findSharedStorageVariantForIdentity')->willReturn($sharedTemplate);

        $service = $this->buildService(sharedStorageLocator: $locator);
        $instance = $this->buildInstance(
            requirementVars: [],
            supportedOs: ['linux'],
            nodeOs: 'linux',
            installCommand: 'install',
            startParams: 'start',
        );

        $result = $service->prepareInstall($instance, true);

        self::assertTrue($result['ok']);
        self::assertSame('true', $result['payload']['use_shared_storage'] ?? null);
        self::assertNotEmpty($result['payload']['shared_paths'] ?? []);
    }

    public function testInitialInstallationAndGameSwitchCanUseAnAnonymousDepotCache(): void
    {
        $instance = $this->buildInstance([], ['linux'], 'linux',
            'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 730 validate +quit',
            '{{INSTANCE_DIR}}/game/cs2.sh');
        $template = $instance->getTemplate();
        $template->setGameKey('cs2');
        $template->setSteamAppId(730);
        $template->setSniperProfile('steam');
        $template->setUpdateCommand('steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 730 +quit');
        $template->setRequirements(['shared_paths' => [['source' => 'game/bin', 'target' => 'bin', 'mode' => 'bind', 'readonly' => true]]]);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'cache-agent', null, [], ['gameserver_depot_cache' => true]);

        $resolver = $this->createStub(TemplateInstallResolverInterface::class);
        $builder = new InstanceJobPayloadBuilder($resolver, $this->createStub(PortBlockRepositoryInterface::class), $this->createStub(SharedStorageTemplateLocatorInterface::class));
        $service = $this->buildService();
        $cacheRecipe = ['steam_app_id' => '730', 'platforms' => ['linux']];

        $install = $service->prepareInstall($instance, true);
        self::assertTrue($install['ok']);
        self::assertSame($cacheRecipe, $install['payload']['game_depot_cache']);
        self::assertSame('cs2', $install['payload']['game_key']);
        self::assertArrayNotHasKey('use_shared_storage', $install['payload']);
        self::assertArrayNotHasKey('shared_paths', $install['payload']);
        $switch = $builder->buildSniperInstallPayload($instance, allowDepotCache: true);
        self::assertSame($cacheRecipe, $switch['game_depot_cache']);
        self::assertArrayNotHasKey('game_depot_cache', $builder->buildSniperInstallPayload($instance));
        self::assertArrayNotHasKey('game_depot_cache', $builder->buildSniperUpdatePayload($instance));

        $instance->setSteamAccount('customer-steam');
        $instance->setSetupVars(['STEAM_PASSWORD' => 'account-password']);
        self::assertArrayNotHasKey('game_depot_cache', $service->prepareInstall($instance)['payload']);
        $instance->setSteamAccount(null);
        $instance->setSetupVars([]);
        $instance->setLockedBuildId('12345');
        self::assertArrayNotHasKey('game_depot_cache', $service->prepareInstall($instance)['payload']);
        $instance->setLockedBuildId(null);

        $instance->setSharedStorageEnabled(true);
        $legacy = $service->prepareInstall($instance, true);
        self::assertArrayNotHasKey('game_depot_cache', $legacy['payload']);
        self::assertSame('true', $legacy['payload']['use_shared_storage']);
        $instance->setSharedStorageEnabled(false);

        $instance->setStorageMode(GameserverStorageMode::Dedicated);
        $dedicated = $service->prepareInstall($instance, true);
        self::assertTrue($dedicated['ok']);
        self::assertArrayNotHasKey('game_depot_cache', $dedicated['payload']);
        self::assertArrayNotHasKey('shared_paths', $dedicated['payload']);

        $instance->setStorageMode(GameserverStorageMode::Shared);
        $instance->setInstanceBaseDir('/srv/games');
        $instance->setInstallPath('/srv/games/cs2/customer');
        self::assertSame('GAMESERVER_SHARED_STORAGE_UNAVAILABLE', $service->prepareInstall($instance)['error_code']);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'cache-agent', null, [], [
            'gameserver_depot_cache' => true,
            'gameserver_depot_reflink_dirs' => ['/srv/games'],
        ]);
        $shared = $service->prepareInstall($instance);
        self::assertTrue($shared['ok']);
        $requiredRecipe = $cacheRecipe + ['require_reflink' => true];
        self::assertSame($requiredRecipe, $shared['payload']['game_depot_cache']);
        self::assertSame($requiredRecipe, $builder->buildSniperUpdatePayload($instance)['game_depot_cache']);
        self::assertSame(GameserverStorageMode::Shared, $instance->draftForGame($template, '/srv/games/cs2/switch')->getStorageMode());

        $instance->setInstallPath('/srv/games-private/cs2');
        self::assertSame('GAMESERVER_SHARED_STORAGE_UNAVAILABLE', $service->prepareInstall($instance)['error_code']);
        $instance->setStorageMode(GameserverStorageMode::Auto);

        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'old-agent', null);
        self::assertArrayNotHasKey('game_depot_cache', $service->prepareInstall($instance)['payload']);
    }

    public function testSeparatelyProbedNestedPoolControlsSharedStorageEligibility(): void
    {
        $catalog = new GameTemplateSeedCatalog();
        $seed = array_find($catalog->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'cs2');
        self::assertNotNull($seed);
        [$instance, $blocks] = $this->buildSharedDepotInstance($seed);
        $template = $instance->getTemplate();
        $node = $instance->getNode();
        $cache = new GameserverDepotCache($catalog);
        $node->recordHeartbeat(['os' => 'linux'], 'nested-probe-agent', null, [], [
            GameserverDepotCache::CAPABILITY => true,
            'gameserver_depot_reflink_dirs' => ['/srv/games', '/srv/games/ext4/reflink', '/srv/games/conflict'],
            'gameserver_depot_non_reflink_dirs' => ['/srv/games/ext4/', '/srv/games/conflict'],
        ]);

        self::assertTrue($cache->supportsSharedStorage($node, $template, '/srv/games'));
        self::assertFalse($cache->supportsSharedStorage($node, $template, '/srv/games/ext4'));
        self::assertFalse($cache->supportsSharedStorage($node, $template, '/srv/games', '/srv/games/ext4/customer'));
        self::assertTrue($cache->supportsSharedStorage($node, $template, '/srv/games/ext4-sibling'));
        self::assertTrue($cache->supportsSharedStorage($node, $template, '/srv/games/ext4/reflink', '/srv/games/ext4/reflink/customer'));
        self::assertFalse($cache->supportsSharedStorage($node, $template, '/srv/games/conflict'));
        self::assertSame(
            [$template->getId() => [$node->getId() => [
                'verified' => ['/srv/games', '/srv/games/ext4/reflink'],
                'rejected' => ['/srv/games/ext4', '/srv/games/conflict'],
                'exact' => false,
            ]]],
            $cache->sharedInstallationDirectories([$node], [$template]),
        );

        $instance->setInstallPath('/srv/games/ext4/customer');
        $service = $this->buildService(portBlocks: $blocks);
        self::assertSame('GAMESERVER_SHARED_STORAGE_UNAVAILABLE', $service->prepareInstall($instance)['error_code']);

        $node->recordHeartbeat(['os' => 'linux'], 'previous-agent', null, [], [
            GameserverDepotCache::CAPABILITY => true,
            'gameserver_depot_reflink_dirs' => ['/srv/games'],
        ]);
        self::assertTrue($cache->supportsSharedStorage($node, $template, '/srv/games/ext4'));
    }

    /** @param list<string> $platforms */
    #[TestWith(['csgo_legacy', 740, ['linux']])]
    #[TestWith(['css', 232330, ['linux'], GameserverDepotCache::SOURCE1_CAPABILITY, false, false])]
    #[TestWith(['tf2', 232250, ['linux']])]
    #[TestWith(['hl2dm', 232370, ['linux'], GameserverDepotCache::SOURCE1_CAPABILITY, false, false])]
    #[TestWith(['l4d', 222840, ['linux']])]
    #[TestWith(['l4d2', 222860, ['windows', 'linux']])]
    #[TestWith(['dods', 232290, ['linux'], GameserverDepotCache::SOURCE1_CAPABILITY, false, false])]
    #[TestWith(['garrys_mod', 4020, ['linux']])]
    #[TestWith(['rust', 258550, ['linux'], GameserverDepotCache::NATIVE_CAPABILITY])]
    #[TestWith(['palworld', 2394010, ['linux'], GameserverDepotCache::NATIVE_CAPABILITY, false, false])]
    #[TestWith(['satisfactory', 1690800, ['linux'], GameserverDepotCache::NATIVE_CAPABILITY, false, false])]
    #[TestWith(['valheim', 896660, ['linux'], GameserverDepotCache::NATIVE_CAPABILITY, true, false])]
    #[TestWith(['project_zomboid', 380870, ['linux'], GameserverDepotCache::NATIVE_CAPABILITY, true])]
    #[TestWith(['seven_days_to_die', 294420, ['linux'], GameserverDepotCache::NATIVE_CAPABILITY, true])]
    public function testSharedStorageRequiresACapableNodeAndATrustedNativeTemplate(string $gameKey, int $appId, array $platforms, string $profileCapability = GameserverDepotCache::SOURCE1_CAPABILITY, bool $requiresExplicitApp = false, bool $newSharedAllowed = true): void
    {
        $catalog = new GameTemplateSeedCatalog();
        $seed = array_find($catalog->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === $gameKey);
        self::assertNotNull($seed);
        self::assertSame($appId, $seed['steam_app_id']);

        [$instance, $blocks] = $this->buildSharedDepotInstance($seed);
        $template = $instance->getTemplate();

        $node = $instance->getNode();
        $capabilities = ['gameserver_depot_cache' => true, 'gameserver_depot_reflink_dirs' => ['/srv/games']];
        $otherCapability = $profileCapability === GameserverDepotCache::NATIVE_CAPABILITY ? GameserverDepotCache::SOURCE1_CAPABILITY : GameserverDepotCache::NATIVE_CAPABILITY;
        $cache = new GameserverDepotCache($catalog);
        $service = $this->buildService(portBlocks: $blocks);
        $resolver = $this->createStub(TemplateInstallResolverInterface::class);
        $builder = new InstanceJobPayloadBuilder($resolver, $blocks, $this->createStub(SharedStorageTemplateLocatorInterface::class));

        $node->recordHeartbeat(['os' => 'linux'], 'old-agent', null, [], $capabilities + [$otherCapability => true]);
        self::assertSame('GAMESERVER_SHARED_STORAGE_UNAVAILABLE', $service->prepareInstall($instance)['error_code']);
        self::assertSame([], $cache->sharedInstallationDirectories([$node], [$template]));

        if ($requiresExplicitApp) {
            $node->recordHeartbeat(['os' => 'linux'], 'previous-native-agent', null, [], $capabilities + [$profileCapability => true]);
            self::assertFalse($cache->supportsSharedStorage($node, $template, '/srv/games'));
            $capabilities[GameserverDepotCache::NATIVE_APPS] = [(string) $appId];
        }

        $node->recordHeartbeat(['os' => 'linux'], 'new-agent', null, [], $capabilities + [$profileCapability => 'true']);
        self::assertFalse($cache->supportsSharedStorage($node, $template, '/srv/games'));

        $node->recordHeartbeat(['os' => 'linux'], 'new-agent', null, [], $capabilities + [$profileCapability => true]);
        $newOfferPaths = $newSharedAllowed ? [42 => [$node->getId() => [
            'verified' => ['/srv/games'],
            'rejected' => [],
            'exact' => false,
        ]]] : [];
        self::assertSame($newOfferPaths, $cache->sharedInstallationDirectories([$node], [$template]));
        self::assertSame($newSharedAllowed, $cache->supportsNewSharedStorage($node, $template, '/srv/games/customer'));
        self::assertTrue($cache->supportsSharedStorage($node, $template, '/srv/games/customer'));
        self::assertFalse($cache->supportsSharedStorage($node, $template, '/srv/games-other'));
        $install = $service->prepareInstall($instance);
        self::assertTrue($install['ok']);
        $recipe = ['steam_app_id' => (string) $appId, 'platforms' => $platforms, 'require_reflink' => true];
        self::assertSame($recipe, $install['payload']['game_depot_cache']);
        self::assertSame($recipe, $builder->buildSniperUpdatePayload($instance)['game_depot_cache']);

        if ($requiresExplicitApp) {
            $template->setRequiredPorts([['name' => 'game', 'protocol' => 'tcp'], ['name' => 'query', 'protocol' => 'udp']]);
            self::assertFalse($cache->supportsSharedStorage($node, $template, '/srv/games'));
            $template->setRequiredPorts(array_reverse($seed['required_ports']));
            self::assertFalse($cache->supportsSharedStorage($node, $template, '/srv/games'));
            $template->setRequiredPorts($seed['required_ports']);
        }

        if ($profileCapability === GameserverDepotCache::NATIVE_CAPABILITY) {
            $template->setStartParams($seed['start_params'].' --custom-start');
            self::assertFalse($cache->supportsSharedStorage($node, $template, '/srv/games/customer'));
            self::assertSame([], $cache->sharedInstallationDirectories([$node], [$template]));
            self::assertSame('GAMESERVER_SHARED_STORAGE_UNAVAILABLE', $service->prepareInstall($instance)['error_code']);
            $instance->setStorageMode(GameserverStorageMode::Auto);
            self::assertSame(
                $newSharedAllowed ? ['steam_app_id' => (string) $appId, 'platforms' => $platforms] : null,
                $service->prepareInstall($instance)['payload']['game_depot_cache'] ?? null,
            );
            $template->setStartParams($seed['start_params']);
            $instance->setStorageMode(GameserverStorageMode::Shared);
        }

        $template->setUpdateCommand($seed['update_command'].' && custom-update');
        self::assertSame('GAMESERVER_SHARED_STORAGE_UNAVAILABLE', $service->prepareInstall($instance)['error_code']);
        self::assertSame([], $cache->sharedInstallationDirectories([$node], [$template]));
    }

    #[TestWith(['factorio', GameserverStorageMode::Auto, 'udp'])]
    #[TestWith(['factorio', GameserverStorageMode::Dedicated, 'udp'])]
    #[TestWith(['terraria', GameserverStorageMode::Auto, 'tcp'])]
    #[TestWith(['terraria', GameserverStorageMode::Dedicated, 'tcp'])]
    public function testSmallStockArchivesInstallAndUpdateWithoutASharedDepot(string $game, GameserverStorageMode $mode, string $protocol): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === $game);
        self::assertNotNull($seed);
        [$instance, $blocks] = $this->buildSharedDepotInstance($seed, $mode);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'archive-agent', null, [], [
            GameserverDepotCache::CAPABILITY => true,
            OfficialArchiveGameConfiguration::STANDALONE_CAPABILITY => [$game],
        ]);
        $locator = $this->createStub(SharedStorageTemplateLocatorInterface::class);
        $resolver = $this->createStub(TemplateInstallResolverInterface::class);
        $builder = new InstanceJobPayloadBuilder($resolver, $blocks, $locator);
        $service = $this->buildService(portBlocks: $blocks);
        $install = $service->prepareInstall($instance);
        self::assertTrue($install['ok']);
        self::assertFalse(GameserverDepotCache::allowsNewSharedStorage($instance->getTemplate()));

        foreach ([$install['payload'], $builder->buildSniperInstallPayload($instance, allowDepotCache: true), $builder->buildSniperUpdatePayload($instance), $builder->buildRuntimePayload($instance)] as $payload) {
            self::assertSame($game, $payload['game_key']);
            self::assertSame((string) $seed['steam_app_id'], $payload['steam_app_id']);
            self::assertSame($game, $payload['official_game_archive']);
            self::assertSame('16', $payload['official_game_archive_slots']);
            self::assertArrayNotHasKey(GameserverDepotCache::PAYLOAD_KEY, $payload);
            self::assertSame([['role' => 'game', 'protocol' => $protocol, 'port' => 27021]], $payload['port_reservations']);
            self::assertSame($seed['start_params'], $payload['start_params']);
        }

        self::assertArrayNotHasKey('official_game_archive', $builder->buildSniperUpdatePayload($instance, targetBuildId: '12345'));
        $instance->setSteamAccount('customer-steam');
        $instance->setSetupVars(['STEAM_PASSWORD' => 'fixture-password']);
        self::assertArrayNotHasKey('official_game_archive', $builder->buildSniperInstallPayload($instance));
        $instance->setSteamAccount(null);
        $instance->setSetupVars([]);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'undetected-archive-agent', null);
        self::assertArrayNotHasKey('official_game_archive', $builder->buildSniperUpdatePayload($instance));
        self::assertSame($game, $builder->buildRuntimePayload($instance)['official_game_archive']);
        $instance->getTemplate()->setInstallCommand($seed['install_command'].' && custom-install');
        self::assertArrayNotHasKey('official_game_archive', $service->prepareInstall($instance)['payload']);
        self::assertArrayNotHasKey('official_game_archive', $builder->buildRuntimePayload($instance));
    }

    #[TestWith(['valheim', 'linux', GameserverStorageMode::Auto])]
    #[TestWith(['valheim', 'linux', GameserverStorageMode::Dedicated])]
    #[TestWith(['valheim', 'linux', GameserverStorageMode::Shared])]
    #[TestWith(['valheim_windows', 'windows', GameserverStorageMode::Dedicated])]
    public function testValheimInstallUsesTheSameCustomerStartOptionsAsRuntime(string $gameKey, string $os, GameserverStorageMode $mode): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === $gameKey);
        self::assertNotNull($seed);
        [$instance, $blocks] = $this->buildSharedDepotInstance($seed, $mode);
        $instance->getTemplate()->setSupportedOs([$os]);
        $instance->getNode()->recordHeartbeat(['os' => $os], 'new-agent', null, [], [
            GameserverDepotCache::CAPABILITY => true,
            GameserverDepotCache::NATIVE_CAPABILITY => true,
            GameserverDepotCache::NATIVE_APPS => ['896660'],
            'gameserver_depot_reflink_dirs' => ['/srv/games'],
        ]);
        $builder = new InstanceJobPayloadBuilder($this->createStub(TemplateInstallResolverInterface::class), $blocks, $this->createStub(SharedStorageTemplateLocatorInterface::class));
        $installer = $this->buildService(portBlocks: $blocks);
        if ($os === 'windows') {
            $default = $installer->prepareInstall($instance);
            self::assertTrue($default['ok']);
            self::assertSame($seed['start_params'], $default['payload']['start_params']);
        }

        $instance->setSetupVars(['VALHEIM_PUBLIC' => '0', 'VALHEIM_CROSSPLAY' => '1']);
        $result = $installer->prepareInstall($instance);
        self::assertTrue($result['ok']);
        self::assertSame($builder->buildRuntimePayload($instance)['start_params'], $result['payload']['start_params']);
        self::assertStringContainsString('-public {{VALHEIM_PUBLIC}} -crossplay', $result['payload']['start_params']);
        $variables = array_column($result['payload']['env_vars'], 'value', 'key');
        self::assertSame('0', $variables['VALHEIM_PUBLIC']);
        self::assertSame('1', $variables['VALHEIM_CROSSPLAY']);
    }

    public function testSharedSevenDaysPinsTheSaveFolderAndReservesTheFourthUdpPort(): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'seven_days_to_die');
        self::assertNotNull($seed);
        [$instance, $blocks] = $this->buildSharedDepotInstance($seed);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'new-agent', null, [], [
            GameserverDepotCache::CAPABILITY => true,
            GameserverDepotCache::NATIVE_CAPABILITY => true,
            GameserverDepotCache::NATIVE_APPS => ['294420'],
            'gameserver_depot_reflink_dirs' => ['/srv/games'],
        ]);
        $builder = new InstanceJobPayloadBuilder($this->createStub(TemplateInstallResolverInterface::class), $blocks, $this->createStub(SharedStorageTemplateLocatorInterface::class));
        $install = $this->buildService(portBlocks: $blocks)->prepareInstall($instance);
        self::assertTrue($install['ok']);
        foreach ([$install['payload'], $builder->buildRuntimePayload($instance), $builder->buildSniperUpdatePayload($instance)] as $payload) {
            self::assertStringContainsString('tee -a --output-error=warn -- "$output_log"', $payload['start_params']);
            self::assertStringEndsWith('LD_LIBRARY_PATH=. exec {{arg:INSTANCE_DIR}}/7DaysToDieServer.x86_64 -logfile - -configfile=serverconfig.xml -quit -batchmode -nographics -dedicated -UserDataFolder={{arg:INSTANCE_DIR}}/.local/share/7DaysToDie', $payload['start_params']);
            self::assertSame('true', $payload['seven_days_to_die_managed_ports']);
            self::assertSame([27021, 27022, 27023, 27024], $payload['ports']);
            $ports = array_column($payload['port_reservations'], null, 'role');
            self::assertSame(['role' => 'game_follower', 'protocol' => 'udp', 'port' => 27024], $ports['game_follower']);
            self::assertSame(['role' => 'webdashboard', 'protocol' => 'tcp', 'port' => 27022], $ports['webdashboard']);
            self::assertSame(['role' => 'telnet', 'protocol' => 'tcp', 'port' => 27023], $ports['telnet']);
        }

        $instance->setStorageMode(GameserverStorageMode::Dedicated);
        $standalone = $builder->buildRuntimePayload($instance);
        self::assertStringContainsString('-logfile - -configfile=serverconfig.xml', $standalone['start_params']);
        self::assertStringNotContainsString('-UserDataFolder', $standalone['start_params']);
        self::assertSame([27021, 27022, 27023], $standalone['ports']);
    }

    /** @param TemplateSeed $seed
     * @return array{Instance, PortBlockRepositoryInterface}
     */
    private function buildSharedDepotInstance(array $seed, GameserverStorageMode $mode = GameserverStorageMode::Shared, ?int $existingPortCount = null): array
    {
        $instance = $this->buildInstance([], $seed['supported_os'] ?? ['linux'], 'linux', $seed['install_command'], $seed['start_params']);
        $template = $instance->getTemplate();
        $template->setGameKey($seed['game_key']);
        $template->setSteamAppId($seed['steam_app_id']);
        $template->setSniperProfile($seed['sniper_profile']);
        $template->setUpdateCommand($seed['update_command']);
        $template->setRequiredPorts($seed['required_ports']);
        (new \ReflectionProperty(Template::class, 'id'))->setValue($template, 42);
        $instance->setStorageMode($mode);
        $instance->setInstanceBaseDir('/srv/games');
        $instance->setInstallPath('/srv/games/customer');
        $pool = new PortPool($instance->getNode(), 'Shared Games', 'games', 27000, 27100);
        $block = new PortBlock($pool, $instance->getCustomer(), 27021, 27020 + ($existingPortCount ?? count(MinecraftPortPlan::forInstance($instance))));
        $instance->setPortBlockId($block->getId());
        $blocks = $this->createStub(PortBlockRepositoryInterface::class);
        $blocks->method('find')->willReturn($block);
        $blocks->method('findByInstance')->willReturn($block);

        return [$instance, $blocks];
    }

    private function buildService(?SharedStorageTemplateLocatorInterface $sharedStorageLocator = null, ?PortBlockRepositoryInterface $portBlocks = null): InstanceInstallService
    {
        $resolver = $this->createStub(TemplateInstallResolverInterface::class);
        $resolver->method('resolveInstallCommand')->willReturn('install');
        $resolver->method('resolveUpdateCommand')->willReturn('update');

        return new InstanceInstallService(
            new SetupChecker(),
            $this->createStub(PortPoolRepositoryInterface::class),
            $portBlocks ?? $this->createStub(PortBlockRepositoryInterface::class),
            $this->createStub(PortLeaseManagerInterface::class),
            $resolver,
            $sharedStorageLocator ?? $this->createStub(SharedStorageTemplateLocatorInterface::class),
            $this->createStub(EntityManagerInterface::class),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $requirementVars
     * @param string[] $supportedOs
     */
    private function buildInstance(
        array $requirementVars,
        array $supportedOs,
        string $nodeOs,
        string $installCommand = 'install',
        string $startParams = 'start',
    ): Instance {
        $template = new Template(
            'game',
            'Game',
            null,
            null,
            null,
            [],
            $startParams,
            [],
            [],
            [],
            [],
            $installCommand,
            'update',
            [],
            [],
            $requirementVars,
            [],
            $supportedOs,
            [],
            [],
        );

        $customer = new User('customer@example.com', UserType::Customer);
        $agent = new Agent('node-1', [
            'key_id' => 'key-1',
            'nonce' => 'nonce',
            'ciphertext' => 'ciphertext',
        ]);
        $agent->recordHeartbeat(['os' => $nodeOs], '1.0.0', null);

        return new Instance(
            $customer,
            $template,
            $agent,
            100,
            1024,
            10240,
            null,
            InstanceStatus::PendingSetup,
            InstanceUpdatePolicy::Manual,
        );
    }
}
