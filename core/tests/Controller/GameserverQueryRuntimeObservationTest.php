<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Infrastructure\Client\AgentGameServerClientInterface;
use App\Module\Gameserver\UI\Controller\Admin\AdminInstanceController;
use App\Module\Gameserver\UI\Controller\Customer\CustomerInstanceController;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class GameserverQueryRuntimeObservationTest extends TestCase
{
    /** @param class-string<AdminInstanceController|CustomerInstanceController> $controllerClass */
    #[TestWith([AdminInstanceController::class, 'running'])]
    #[TestWith([CustomerInstanceController::class, 'running'])]
    #[TestWith([AdminInstanceController::class, null])]
    #[TestWith([CustomerInstanceController::class, null])]
    public function testQueryTimeoutCannotMarkTheRunningProcessStopped(string $controllerClass, ?string $runtimeStatus): void
    {
        $instance = new Instance(
            new User('owner@example.com', UserType::Customer),
            new Template('valheim', 'Valheim', null, 896660, null, [], '', [], [], [], [], '', '', [], []),
            new Agent('node-1', []),
            100,
            1024,
            1024,
            null,
            InstanceStatus::Running,
        );
        $client = $this->createMock(AgentGameServerClientInterface::class);
        $client->expects(self::exactly($runtimeStatus === null ? 1 : 0))
            ->method('getInstanceStatus')->willReturn(['status' => 'running']);
        $controller = (new \ReflectionClass($controllerClass))->newInstanceWithoutConstructor();
        new \ReflectionProperty($controllerClass, 'agentGameServerClient')->setValue($controller, $client);

        $query = [
            'status' => 'offline',
            'runtime_status' => $runtimeStatus,
            'checked_at' => (new \DateTimeImmutable())->format(DATE_ATOM),
            'result' => ['online' => false, 'error' => 'read response: i/o timeout'],
        ];
        $state = (new \ReflectionMethod($controllerClass, 'resolveRuntimeState'))->invoke($controller, $instance, $query);

        self::assertSame(InstanceStatus::Running->value, $state['status']);
    }
}
