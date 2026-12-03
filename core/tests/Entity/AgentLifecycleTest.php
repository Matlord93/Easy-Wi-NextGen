<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Module\Core\Domain\Entity\Agent;
use PHPUnit\Framework\TestCase;

final class AgentLifecycleTest extends TestCase
{
    public function testLifecycleStateMachineTransitions(): void
    {
        $agent = new Agent('agent-lifecycle', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c'], 'Lifecycle');

        self::assertSame(Agent::STATUS_REGISTERED, $agent->resolveLifecycleStatus());

        $agent->recordHeartbeat([], '1.0.0', '127.0.0.1');
        self::assertSame(Agent::STATUS_ACTIVE, $agent->resolveLifecycleStatus(new \DateTimeImmutable()));

        $offlineAt = (new \DateTimeImmutable())->modify('+10 minutes');
        self::assertSame(Agent::STATUS_OFFLINE, $agent->resolveLifecycleStatus($offlineAt));

        $agent->markDecommissioned();
        self::assertSame(Agent::STATUS_DECOMMISSIONED, $agent->resolveLifecycleStatus());
    }

    public function testHeartbeatDoesNotReactivateDecommissionedAgent(): void
    {
        $agent = new Agent('agent-decom', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c'], 'Lifecycle');
        $agent->markDecommissioned();

        $agent->recordHeartbeat(['cpu' => 12], '2.0.0', '10.0.0.2');

        self::assertSame(Agent::STATUS_DECOMMISSIONED, $agent->getStatus());
        self::assertNull($agent->getLastHeartbeatAt());
        self::assertNull($agent->getLastHeartbeatVersion());
    }

    public function testHeartbeatDoesNotAssignAgentReportedRoles(): void
    {
        $agent = new Agent('agent-roles-empty', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c'], 'Roles');

        $agent->recordHeartbeat(['cpu' => 12], '2.0.0', '10.0.0.2', ['TS3']);

        self::assertSame([], $agent->getRoles());
    }

    public function testHeartbeatDoesNotOverwritePanelManagedRoles(): void
    {
        $agent = new Agent('agent-roles-managed', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c'], 'Roles');
        $agent->setRoles(['Game']);

        $agent->recordHeartbeat(['cpu' => 12], '2.0.0', '10.0.0.2', ['TS3']);

        self::assertSame(['Game'], $agent->getRoles());
    }

    public function testHeartbeatPreservesDiskMeasurementsAndPanelSettings(): void
    {
        $agent = new Agent('disk-metadata', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c']);
        $protection = new \App\Module\Core\Application\NodeDiskProtectionService();
        $agent->setMetadata(['instance_base_dirs' => ['/srv/games'], 'mail_host' => 'mail.example.test', 'core_access_mode' => 'public', 'hostname' => 'old', 'php_versions' => ['8.4']]);
        $measuredAt = new \DateTimeImmutable('-1 minute');
        $protection->updateDiskStat($agent, 1024, 1.0, $measuredAt);

        $agent->recordHeartbeat([], '1.0', '127.0.0.1', [], [
            'hostname' => 'new', 'ts6_supported' => false,
            'disk_stat' => ['free_bytes' => 999999, 'free_percent' => 100],
            'disk_protection' => ['active' => false], 'mail_host' => 'reported.example.test',
        ]);
        self::assertSame(1024, $protection->getDiskStat($agent)['free_bytes']);
        self::assertEquals($measuredAt->format(DATE_RFC3339), $protection->getDiskStat($agent)['checked_at']->format(DATE_RFC3339));
        self::assertTrue($protection->isProtectionActive($agent, new \DateTimeImmutable()));
        self::assertSame('mail.example.test', $agent->getMetadata()['mail_host']);
        self::assertSame(['/srv/games'], $agent->getMetadata()['instance_base_dirs']);
        self::assertSame('public', $agent->getMetadata()['core_access_mode']);
        self::assertSame('new', $agent->getMetadata()['hostname']);
        self::assertArrayNotHasKey('php_versions', $agent->getMetadata());
        self::assertFalse($agent->getMetadata()['ts6_supported']);
        $agent->recordHeartbeat([], '1.0', '127.0.0.1', [], []);
        self::assertSame(1024, $protection->getDiskStat($agent)['free_bytes']);
    }

    public function testHeartbeatWithoutMetadataRevokesTheRuntimeLimitCapability(): void
    {
        $agent = new Agent('runtime-limits', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c']);
        $agent->setMetadata(['instance_base_dirs' => ['/srv/games'], 'instance_runtime_limits' => true]);
        $agent->recordHeartbeat([], 'old-agent', '127.0.0.1');
        self::assertArrayNotHasKey('instance_runtime_limits', $agent->getMetadata());
        self::assertSame(['/srv/games'], $agent->getMetadata()['instance_base_dirs']);
    }

    public function testHeartbeatClearsSatisfactoryQueryCapabilityAfterDowngrade(): void
    {
        $agent = new Agent('satisfactory-query', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c']);
        foreach ([['hostname' => 'node'], null] as $previousAgentMetadata) {
            $agent->recordHeartbeat([], 'new', null, [], ['gameserver_query_satisfactory' => true]);
            self::assertTrue($agent->getMetadata()['gameserver_query_satisfactory']);
            $agent->recordHeartbeat([], 'old', null, [], $previousAgentMetadata);
            self::assertArrayNotHasKey('gameserver_query_satisfactory', $agent->getMetadata() ?? []);
        }
    }

    public function testHeartbeatReplacesTheStandaloneArchiveCapabilities(): void
    {
        $agent = new Agent('standalone-archive', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c']);
        $capability = 'gameserver_official_archive_install';
        foreach ([['hostname' => 'node'], null] as $previousAgentMetadata) {
            $agent->recordHeartbeat([], 'new', null, [], [$capability => ['factorio', 'terraria']]);
            self::assertSame(['factorio', 'terraria'], $agent->getMetadata()[$capability]);
            $agent->recordHeartbeat([], 'old', null, [], $previousAgentMetadata);
            self::assertArrayNotHasKey($capability, $agent->getMetadata() ?? []);
        }
    }

    public function testHeartbeatUpdatesTheGameserverDepotCacheCapability(): void
    {
        $agent = new Agent('depot-cache', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c']);
        $capabilities = [
            'gameserver_depot_cache' => true,
            'gameserver_depot_source1' => true,
            'gameserver_depot_native' => true,
            'gameserver_depot_native_apps' => ['258550', '896660', '380870'],
        ];
        $agent->recordHeartbeat(['os' => 'linux'], 'native-agent', null, [], $capabilities);
        self::assertTrue($agent->getMetadata()['gameserver_depot_cache']);
        self::assertTrue($agent->getMetadata()['gameserver_depot_source1']);
        self::assertTrue($agent->getMetadata()['gameserver_depot_native']);
        self::assertSame(['258550', '896660', '380870'], $agent->getMetadata()['gameserver_depot_native_apps']);

        $agent->recordHeartbeat(['os' => 'linux'], 'native-agent', null, [], array_replace($capabilities, ['gameserver_depot_native_apps' => ['896660']]));
        self::assertSame(['896660'], $agent->getMetadata()['gameserver_depot_native_apps']);

        $agent->recordHeartbeat(['os' => 'linux'], 'previous-native-agent', null, [], ['gameserver_depot_cache' => true, 'gameserver_depot_native' => true]);
        self::assertTrue($agent->getMetadata()['gameserver_depot_native']);
        self::assertArrayNotHasKey('gameserver_depot_native_apps', $agent->getMetadata());

        $agent->recordHeartbeat(['os' => 'linux'], 'cache-agent', null, [], ['gameserver_depot_cache' => true]);
        self::assertTrue($agent->getMetadata()['gameserver_depot_cache']);
        self::assertArrayNotHasKey('gameserver_depot_source1', $agent->getMetadata());
        self::assertArrayNotHasKey('gameserver_depot_native', $agent->getMetadata());

        $agent->recordHeartbeat(['os' => 'linux'], 'native-agent', null, [], $capabilities);
        $agent->recordHeartbeat(['os' => 'linux'], 'older-agent', null, [], []);
        self::assertArrayNotHasKey('gameserver_depot_cache', $agent->getMetadata() ?? []);
        self::assertArrayNotHasKey('gameserver_depot_source1', $agent->getMetadata() ?? []);
        self::assertArrayNotHasKey('gameserver_depot_native', $agent->getMetadata() ?? []);
        self::assertArrayNotHasKey('gameserver_depot_native_apps', $agent->getMetadata() ?? []);

        $agent->recordHeartbeat(['os' => 'linux'], 'native-agent', null, [], $capabilities);
        $agent->recordHeartbeat(['os' => 'linux'], 'oldest-agent', null);
        self::assertArrayNotHasKey('gameserver_depot_cache', $agent->getMetadata() ?? []);
        self::assertArrayNotHasKey('gameserver_depot_source1', $agent->getMetadata() ?? []);
        self::assertArrayNotHasKey('gameserver_depot_native', $agent->getMetadata() ?? []);
        self::assertArrayNotHasKey('gameserver_depot_native_apps', $agent->getMetadata() ?? []);
    }

    public function testHeartbeatReplacesPreviouslyRejectedGameDepotDirectories(): void
    {
        $agent = new Agent('depot-directories', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c']);
        $key = 'gameserver_depot_non_reflink_dirs';
        foreach ([['gameserver_depot_cache' => true], null] as $previousAgentMetadata) {
            $agent->recordHeartbeat([], 'new', null, [], [$key => ['/srv/games/ordinary']]);
            self::assertSame(['/srv/games/ordinary'], $agent->getMetadata()[$key]);
            $agent->recordHeartbeat([], 'old', null, [], $previousAgentMetadata);
            self::assertArrayNotHasKey($key, $agent->getMetadata() ?? []);
        }
    }

    public function testHeartbeatCannotCreatePanelManagedDiskMeasurements(): void
    {
        $agent = new Agent('unmeasured-disk', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c']);
        $agent->recordHeartbeat([], '1.0', '127.0.0.1', [], ['disk_stat' => ['free_bytes' => 0], 'disk_protection' => ['active' => false]]);
        self::assertNull($agent->getMetadata());
    }

    public function testStorageDiagnosticsPathsAreReplacedOnEachHeartbeat(): void
    {
        $agent = new Agent('storage-diagnostics', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c']);
        $agent->setMetadata(['instance_base_dirs' => ['/srv/games']]);

        foreach ([['os' => 'linux'], null] as $previousAgentMetadata) {
            $agent->recordHeartbeat([], 'new', null, metadata: [
                'gameserver_storage_diagnostics' => true,
                'gameserver_storage_diagnostics_dirs' => ['/srv/games', '/srv/steam'],
            ]);
            self::assertTrue($agent->getMetadata()['gameserver_storage_diagnostics']);
            self::assertSame(['/srv/games', '/srv/steam'], $agent->getMetadata()['gameserver_storage_diagnostics_dirs']);
            $agent->recordHeartbeat([], 'old', null, metadata: $previousAgentMetadata);
            self::assertArrayNotHasKey('gameserver_storage_diagnostics', $agent->getMetadata());
            self::assertArrayNotHasKey('gameserver_storage_diagnostics_dirs', $agent->getMetadata());
            self::assertSame(['/srv/games'], $agent->getMetadata()['instance_base_dirs']);
        }
    }
}
