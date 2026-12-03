<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\InstanceFilesystemResolver;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\JobResultStatus;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\ArkSharedConfiguration;
use App\Module\Gameserver\Application\Configuration\GameSetupProfiles;
use App\Module\Gameserver\Application\Configuration\SourceServerSetup;
use App\Module\Gameserver\Application\Configuration\ValheimServerSetup;
use App\Module\Gameserver\Application\GameServerPathResolver;
use App\Module\Gameserver\Application\InstanceQueryService;
use App\Module\Gameserver\Application\Query\A2sQueryAdapter;
use App\Module\Gameserver\Application\Query\HttpQueryAdapter;
use App\Module\Gameserver\Application\Query\InstanceQueryResolver;
use App\Module\Gameserver\Application\Query\NoneQueryAdapter;
use App\Module\Gameserver\Application\Query\QueryResultNormalizer;
use App\Module\Gameserver\Application\Query\QuerySmokeService;
use App\Module\Gameserver\Application\Query\RconQueryAdapter;
use App\Module\Gameserver\Application\Query\TemplateEngineFamilyResolver;
use App\Module\Gameserver\Application\SatisfactoryPorts;
use App\Module\Gameserver\Application\Status\StatusBatchUpdater;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use App\Module\Ports\Infrastructure\Repository\PortBlockRepositoryInterface;
use App\Repository\InstanceRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class InstanceQueryServiceContractTest extends TestCase
{
    public function testQueuePayloadContainsCompatibilityAndDedicatedPortFields(): void
    {
        $service = (string) file_get_contents(__DIR__.'/../../src/Module/Gameserver/Application/InstanceQueryService.php');

        self::assertStringContainsString("'host' => \$context->getHost()", $service);
        self::assertStringContainsString("'ip' => \$context->getHost()", $service);
        self::assertStringContainsString("'port' => \$context->getGamePort()", $service);
        self::assertStringContainsString("'game_port' => \$context->getGamePort()", $service);
        self::assertStringContainsString("'query_port' => \$context->getQueryPort()", $service);
        self::assertStringContainsString("'fallback_query_ports' => \$fallbackPorts", $service);
    }

    public function testServiceResolvesGamePortIndependentlyFromQueryPort(): void
    {
        $service = (string) file_get_contents(__DIR__.'/../../src/Module/Gameserver/Application/InstanceQueryService.php');

        self::assertStringContainsString('resolveGamePort($instance, $portBlock, $queryPort)', $service);
        self::assertStringNotContainsString('$gamePort = $queryPort;', $service);
        self::assertStringContainsString('$setupVars[\'GAME_PORT\']', $service);
        self::assertStringContainsString("['PORT', 'SERVER_PORT']", $service);
    }

    public function testLegacyPortFallbackIsCheckedBeforeAssignedPort(): void
    {
        $service = (string) file_get_contents(__DIR__.'/../../src/Module/Gameserver/Application/InstanceQueryService.php');

        $legacyPos = strpos($service, "foreach (['PORT', 'SERVER_PORT'] as \$setupPortKey)");
        $assignedPos = strpos($service, 'if ($instance->getAssignedPort() !== null)');

        self::assertNotFalse($legacyPos);
        self::assertNotFalse($assignedPos);
        self::assertLessThan($assignedPos, $legacyPos);
    }

    public function testQueuedRefreshKeepsThePreviousStatusAndMeasurement(): void
    {
        $instance = $this->createInstance();
        $measuredAt = new \DateTimeImmutable('-30 seconds');
        $instance->setQueryCheckedAt($measuredAt);
        $instance->setQueryStatusCache(['status' => 'running', 'players' => 4, 'message' => 'Last measured detail']);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $persisted = [];
        $entityManager->expects(self::exactly(2))->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });
        $entityManager->expects(self::once())->method('flush');
        $service = $this->createService($entityManager);

        $snapshot = $service->getSnapshot($instance, null, true);

        self::assertInstanceOf(Job::class, $persisted[0]);
        self::assertSame('instance.query.check', $persisted[0]->getType());
        self::assertTrue($persisted[0]->getPayload()['runtime_status_check']);
        self::assertSame('/srv/games/cs2-instance', $persisted[0]->getPayload()['instance_dir']);
        self::assertSame('game/csgo/cfg/server.cfg', $persisted[0]->getPayload()['source_config_path']);
        self::assertSame($instance, $persisted[1]);
        self::assertSame('running', $snapshot['status']);
        self::assertSame('online', $snapshot['display_status']);
        self::assertSame(4, $snapshot['players']);
        self::assertSame('Last measured detail', $snapshot['error']);
        self::assertSame($measuredAt->format(DATE_ATOM), $snapshot['checked_at']);
        self::assertNotNull($snapshot['queued_at']);
        self::assertSame('running', $instance->getQueryStatusCache()['status']);
        self::assertSame($snapshot, $service->getSnapshot($instance, null, true));
    }

    public function testStockLinuxHl2dmQueriesOnlyTheReservedGamePort(): void
    {
        $instance = $this->createInstance();
        $template = $instance->getTemplate();
        $template->setGameKey('hl2dm');
        $template->setSteamAppId(232370);
        $template->setSupportedOs(['linux']);
        $template->setStartParams(SourceServerSetup::HL2DM_LINUX_START);
        $template->setRequiredPorts([
            ['name' => 'game', 'protocol' => 'udp'],
            ['name' => 'query', 'protocol' => 'udp'],
            ['name' => 'rcon', 'protocol' => 'tcp'],
        ]);
        $template->setRequirements(['query' => ['port' => 27762, 'query_port_behavior' => 'explicit']]);
        $instance->setSetupVars(['GAME_PORT' => '27015', 'SV_QUERYPORT' => '27016']);
        $pool = new PortPool($instance->getNode(), 'pool', 'GAME_UDP', 27761, 27763);
        $block = new PortBlock($pool, $instance->getCustomer(), 27761, 27763);
        $block->assignInstance($instance);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $job = null;
        $entityManager->expects(self::exactly(2))->method('persist')->willReturnCallback(static function (object $entity) use (&$job): void {
            if ($entity instanceof Job) {
                $job = $entity;
            }
        });
        $service = $this->createService($entityManager);
        self::assertSame('required_game_port', $service->resolveQuerySpec($instance, $block)->getExtra()['resolved_port_source']);
        $service->getSnapshot($instance, $block, true);

        self::assertInstanceOf(Job::class, $job);
        self::assertSame('27761', $job->getPayload()['game_port']);
        self::assertSame('27761', $job->getPayload()['query_port']);
        self::assertSame([], $job->getPayload()['fallback_query_ports']);
    }

    public function testStockDedicatedArkQueuesItsReservedGameAndQueryPorts(): void
    {
        $instance = $this->createInstance();
        $instance->setStorageMode(GameserverStorageMode::Dedicated);
        $template = $instance->getTemplate();
        $template->setGameKey('ark');
        $template->setSteamAppId(376030);
        $template->setSupportedOs(['linux']);
        $template->setStartParams(ArkSharedConfiguration::NATIVE_START);
        $template->setRequiredPorts([
            ['name' => 'game', 'protocol' => 'udp'],
            ['name' => 'query', 'protocol' => 'udp'],
            ['name' => 'rcon', 'protocol' => 'tcp'],
        ]);
        $instance->setSetupVars(['GAME_PORT' => '7779', 'SV_QUERYPORT' => '27015']);
        $pool = new PortPool($instance->getNode(), 'pool', 'GAME_UDP', 7777, 7779);
        $block = new PortBlock($pool, $instance->getCustomer(), 7777, 7779);
        $block->assignInstance($instance);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $job = null;
        $entityManager->expects(self::exactly(2))->method('persist')->willReturnCallback(static function (object $entity) use (&$job): void {
            if ($entity instanceof Job) {
                $job = $entity;
            }
        });
        $this->createService($entityManager)->getSnapshot($instance, $block, true);

        self::assertInstanceOf(Job::class, $job);
        self::assertSame('7777', $job->getPayload()['game_port']);
        self::assertSame('7778', $job->getPayload()['query_port']);
        self::assertSame([], $job->getPayload()['fallback_query_ports']);
    }

    #[TestWith(['valheim', 896660, ValheimServerSetup::STOCK_LINUX_START, 27660])]
    #[TestWith(['palworld', 2394010, GameSetupProfiles::PALWORLD_START, 27680])]
    public function testStockLinuxValheimAndPalworldQueryOnlyTheirBookedGameAndQueryPorts(string $gameKey, int $appId, string $start, int $gamePort): void
    {
        $instance = $this->createInstance();
        $template = $instance->getTemplate();
        $template->setGameKey($gameKey);
        $template->setSteamAppId($appId);
        $template->setSupportedOs(['linux']);
        $template->setStartParams($start);
        $template->setRequiredPorts([['name' => 'game', 'protocol' => 'udp'], ['name' => 'query', 'protocol' => 'udp']]);
        $instance->setSetupVars(['GAME_PORT' => '2456', 'QUERY_PORT' => '2457', 'PORT' => '29000']);
        $instance->setAssignedPort(2456);
        $pool = new PortPool($instance->getNode(), 'pool', 'GAME_UDP', $gamePort, $gamePort + 4);
        $block = new PortBlock($pool, $instance->getCustomer(), $gamePort, $gamePort + 4);
        $block->assignInstance($instance);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $job = null;
        $entityManager->expects(self::exactly(2))->method('persist')->willReturnCallback(static function (object $entity) use (&$job): void {
            if ($entity instanceof Job) {
                $job = $entity;
            }
        });
        $this->createService($entityManager)->getSnapshot($instance, $block, true);

        self::assertInstanceOf(Job::class, $job);
        self::assertSame('steam_a2s', $job->getPayload()['query_type']);
        self::assertSame((string) $gamePort, $job->getPayload()['game_port']);
        self::assertSame((string) ($gamePort + 1), $job->getPayload()['query_port']);
        self::assertSame([$gamePort], $job->getPayload()['fallback_query_ports']);
    }

    public function testSatisfactoryQueuesTheNativeProbeAndReportsOnlyConfirmedValues(): void
    {
        $instance = $this->createInstance();
        $template = $instance->getTemplate();
        $template->setGameKey('satisfactory');
        $template->setSteamAppId(1690800);
        $template->setStartParams('{{INSTANCE_DIR}}/FactoryServer.sh -log -unattended');
        $template->setRequiredPorts([['name' => 'game', 'protocol' => 'udp'], ['name' => 'query', 'protocol' => 'udp']]);
        $instance->getNode()->setMetadata([SatisfactoryPorts::QUERY_CAPABILITY => true]);
        $instance->setSetupVars(['GAME_PORT' => '7777', 'QUERY_PORT' => '15777']);
        $pool = new PortPool($instance->getNode(), 'pool', 'GAME_UDP', 27620, 27621);
        $block = new PortBlock($pool, $instance->getCustomer(), 27620, 27621);
        $block->assignInstance($instance);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $job = null;
        $entityManager->expects(self::exactly(2))->method('persist')->willReturnCallback(static function (object $entity) use (&$job): void {
            if ($entity instanceof Job) {
                $job = $entity;
            }
        });
        $this->createService($entityManager)->getSnapshot($instance, $block, true);

        self::assertInstanceOf(Job::class, $job);
        self::assertSame(SatisfactoryPorts::QUERY_TYPE, $job->getPayload()['query_type']);
        self::assertSame('27620', $job->getPayload()['query_port']);
        self::assertSame('27620', $job->getPayload()['game_port']);
        self::assertSame([], $job->getPayload()['fallback_query_ports']);

        $result = QueryResultNormalizer::fromAgentOutput(['status' => 'online', 'version' => '523335'], SatisfactoryPorts::QUERY_TYPE, JobResultStatus::Succeeded);
        self::assertTrue($result['online']);
        self::assertTrue($result['capabilities']['version']);
        self::assertFalse($result['capabilities']['players']);
        self::assertSame('523335', $result['reported']['version']);
        self::assertNull($result['reported']['players']);
        self::assertNull($result['reported']['max_players']);
    }

    public function testLegacyQueuedStatusRecoversTheLastMeasurementWhenAvailable(): void
    {
        $instance = $this->createInstance();
        $instance->setQueryCheckedAt(new \DateTimeImmutable('-30 seconds'));
        $instance->setQueryStatusCache([
            'status' => 'queued',
            'message' => 'Primary query port unreachable, retrying with fallback port.',
            'result' => ['online' => false, 'error' => 'Last measured error'],
            'queued_at' => (new \DateTimeImmutable())->format(DATE_ATOM),
        ]);
        $service = $this->createService($this->createStub(EntityManagerInterface::class));

        $snapshot = $service->getSnapshot($instance, null, true);

        self::assertSame('offline', $snapshot['status']);
        self::assertSame('Last measured error', $snapshot['error']);

        $instance->setQueryStatusCache(['status' => 'queued']);
        self::assertSame('unknown', $service->getSnapshot($instance, null)['status']);
    }

    public function testDisplayKeepsNetworkAndProcessMeasurementsSeparate(): void
    {
        $instance = $this->createInstance();
        $instance->setQueryStatusCache(['status' => 'running']);
        $service = $this->createService($this->createStub(EntityManagerInterface::class));
        self::assertNull($service->getSnapshot($instance, null)['display_status']);

        $instance->setQueryCheckedAt(new \DateTimeImmutable());
        foreach (['running' => 'unreachable', 'starting' => null, 'lan' => 'lan', 'crashed' => 'crashed'] as $runtimeStatus => $expected) {
            $instance->setQueryStatusCache(['status' => 'offline', 'runtime_status' => $runtimeStatus]);
            $snapshot = $service->getSnapshot($instance, null);

            self::assertSame($runtimeStatus, $snapshot['runtime_status']);
            self::assertSame($expected, $snapshot['display_status']);
            self::assertFalse($snapshot['result']['online']);
        }
    }

    public function testFreshNetworkObservationDoesNotRefreshAnOldProcessState(): void
    {
        $instance = $this->createInstance();
        $checkedAt = new \DateTimeImmutable();
        $instance->setQueryCheckedAt($checkedAt);
        $instance->setQueryStatusCache([
            'status' => 'offline',
            'runtime_status' => 'running',
            'runtime_checked_at' => $checkedAt->modify('-2 minutes')->format(DATE_ATOM),
        ]);

        $snapshot = $this->createService($this->createStub(EntityManagerInterface::class))->getSnapshot($instance, null);

        self::assertNull($snapshot['runtime_status']);
        self::assertSame('offline', $snapshot['display_status']);
    }

    public function testLinuxGamesWithoutGameQueriesCanStillReportTheirProcessState(): void
    {
        $instance = $this->createInstance();
        $instance->getTemplate()->setRequirements(['query' => false]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $job = null;
        $entityManager->expects(self::exactly(2))->method('persist')->willReturnCallback(static function (object $entity) use (&$job): void {
            if ($entity instanceof Job) {
                $job = $entity;
            }
        });
        $service = $this->createService($entityManager);

        $queuedSnapshot = $service->getSnapshot($instance, null, true);

        self::assertInstanceOf(Job::class, $job);
        self::assertSame('none', $job->getPayload()['query_type']);
        self::assertTrue($job->getPayload()['runtime_status_check']);
        self::assertFalse($queuedSnapshot['available']);
        self::assertNull($queuedSnapshot['display_status']);

        $checkedAt = new \DateTimeImmutable();
        $instance->setQueryCheckedAt($checkedAt);
        $instance->setQueryStatusCache([
            'status' => 'running',
            'players' => 7,
            'max_players' => 30,
            'runtime_status' => 'running',
            'runtime_checked_at' => $checkedAt->format(DATE_ATOM),
            'result' => ['online' => true],
        ]);
        $measuredSnapshot = $service->getSnapshot($instance, null, true);
        self::assertFalse($measuredSnapshot['available']);
        self::assertSame('unknown', $measuredSnapshot['status']);
        self::assertNull($measuredSnapshot['display_status']);
        self::assertNull($measuredSnapshot['result']['online']);
        self::assertNull($measuredSnapshot['players']);
        self::assertSame('running', $measuredSnapshot['runtime_status']);
    }

    public function testRuntimeOnlyQueryDoesNotDispatchToOlderAgents(): void
    {
        $instance = $this->createInstance();
        $instance->getTemplate()->setRequirements(['query' => ['type' => 'none']]);
        $instance->getNode()->recordHeartbeat([], 'old-agent', '203.0.113.9');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');

        $snapshot = $this->createService($entityManager)->getSnapshot($instance, null, true);

        self::assertFalse($snapshot['available']);
        self::assertNull($snapshot['display_status']);
        self::assertNull($snapshot['queued_at']);
    }

    #[TestWith([false, null, null, 'QUERY_UNSUPPORTED'])]
    #[TestWith([true, null, null, 'QUERY_PENDING'])]
    #[TestWith([true, '-1 minute', true, 'QUERY_PENDING'])]
    #[TestWith([true, 'now', null, 'QUERY_NO_RESULT'])]
    #[TestWith([true, 'now', false, 'INSTANCE_OFFLINE'])]
    #[TestWith([true, 'now', true, null])]
    public function testQuerySmokeNeedsAnActualFreshGameResponse(bool $supported, ?string $measurement, ?bool $online, ?string $failure): void
    {
        $instance = $this->createInstance();
        $instance->getTemplate()->setRequirements($supported ? [] : ['query' => false]);
        if ($measurement !== null) {
            $checkedAt = new \DateTimeImmutable($measurement);
            $instance->setQueryCheckedAt($checkedAt);
            $instance->setQueryStatusCache([
                'runtime_status' => 'running',
                'runtime_checked_at' => $checkedAt->format(DATE_ATOM),
                'result' => ['online' => $online],
            ]);
        }
        $smoke = new QuerySmokeService(
            $this->createService($this->createStub(EntityManagerInterface::class)),
            $this->createStub(PortBlockRepositoryInterface::class),
            new TemplateEngineFamilyResolver(),
        );

        $result = $smoke->run($instance, false);

        self::assertSame($failure === null, $result['ok']);
        self::assertSame($failure, $result['error_code']);
    }

    public function testNewerReachabilityMeasurementReplacesAnOldCrash(): void
    {
        $instance = $this->createInstance();
        new \ReflectionProperty($instance, 'id')->setValue($instance, 1);
        $crashedAt = new \DateTimeImmutable('-30 seconds');
        $instance->setQueryCheckedAt($crashedAt);
        $instance->setQueryStatusCache([
            'status' => 'offline',
            'runtime_status' => 'crashed',
            'runtime_checked_at' => $crashedAt->format(DATE_ATOM),
            'result' => ['online' => false],
        ]);
        $repository = $this->createStub(InstanceRepositoryInterface::class);
        $repository->method('findBy')->willReturn([$instance]);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $updater = new StatusBatchUpdater($repository, $entityManager);
        $service = $this->createService($entityManager);
        $result = ['server_id' => 1, 'status' => 'online', 'reachable' => true, 'players_online' => 0];

        self::assertSame(0, $updater->apply([$result + ['observed_at' => $crashedAt->modify('-1 second')->format(DATE_ATOM)]]));
        self::assertSame('crashed', $service->getSnapshot($instance, null)['display_status']);

        self::assertSame(1, $updater->apply([$result]));
        $snapshot = $service->getSnapshot($instance, null, true);
        self::assertSame('online', $snapshot['display_status']);
        self::assertTrue($snapshot['result']['online']);
        self::assertSame(0, $snapshot['players']);
        self::assertNull($snapshot['runtime_status']);
        self::assertNotNull($snapshot['queued_at']);
    }

    #[DataProvider('customSourceLaunchSettings')]
    public function testCustomSourceLaunchSettingsSuppressConfigInference(string $argument): void
    {
        $instance = $this->createInstance();
        $instance->getTemplate()->setStartParams('./game/cs2.sh -dedicated +exec server.cfg '.$argument);
        $instance->setStatus(InstanceStatus::Error);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $job = null;
        $entityManager->expects(self::exactly(2))->method('persist')->willReturnCallback(static function (object $entity) use (&$job): void {
            if ($entity instanceof Job) {
                $job = $entity;
            }
        });

        $this->createService($entityManager)->getSnapshot($instance, null, true);

        self::assertInstanceOf(Job::class, $job);
        self::assertTrue($job->getPayload()['runtime_status_check']);
        self::assertArrayNotHasKey('source_config_path', $job->getPayload());
        self::assertArrayNotHasKey('instance_dir', $job->getPayload());
    }

    /** @return iterable<string, array{string}> */
    public static function customSourceLaunchSettings(): iterable
    {
        yield 'direct override' => ['+sv_lan 0'];
        yield 'second launch config' => ['+exec "custom.cfg"'];
        yield 'optional second launch config' => ['+execifexists custom.cfg'];
        yield 'alternate native config' => ['+servercfgfile custom.cfg'];
    }

    private function createInstance(): Instance
    {
        $agent = new Agent('node-1', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c'], 'Node');
        $agent->recordHeartbeat([], '1.0.0', '203.0.113.9', [], ['gameserver_runtime_status' => true]);
        $template = new Template('cs2', 'Counter-Strike 2', null, 730, null, [], './game/cs2.sh -dedicated', [], [['path' => 'game/csgo/cfg/server.cfg']], [], [], '', '', [], []);
        $instance = new Instance(new User('customer@example.com', UserType::Customer), $template, $agent, 100, 1024, 1024, null, InstanceStatus::Running);
        $instance->setSetupVars(['GAME_PORT' => '27015', 'QUERY_PORT' => '27016']);
        $instance->setInstallPath('/srv/games/cs2-instance');

        return $instance;
    }

    private function createService(EntityManagerInterface $entityManager): InstanceQueryService
    {
        return new InstanceQueryService(
            $entityManager,
            $this->createStub(AuditLoggerInterface::class),
            new HttpQueryAdapter($this->createStub(HttpClientInterface::class)),
            new A2sQueryAdapter(),
            new RconQueryAdapter(),
            new NoneQueryAdapter(),
            new InstanceQueryResolver(),
            new GameServerPathResolver(new InstanceFilesystemResolver($this->createStub(AppSettingsServiceInterface::class)), new NullLogger()),
        );
    }
}
