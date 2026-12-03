<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\InstanceSchedule;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceScheduleAction;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Gameserver\UI\Controller\Api\InstanceApiController;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\InstanceScheduleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Persisters\Entity\EntityPersister;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

final class InstanceApiControllerVersionLockTest extends TestCase
{
    /** @param array<string, string> $lock */
    #[TestWith([['locked_version' => '2026.1']])]
    #[TestWith([['locked_build_id' => '123']])]
    public function testAdminCannotLockASharedGameserverVersion(array $lock): void
    {
        [$controller, $instance] = $this->fixture();
        $response = $controller->updateInstanceSettings($this->settingsRequest(['update_policy' => 'manual'] + $lock), 7);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['error' => 'customer_instance_version_lock_shared_unsupported'], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(InstanceUpdatePolicy::Auto, $instance->getUpdatePolicy());
        self::assertSame('old-version', $instance->getLockedVersion());
        self::assertSame('old-build', $instance->getLockedBuildId());
    }

    public function testAdminCanUpdateOtherSettingsAndExplicitlyClearALegacyLock(): void
    {
        [$controller, $instance] = $this->fixture();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::exactly(3))->method('flush');
        $schedule = new InstanceSchedule($instance, $instance->getCustomer(), InstanceScheduleAction::Update, '13 4 * * *', 'Europe/Berlin', true);
        $this->serveSchedule($em, $schedule);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);
        (new \ReflectionProperty($controller, 'entityManager'))->setValue($controller, $em);
        (new \ReflectionProperty($controller, 'instanceScheduleRepository'))->setValue($controller, new InstanceScheduleRepository($registry));
        (new \ReflectionProperty($controller, 'auditLogger'))->setValue($controller, $this->createStub(AuditLoggerInterface::class));
        (new \ReflectionProperty($controller, 'minecraftCatalog'))->setValue($controller, null);

        $response = $controller->updateInstanceSettings($this->settingsRequest([
            'update_policy' => 'auto', 'cron_expression' => '5 3 * * *', 'time_zone' => 'UTC',
        ]), 7);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('5 3 * * *', $schedule->getCronExpression());
        self::assertSame('old-version', $instance->getLockedVersion());
        self::assertSame('old-build', $instance->getLockedBuildId());

        $response = $controller->updateInstanceSettings($this->settingsRequest(['locked_version' => null]), 7);
        self::assertSame(200, $response->getStatusCode());
        self::assertNull($instance->getLockedVersion());
        self::assertSame('old-build', $instance->getLockedBuildId());

        $response = $controller->updateInstanceSettings($this->settingsRequest(['locked_build_id' => '']), 7);
        self::assertSame(200, $response->getStatusCode());
        self::assertNull($instance->getLockedVersion());
        self::assertNull($instance->getLockedBuildId());
        self::assertTrue($schedule->isEnabled());
        self::assertSame('5 3 * * *', $schedule->getCronExpression());
        self::assertSame('UTC', $schedule->getTimeZone());
        self::assertSame(InstanceUpdatePolicy::Auto, $instance->getUpdatePolicy());
    }

    private function serveSchedule(EntityManagerInterface&\PHPUnit\Framework\MockObject\MockObject $em, InstanceSchedule $schedule): void
    {
        $persister = $this->createStub(EntityPersister::class);
        $persister->method('load')->willReturn($schedule);
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getEntityPersister')->willReturn($persister);
        $em->method('getClassMetadata')->willReturn(new ClassMetadata(InstanceSchedule::class));
        $em->method('getUnitOfWork')->willReturn($unitOfWork);
    }

    /** @return array{InstanceApiController, Instance} */
    private function fixture(): array
    {
        $customer = new User('owner@example.test', UserType::Customer);
        $instance = new Instance($customer, $this->createStub(Template::class), new Agent('node-7', []), 1, 2048, 1024, null, InstanceStatus::Stopped, InstanceUpdatePolicy::Auto);
        (new \ReflectionProperty($instance, 'id'))->setValue($instance, 7);
        $instance->setStorageMode(GameserverStorageMode::Shared);
        $instance->setLockedVersion('old-version');
        $instance->setLockedBuildId('old-build');

        $repository = $this->createStub(InstanceRepositoryInterface::class);
        $repository->method('find')->willReturn($instance);
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $reflection = new \ReflectionClass(InstanceApiController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('instanceRepository')->setValue($controller, $repository);
        $reflection->getProperty('translator')->setValue($controller, $translator);

        return [$controller, $instance];
    }

    /** @param array<string, string|null> $settings */
    private function settingsRequest(array $settings): Request
    {
        $request = Request::create('/api/admin/instances/7/update-settings', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($settings, JSON_THROW_ON_ERROR));
        $request->attributes->set('current_user', new User('admin@example.test', UserType::Admin));

        return $request;
    }
}
