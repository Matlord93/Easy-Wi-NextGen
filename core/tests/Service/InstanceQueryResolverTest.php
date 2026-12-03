<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Module\Core\Application\GameTemplateSeedCatalog;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\ArkSharedConfiguration;
use App\Module\Gameserver\Application\Query\InstanceQueryResolver;
use App\Module\Gameserver\Application\Query\InvalidInstanceQueryConfiguration;
use App\Module\Gameserver\Application\SatisfactoryPorts;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class InstanceQueryResolverTest extends TestCase
{
    public function testResolvesSourceA2sFromSteamTemplateUsingQueryPort(): void
    {
        $instance = $this->createInstance('cs2', 730, [
            ['name' => 'game', 'protocol' => 'udp'],
            ['name' => 'query', 'protocol' => 'udp'],
        ]);
        $portBlock = $this->createPortBlock($instance, 27015, 27016);

        $resolver = new InstanceQueryResolver();
        $spec = $resolver->resolve($instance, $portBlock);

        self::assertTrue($spec->isSupported());
        self::assertSame('steam_a2s', $spec->getType());
        self::assertSame(27016, $spec->getPort());
    }

    public function testResolvesMinecraftType(): void
    {
        $instance = $this->createInstance('minecraft_vanilla_all', null, [
            ['name' => 'game', 'protocol' => 'tcp'],
        ]);
        $portBlock = $this->createPortBlock($instance, 25565, 25565);

        $resolver = new InstanceQueryResolver();
        $spec = $resolver->resolve($instance, $portBlock);

        self::assertTrue($spec->isSupported());
        self::assertSame('minecraft_java', $spec->getType());
        self::assertSame(25565, $spec->getPort());
    }

    public function testStockLinuxArkUsesTheQueryPortPassedToEachLaunchMode(): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'ark');
        self::assertNotNull($seed);
        $instance = $this->createInstance($seed['game_key'], $seed['steam_app_id'], $seed['required_ports']);
        $instance->getTemplate()->setSupportedOs(['linux']);
        $instance->setSetupVars(['GAME_PORT' => '7779', 'SV_QUERYPORT' => '27015']);
        $block = $this->createPortBlock($instance, 7777, 7779);
        $resolver = new InstanceQueryResolver();

        foreach ([$seed['start_params'], ArkSharedConfiguration::LEGACY_START] as $startParams) {
            $instance->getTemplate()->setStartParams($startParams);
            foreach ([[GameserverStorageMode::Auto, 7778], [GameserverStorageMode::Dedicated, 7778], [GameserverStorageMode::Shared, 7779]] as [$mode, $queryPort]) {
                $instance->setStorageMode($mode);
                $spec = $resolver->resolve($instance, $block);
                self::assertSame('steam_a2s', $spec->getType());
                self::assertSame($queryPort, $spec->getPort());
                self::assertSame('required_query_port', $spec->getExtra()['resolved_port_source']);
            }
        }

        $instance->getTemplate()->setStartParams($seed['start_params'].' -NoBattleye');
        self::assertSame(27015, $resolver->resolve($instance, $block)->getPort());

        $instance->getTemplate()->setGameKey('ark_windows');
        $instance->getTemplate()->setSupportedOs(['windows']);
        self::assertSame(27015, $resolver->resolve($instance, $block)->getPort());
    }

    #[TestWith(['valheim', 27660])]
    #[TestWith(['palworld', 27680])]
    public function testStockLinuxValheimAndPalworldUseTheirReservedSteamQueryPort(string $gameKey, int $gamePort): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === $gameKey);
        self::assertNotNull($seed);
        $instance = $this->createInstance($seed['game_key'], $seed['steam_app_id'], $seed['required_ports']);
        $template = $instance->getTemplate();
        $template->setSupportedOs(['linux']);
        $template->setStartParams($seed['start_params']);
        $template->setRequirements(['query' => ['type' => 'steam_a2s', 'query_port_behavior' => 'same_as_game_port']]);
        $instance->setSetupVars(['GAME_PORT' => '2456', 'QUERY_PORT' => '2457']);
        $queryPort = $gamePort + 1;
        $block = $this->createPortBlock($instance, $gamePort, $queryPort);
        $resolver = new InstanceQueryResolver();

        foreach (GameserverStorageMode::cases() as $mode) {
            $instance->setStorageMode($mode);
            $spec = $resolver->resolve($instance, $block);
            self::assertSame('steam_a2s', $spec->getType());
            self::assertSame($queryPort, $spec->getPort());
            self::assertSame('required_query_port', $spec->getExtra()['resolved_port_source']);
        }

        self::assertSame(2456, $resolver->resolve($instance, $this->createPortBlock($instance, $gamePort, $gamePort))->getPort());
        self::assertSame($queryPort, $resolver->resolve($instance, $this->createPortBlock($instance, $gamePort, $gamePort + 4))->getPort());
        if ($gameKey === 'valheim') {
            $instance->setSetupVars(['GAME_PORT' => '2456', 'VALHEIM_CROSSPLAY' => '1']);
            self::assertFalse($resolver->resolve($instance, $block)->isSupported());
            $template->setRequirements([]);
            self::assertFalse($resolver->resolve($instance, $block)->isSupported());
            $template->setRequirements(['query' => ['type' => 'steam_a2s', 'port' => 28900]]);
            self::assertSame(28900, $resolver->resolve($instance, $block)->getPort());
        }
        $instance->setSetupVars(['GAME_PORT' => '2456', 'QUERY_PORT' => '2458', 'VALHEIM_CROSSPLAY' => '0']);
        $template->setRequirements(['query' => ['type' => 'steam_a2s', 'port' => 28900]]);
        self::assertSame(28900, $resolver->resolve($instance, $block)->getPort());
        $template->setRequirements(['query' => ['type' => 'steam_a2s', 'port_behavior' => 'explicit']]);
        self::assertSame(2458, $resolver->resolve($instance, $block)->getPort());
        $template->setRequirements(['query' => ['type' => 'steam_a2s', 'port_behavior' => 'plus_one']]);
        self::assertSame($queryPort, $resolver->resolve($instance, $block)->getPort());
        $template->setRequirements([]);
        $instance->setSetupVars(['GAME_PORT' => '2456', 'SV_QUERYPORT' => '27015']);
        self::assertSame(27015, $resolver->resolve($instance, $block)->getPort());

        $instance->setSetupVars(['GAME_PORT' => '2456']);
        $template->setStartParams($seed['start_params'].' -custom');
        self::assertSame(2456, $resolver->resolve($instance, $block)->getPort());
        $template->setGameKey($gameKey.'_windows');
        $template->setSupportedOs(['windows']);
        $template->setStartParams($seed['start_params']);
        self::assertSame(2456, $resolver->resolve($instance, $block)->getPort());
    }

    public function testValheimNativeCrossplayFlagCanBeOverriddenBySavedSettings(): void
    {
        $instance = $this->createInstance('valheim_windows', 896660, [['name' => 'game', 'protocol' => 'udp']]);
        $template = $instance->getTemplate();
        $template->setStartParams('valheim_server.exe -crossplay -name "Valheim"');
        $block = $this->createPortBlock($instance, 2456, 2457);
        $resolver = new InstanceQueryResolver();

        self::assertFalse($resolver->resolve($instance, $block)->isSupported());
        $instance->setSetupVars(['VALHEIM_CROSSPLAY' => '0']);
        self::assertSame('steam_a2s', $resolver->resolve($instance, $block)->getType());

        $instance->setSetupVars([]);
        $template->setStartParams('valheim_server.exe -name "Valheim -crossplay server"');
        self::assertSame('steam_a2s', $resolver->resolve($instance, $block)->getType());
    }

    public function testStockLinuxSatisfactoryRequiresAgentSupportAndQueriesTheReservedGamePort(): void
    {
        $instance = $this->createInstance('satisfactory', 1690800, [
            ['name' => 'game', 'protocol' => 'udp'],
            ['name' => 'query', 'protocol' => 'udp'],
        ]);
        $template = $instance->getTemplate();
        $template->setStartParams('{{INSTANCE_DIR}}/FactoryServer.sh -log -unattended');
        $instance->setSetupVars(['GAME_PORT' => '7777', 'QUERY_PORT' => '15777']);
        $block = $this->createPortBlock($instance, 27620, 27621);
        $resolver = new InstanceQueryResolver();
        self::assertFalse($resolver->resolve($instance, $block)->isSupported());

        $instance->getNode()->setMetadata([SatisfactoryPorts::QUERY_CAPABILITY => true]);
        foreach (GameserverStorageMode::cases() as $mode) {
            $instance->setStorageMode($mode);
            $spec = $resolver->resolve($instance, $block);
            self::assertSame(SatisfactoryPorts::QUERY_TYPE, $spec->getType());
            self::assertSame(27620, $spec->getPort());
            self::assertSame('required_game_port', $spec->getExtra()['resolved_port_source']);
        }

        $template->setRequirements(['query' => false]);
        self::assertFalse($resolver->resolve($instance, $block)->isSupported());
        $template->setStartParams('/opt/custom/start');
        $template->setRequirements(['query' => ['type' => SatisfactoryPorts::QUERY_TYPE, 'port' => 7777]]);
        self::assertSame(7777, $resolver->resolve($instance, $block)->getPort());
    }

    #[TestWith(['factorio'])]
    #[TestWith(['terraria'])]
    public function testOfficialSharedArchivesDoNotUseTheSeededSteamQuery(string $gameKey): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === $gameKey);
        self::assertNotNull($seed);
        $instance = $this->createInstance($seed['game_key'], $seed['steam_app_id'], $seed['required_ports']);
        $instance->setStorageMode(GameserverStorageMode::Shared);
        $template = $instance->getTemplate();
        $template->setSupportedOs(['linux']);
        $template->setStartParams($seed['start_params']);
        $stockRequirements = ['query' => ['type' => 'steam_a2s', 'query_port_behavior' => 'same_as_game_port']];
        $template->setRequirements($stockRequirements);
        $block = $this->createPortBlock($instance, 30100, 30100);
        $resolver = new InstanceQueryResolver();

        self::assertFalse($resolver->resolve($instance, $block)->isSupported());
        $template->setRequirements([]);
        self::assertFalse($resolver->resolve($instance, $block)->isSupported());

        $template->setRequirements(['query' => ['type' => 'steam_a2s', 'port' => 30110]]);
        self::assertSame(30110, $resolver->resolve($instance, $block)->getPort());

        $template->setRequirements($stockRequirements);
        $instance->setStorageMode(GameserverStorageMode::Dedicated);
        self::assertSame('steam_a2s', $resolver->resolve($instance, $block)->getType());

        $instance->setStorageMode(GameserverStorageMode::Shared);
        $template->setStartParams('/opt/custom/start');
        self::assertSame('steam_a2s', $resolver->resolve($instance, $block)->getType());
    }

    public function testPrefersMetadataPublicIpWhenHeartbeatIpIsLoopback(): void
    {
        $instance = $this->createInstance('l4d2', 550, [
            ['name' => 'game', 'protocol' => 'udp'],
            ['name' => 'query', 'protocol' => 'udp'],
        ]);
        $instance->getNode()->setMetadata([
            'public_ip' => '203.0.113.9',
        ]);
        $instance->getNode()->recordHeartbeat([], '1.0.0', '127.0.0.1');

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27016));

        self::assertSame('203.0.113.9', $spec->getHost());
        self::assertSame(27015, $spec->getPort());
        self::assertSame('node_ip', $spec->getExtra()['resolved_host_source']);
    }

    public function testPrefersNodeHeartbeatAddressOverTheNodeHostname(): void
    {
        $instance = $this->createInstance('seven_days_to_die', 294420, [['name' => 'game', 'protocol' => 'udp']]);
        $instance->setSetupVars(['BIND_IP' => '0.0.0.0', 'PUBLIC_IP' => '::ffff:127.0.1.1']);
        $instance->getNode()->setMetadata(['hostname' => 'node.local']);
        $instance->getNode()->recordHeartbeat([], '1.0.0', '192.168.1.187');

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27021, 27023));
        self::assertSame('192.168.1.187', $spec->getHost());
        self::assertSame('node_ip', $spec->getExtra()['resolved_host_source']);
    }

    public function testThrowsWhenBindAndNodeIpAreMissingInIsolatedNetwork(): void
    {
        $instance = $this->createInstance('cs2', 730, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->setSetupVars([
            'GAME_PORT' => '27015',
            'NETWORK_MODE' => 'isolated',
        ]);
        $instance->getNode()->setMetadata([]);
        $instance->getNode()->recordHeartbeat([], '1.0.0', '127.0.0.1');

        $this->expectException(InvalidInstanceQueryConfiguration::class);
        $this->expectExceptionMessage('Query host is missing');

        (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27015));
    }

    public function testPrefersSetupVarPublicIpWhenHeartbeatIpIsLoopbackAndMetadataMissing(): void
    {
        $instance = $this->createInstance('l4d2', 550, [
            ['name' => 'game', 'protocol' => 'udp'],
            ['name' => 'query', 'protocol' => 'udp'],
        ]);
        $instance->setSetupVars([
            'PUBLIC_IP' => '198.51.100.24',
            'GAME_PORT' => '27015',
            'QUERY_PORT' => '27016',
        ]);
        $instance->getNode()->setMetadata([]);
        $instance->getNode()->recordHeartbeat([], '1.0.0', '127.0.0.1');

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27016));

        self::assertSame('198.51.100.24', $spec->getHost());
        self::assertSame(27015, $spec->getPort());
    }

    public function testPrefersServiceBaseUrlIpv4HostWhenOtherCandidatesAreLoopback(): void
    {
        $instance = $this->createInstance('l4d2', 550, [
            ['name' => 'game', 'protocol' => 'udp'],
            ['name' => 'query', 'protocol' => 'udp'],
        ]);
        $instance->getNode()->setMetadata([]);
        $instance->getNode()->setServiceBaseUrl('https://198.51.100.13:7456');
        $instance->getNode()->recordHeartbeat([], '1.0.0', '127.0.0.1');

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27016));

        self::assertSame('198.51.100.13', $spec->getHost());
        self::assertSame(27015, $spec->getPort());
    }


    public function testSkipsIpv6AddressAndUsesHostnameCandidate(): void
    {
        $instance = $this->createInstance('l4d2', 550, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->getNode()->setMetadata([
            'hostname' => 'ipv6-only.example.test',
            'public_ip' => '2a01:4f8:10a:3daf::2',
        ]);
        $instance->getNode()->setServiceBaseUrl(null);
        $instance->getNode()->recordHeartbeat([], '1.0.0', '2a01:4f8:10a:3daf::2');
        $instance->setSetupVars([
            'GAME_PORT' => '27015',
            'NETWORK_MODE' => 'isolated',
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, null);

        self::assertSame('ipv6-only.example.test', $spec->getHost());
        self::assertSame('node_ip', $spec->getExtra()['resolved_host_source']);
    }


    public function testRejectsIpv6OnlyCandidatesInIsolatedNetwork(): void
    {
        $instance = $this->createInstance('l4d2', 550, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->getNode()->setMetadata([
            'public_ip' => '2a01:4f8:10a:3daf::2',
        ]);
        $instance->getNode()->setServiceBaseUrl(null);
        $instance->getNode()->recordHeartbeat([], '1.0.0', '2a01:4f8:10a:3daf::2');
        $instance->setSetupVars([
            'GAME_PORT' => '27015',
            'NETWORK_MODE' => 'isolated',
        ]);

        $this->expectException(InvalidInstanceQueryConfiguration::class);
        $this->expectExceptionMessage('Query host is missing');

        (new InstanceQueryResolver())->resolve($instance, null);
    }

    public function testInvalidPortThrowsException(): void
    {
        $instance = $this->createInstance('cs2', 730, [
            ['name' => 'game', 'protocol' => 'udp'],
            ['name' => 'query', 'protocol' => 'udp'],
        ]);
        $instance->setSetupVars(['QUERY_PORT' => '99999']);

        $this->expectException(InvalidInstanceQueryConfiguration::class);
        (new InstanceQueryResolver())->resolve($instance, null);
    }

    public function testResolvesLegacyStringQueryTypeAlias(): void
    {
        $instance = $this->createInstance('cs2', 730, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->getTemplate()->setRequirements([
            'query' => 'source',
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27015));

        self::assertTrue($spec->isSupported());
        self::assertSame('steam_a2s', $spec->getType());
    }

    public function testResolvesSource1AliasToSteamA2s(): void
    {
        $instance = $this->createInstance('css', 240, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->getTemplate()->setRequirements([
            'query' => [
                'type' => 'source1',
            ],
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27015));

        self::assertTrue($spec->isSupported());
        self::assertSame('steam_a2s', $spec->getType());
    }

    public function testDisablesQueryWhenLegacyFlagIsFalse(): void
    {
        $instance = $this->createInstance('cs2', 730, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->getTemplate()->setRequirements([
            'query' => false,
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27015));

        self::assertFalse($spec->isSupported());
        self::assertNull($spec->getType());
    }


    public function testResolvesLegacyArrayEngineAlias(): void
    {
        $instance = $this->createInstance('cs2', 730, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->getTemplate()->setRequirements([
            'query' => [
                'engine' => 'source-engine',
            ],
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27015));

        self::assertTrue($spec->isSupported());
        self::assertSame('steam_a2s', $spec->getType());
    }

    public function testDisablesQueryWhenLegacyEnabledFlagIsFalse(): void
    {
        $instance = $this->createInstance('cs2', 730, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->getTemplate()->setRequirements([
            'query' => [
                'type' => 'steam_a2s',
                'enabled' => false,
            ],
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27015));

        self::assertFalse($spec->isSupported());
        self::assertNull($spec->getType());
    }

    public function testSteamA2sWithoutDedicatedQueryPortPrefersGamePortOverLegacyQueryPort(): void
    {
        $instance = $this->createInstance('cs2', 730, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->setSetupVars([
            'GAME_PORT' => '27015',
            'QUERY_PORT' => '27016',
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27015));

        self::assertTrue($spec->isSupported());
        self::assertSame('steam_a2s', $spec->getType());
        self::assertSame(27016, $spec->getPort());
    }

    public function testSteamA2sWithoutDedicatedQueryPortDefaultsToGamePortForSource1Templates(): void
    {
        $instance = $this->createInstance('css', 240, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->setSetupVars([
            'GAME_PORT' => '27015',
            'QUERY_PORT' => '27016',
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27015));

        self::assertTrue($spec->isSupported());
        self::assertSame('steam_a2s', $spec->getType());
        self::assertSame(27015, $spec->getPort());
    }

    public function testSteamA2sWithoutDedicatedQueryPortUsesPlusOneWhenBehaviorRequestsIt(): void
    {
        $instance = $this->createInstance('css', 240, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->setSetupVars([
            'GAME_PORT' => '27015',
            'QUERY_PORT' => '27016',
        ]);
        $instance->getTemplate()->setRequirements([
            'query' => [
                'type' => 'steam_a2s',
                'query_port_behavior' => 'PLUS_ONE',
            ],
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27015));

        self::assertSame(27016, $spec->getPort());
    }

    public function testSteamA2sWithoutDedicatedQueryPortUsesExplicitQueryPortWhenBehaviorRequestsIt(): void
    {
        $instance = $this->createInstance('css', 240, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->setSetupVars([
            'GAME_PORT' => '27015',
            'QUERY_PORT' => '27018',
        ]);
        $instance->getTemplate()->setRequirements([
            'query' => [
                'type' => 'steam_a2s',
                'query_port_behavior' => 'explicit',
            ],
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27015));

        self::assertSame(27018, $spec->getPort());
    }


    public function testTemplateDefaultBehaviorsKeepSource1OnGamePortAndCs2OnQueryPort(): void
    {
        $source1 = $this->createInstance('l4d2', 550, [
            ['name' => 'game', 'protocol' => 'udp'],
            ['name' => 'query', 'protocol' => 'udp'],
        ]);
        $source1->getTemplate()->setRequirements([
            'query' => [
                'type' => 'steam_a2s',
                'query_port_behavior' => 'same_as_game_port',
            ],
        ]);
        $source1Spec = (new InstanceQueryResolver())->resolve($source1, $this->createPortBlock($source1, 27015, 27016));

        self::assertSame(27015, $source1Spec->getPort());

        $source2 = $this->createInstance('cs2', 730, [
            ['name' => 'game', 'protocol' => 'udp'],
            ['name' => 'query', 'protocol' => 'udp'],
        ]);
        $source2->getTemplate()->setRequirements([
            'query' => [
                'type' => 'steam_a2s',
                'query_port_behavior' => 'explicit',
            ],
        ]);
        $source2Spec = (new InstanceQueryResolver())->resolve($source2, $this->createPortBlock($source2, 27015, 27016));

        self::assertSame(27016, $source2Spec->getPort());
    }

    public function testSteamA2sUsesSvQueryPortWhenProvidedInSetupVars(): void
    {
        $instance = $this->createInstance('l4d2', 550, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->setSetupVars([
            'GAME_PORT' => '27015',
            'SV_QUERYPORT' => '27020',
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, null);

        self::assertSame(27020, $spec->getPort());
    }

    public function testSteamA2sWithDedicatedQueryPortDefaultsToGamePortForSource1(): void
    {
        $instance = $this->createInstance('csgo_legacy', 740, [
            ['name' => 'game', 'protocol' => 'udp'],
            ['name' => 'query', 'protocol' => 'udp'],
        ]);
        $instance->setSetupVars([
            'GAME_PORT' => '27015',
            'QUERY_PORT' => '27016',
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27016));

        self::assertTrue($spec->isSupported());
        self::assertSame('steam_a2s', $spec->getType());
        self::assertSame(27015, $spec->getPort());
    }



    public function testSteamA2sWithDedicatedQueryPortCanUseExplicitBehavior(): void
    {
        $instance = $this->createInstance('csgo_legacy', 740, [
            ['name' => 'game', 'protocol' => 'udp'],
            ['name' => 'query', 'protocol' => 'udp'],
        ]);
        $instance->setSetupVars([
            'GAME_PORT' => '27015',
            'QUERY_PORT' => '27016',
        ]);
        $instance->getTemplate()->setRequirements([
            'query' => [
                'type' => 'steam_a2s',
                'query_port_behavior' => 'explicit',
            ],
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, $this->createPortBlock($instance, 27015, 27016));

        self::assertSame(27016, $spec->getPort());
    }

    public function testSteamA2sFallsBackToLegacyPortSetupVar(): void
    {
        $instance = $this->createInstance('l4d2', 550, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->setSetupVars([
            'PORT' => '27015',
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, null);

        self::assertTrue($spec->isSupported());
        self::assertSame('steam_a2s', $spec->getType());
        self::assertSame(27015, $spec->getPort());
    }

    public function testMinecraftFallsBackToLegacyPortSetupVar(): void
    {
        $instance = $this->createInstance('minecraft_vanilla_all', null, [
            ['name' => 'game', 'protocol' => 'tcp'],
        ]);
        $instance->setSetupVars([
            'PORT' => '25565',
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, null);

        self::assertTrue($spec->isSupported());
        self::assertSame('minecraft_java', $spec->getType());
        self::assertSame(25565, $spec->getPort());
    }


    public function testMissingHostSourcesThrowsDetailedInvalidInstanceHostMessage(): void
    {
        $instance = $this->createInstance('l4d2', 550, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->getNode()->setMetadata([]);
        $instance->getNode()->recordHeartbeat([], '1.0.0', '127.0.0.1');
        $instance->setSetupVars([
            'GAME_PORT' => '27015',
            'NETWORK_MODE' => 'isolated',
        ]);

        $this->expectException(InvalidInstanceQueryConfiguration::class);
        $this->expectExceptionMessage('Query host is missing for instance');
        (new InstanceQueryResolver())->resolve($instance, null);
    }

    public function testHostNetworkModeFallsBackToLoopbackOnlyInHostMode(): void
    {
        $instance = $this->createInstance('l4d2', 550, [
            ['name' => 'game', 'protocol' => 'udp'],
        ]);
        $instance->getNode()->setMetadata([]);
        $instance->getNode()->recordHeartbeat([], '1.0.0', '127.0.0.1');
        $instance->setSetupVars([
            'GAME_PORT' => '27015',
            'NETWORK_MODE' => 'host',
        ]);

        $spec = (new InstanceQueryResolver())->resolve($instance, null);

        self::assertSame('127.0.0.1', $spec->getHost());
        self::assertSame('loopback', $spec->getExtra()['resolved_host_source']);
        self::assertSame('host', $spec->getExtra()['network_mode']);
    }

    private function createInstance(string $gameKey, ?int $steamAppId, array $requiredPorts): Instance
    {
        $customer = new User('customer@example.com', UserType::Customer);
        $agent = new Agent('node-1', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c'], 'Node');
        $agent->recordHeartbeat([], '1.0.0', '203.0.113.9');
        $template = new Template(
            $gameKey,
            'Template',
            null,
            $steamAppId,
            null,
            $requiredPorts,
            '',
            [],
            [],
            [],
            [],
            '',
            '',
            [],
            [],
        );

        return new Instance($customer, $template, $agent, 100, 1024, 1024, null, InstanceStatus::Running, InstanceUpdatePolicy::Manual);
    }

    private function createPortBlock(Instance $instance, int $start, int $end): PortBlock
    {
        $pool = new PortPool($instance->getNode(), 'pool', 'GAME_UDP', $start, $end);
        $block = new PortBlock($pool, $instance->getCustomer(), $start, $end);
        $block->assignInstance($instance);

        return $block;
    }
}
