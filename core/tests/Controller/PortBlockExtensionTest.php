<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Infrastructure\Client\AgentGameServerClientInterface;
use App\Module\Ports\Application\NodePortAvailability;
use App\Module\Ports\Application\PortLeaseManager;
use App\Module\Ports\Domain\Entity\PortAllocation;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use App\Module\Ports\Infrastructure\Repository\PortBlockRepositoryInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PortBlockExtensionTest extends TestCase
{
    /** @return array{PortLeaseManager, PortBlock, Instance} */
    private function fixture(string $scenario = 'success'): array
    {
        $node = new Agent('node', ['key_id' => 'key', 'nonce' => 'nonce', 'ciphertext' => 'cipher']);
        $pool = new PortPool($node, 'Pool', 'game', 1000, 1005);
        $customer = new User('customer@example.test', UserType::Customer);
        $block = new PortBlock($pool, $customer, 1000, 1001);
        $instance = $this->createStub(Instance::class);
        $block->assignInstance($instance);
        $blocks = [$block];
        if ($scenario === 'overlap') {
            $otherPool = new PortPool($node, 'Other pool', 'other', 1002, 1010);
            $blocks[] = new PortBlock($otherPool, $customer, 1003, 1004);
        }
        $repository = $this->createStub(PortBlockRepositoryInterface::class);
        $repository->method('findByNode')->willReturn($blocks);
        $allocations = $this->createStub(EntityRepository::class);
        $allocation = $this->createStub(PortAllocation::class);
        $allocation->method('getPort')->willReturn(1003);
        $allocations->method('findBy')->willReturn($scenario === 'allocated' ? [$allocation] : []);
        $client = $this->createMock(AgentGameServerClientInterface::class);
        $probeExpected = in_array($scenario, ['success', 'stale', 'tcp-busy', 'udp-busy', 'offline', 'incomplete'], true);
        $client->expects($probeExpected ? self::once() : self::never())->method('checkFreePortsForNode')
            ->willReturnCallback(static function (Agent $actualNode, array $checks) use ($node, $scenario): array {
                self::assertSame($node, $actualNode);
                $first = $scenario === 'stale' ? 1003 : 1002;
                $expected = [];
                foreach (range($first, 1003) as $port) {
                    $expected[] = ['proto' => 'tcp', 'port' => $port];
                    $expected[] = ['proto' => 'udp', 'port' => $port];
                }
                self::assertSame($expected, $checks, 'Only the right-adjacent new tail may be probed, in both protocols.');
                if ($scenario === 'offline') throw new \RuntimeException('offline');
                if ($scenario === 'incomplete') return [];
                return array_map(static fn (array $check): array => $check + ['free' => !(($scenario === 'tcp-busy' && $check['proto'] === 'tcp') || ($scenario === 'udp-busy' && $check['proto'] === 'udp'))], $checks);
            });
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('transactional')->willReturnCallback(static fn (callable $operation): array => $operation());
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getRepository')->willReturn($allocations);
        $locked = false;
        $em->expects(self::once())->method('lock')->with($node, LockMode::PESSIMISTIC_WRITE)->willReturnCallback(static function () use (&$locked): void { $locked = true; });
        $em->expects(self::exactly($scenario === 'overlap' ? 3 : 2))->method('refresh')->willReturnCallback(static function (object $entity) use (&$locked, $block, $scenario): void {
            self::assertTrue($locked, 'Refreshing the block must happen under the node allocation lock.');
            if ($entity === $block && $scenario === 'stale') {
                (new \ReflectionProperty(PortBlock::class, 'endPort'))->setValue($block, 1002);
            }
        });
        $success = in_array($scenario, ['success', 'stale', 'same'], true);
        $em->expects($success && $scenario !== 'same' ? self::once() : self::never())->method('persist')->with($block);
        $em->expects($success ? self::once() : self::never())->method('flush');

        return [new PortLeaseManager($repository, new NodePortAvailability($client), $em), $block, $instance];
    }

    public function testExtensionPreservesIdentityStartAndAssignmentAndOnlyProbesTheNewTail(): void
    {
        [$manager, $block, $instance] = $this->fixture();
        $id = $block->getId();
        $assigned = $block->getAssignedAt();
        $manager->extendBlock($block, 4);
        self::assertSame($id, $block->getId());
        self::assertSame(1000, $block->getStartPort());
        self::assertSame(1003, $block->getEndPort());
        self::assertSame($instance, $block->getInstance());
        self::assertSame($assigned, $block->getAssignedAt());
    }

    public function testStaleEndIsRefreshedAfterTheLockBeforeChoosingTheNewTail(): void
    {
        [$manager, $block] = $this->fixture('stale');
        $manager->extendBlock($block, 4);
        self::assertSame(1003, $block->getEndPort());
    }

    public function testSameSizeDoesNotProbeRunningPorts(): void
    {
        [$manager, $block] = $this->fixture('same');
        $manager->extendBlock($block, 2);
        self::assertSame(1001, $block->getEndPort());
    }

    /** @return iterable<string, array{string, int}> */
    public static function conflicts(): iterable
    {
        foreach (['overlap', 'allocated', 'tcp-busy', 'udp-busy', 'offline', 'incomplete'] as $scenario) yield $scenario => [$scenario, 4];
        yield 'pool boundary' => ['boundary', 7];
        yield 'no shrink' => ['shrink', 1];
        yield 'no zero size' => ['zero', 0];
    }

    #[DataProvider('conflicts')]
    public function testConflictNeverChangesBlockOrFlushes(string $scenario, int $size): void
    {
        [$manager, $block] = $this->fixture($scenario);
        try {
            $manager->extendBlock($block, $size);
            self::fail('Unverified or overlapping ports were reserved.');
        } catch (\RuntimeException) {
            self::assertSame(1001, $block->getEndPort());
        }
    }
}
