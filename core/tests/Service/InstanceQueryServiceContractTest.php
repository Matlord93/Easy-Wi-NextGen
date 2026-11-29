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
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\GameServerPathResolver;
use App\Module\Gameserver\Application\InstanceQueryService;
use App\Module\Gameserver\Application\Query\A2sQueryAdapter;
use App\Module\Gameserver\Application\Query\HttpQueryAdapter;
use App\Module\Gameserver\Application\Query\InstanceQueryResolver;
use App\Module\Gameserver\Application\Query\NoneQueryAdapter;
use App\Module\Gameserver\Application\Query\RconQueryAdapter;
use App\Module\Gameserver\Application\Status\StatusBatchUpdater;
use App\Repository\InstanceRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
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
        foreach (['running' => 'offline', 'starting' => null, 'lan' => 'lan', 'crashed' => 'crashed'] as $runtimeStatus => $expected) {
            $instance->setQueryStatusCache(['status' => 'offline', 'runtime_status' => $runtimeStatus]);
            $snapshot = $service->getSnapshot($instance, null);

            self::assertSame($runtimeStatus, $snapshot['runtime_status']);
            self::assertSame($expected, $snapshot['display_status']);
        }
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
            'status' => 'unknown',
            'runtime_status' => 'running',
            'runtime_checked_at' => $checkedAt->format(DATE_ATOM),
        ]);
        $measuredSnapshot = $service->getSnapshot($instance, null, true);
        self::assertFalse($measuredSnapshot['available']);
        self::assertSame('online', $measuredSnapshot['display_status']);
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
