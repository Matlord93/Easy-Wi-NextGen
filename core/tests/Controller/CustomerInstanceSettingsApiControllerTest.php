<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Gameserver\UI\Controller\Customer\CustomerInstanceSettingsApiController;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\JobRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\HttpFoundation\Request;

final class CustomerInstanceSettingsApiControllerTest extends TestCase
{
    public function testSummaryForbiddenForNonOwnerReturnsEnvelope(): void
    {
        [$controller, $customer] = $this->forbiddenFixture();

        $request = Request::create('/api/instances/7/settings', 'GET');
        $request->attributes->set('current_user', $customer);

        $response = $controller->summary($request, 7);
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(403, $response->getStatusCode());
        self::assertFalse((bool) $payload['ok']);
        self::assertSame('FORBIDDEN', $payload['error_code']);
        self::assertArrayHasKey('request_id', $payload);
    }

    public function testConfigUpdateInvalidPayloadReturns422(): void
    {
        $customer = new User('customer@example.test', UserType::Customer);
        $this->setEntityId($customer, 10);

        $instance = $this->createStub(Instance::class);
        $instance->method('getCustomer')->willReturn($customer);

        $repo = $this->createMock(InstanceRepositoryInterface::class);
        $repo->expects(self::once())->method('find')->with(7)->willReturn($instance);

        $controller = $this->newController($repo);
        $request = Request::create('/api/instances/7/configs/server.properties', 'PUT', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([]));
        $request->attributes->set('current_user', $customer);

        $response = $controller->updateConfig($request, 7, 'server.properties');
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(422, $response->getStatusCode());
        self::assertFalse((bool) $payload['ok']);
        self::assertSame('INVALID_INPUT', $payload['error_code']);
    }

    public function testShowConfigUnauthorizedReturnsEnvelope(): void
    {
        $repo = $this->createStub(InstanceRepositoryInterface::class);
        $controller = $this->newController($repo);

        $request = Request::create('/api/instances/7/configs/1', 'GET');
        $request->headers->set('X-Request-ID', 'req-settings-show');

        $response = $controller->showConfig($request, 7, '1');
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(401, $response->getStatusCode());
        self::assertFalse((bool) $payload['ok']);
        self::assertSame('UNAUTHORIZED', $payload['error_code']);
        self::assertSame('req-settings-show', $payload['request_id']);
    }



    public function testControllerDefinesFindBackupDefinitionHelper(): void
    {
        $reflection = new \ReflectionClass(CustomerInstanceSettingsApiController::class);

        self::assertTrue($reflection->hasMethod('findBackupDefinition'));
    }

    public function testHealthReturnsOkForOwner(): void
    {
        $customer = new User('customer@example.test', UserType::Customer);
        $this->setEntityId($customer, 10);

        $instance = $this->createStub(Instance::class);
        $instance->method('getId')->willReturn(7);
        $instance->method('getCustomer')->willReturn($customer);
        $instance->method('getStorageMode')->willReturn(GameserverStorageMode::Auto);

        $repo = $this->createMock(InstanceRepositoryInterface::class);
        $repo->expects(self::once())->method('find')->with(7)->willReturn($instance);

        $controller = $this->newController($repo);

        $request = Request::create('/api/instances/7/settings/health', 'GET');
        $request->attributes->set('current_user', $customer);

        $response = $controller->health($request, 7);
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue((bool) $payload['ok']);
        self::assertSame(7, $payload['data']['instance_id']);
        self::assertArrayHasKey('request_id', $payload);
    }



    public function testSummaryReturnsOkAndAutomationDefaultsWhenSchedulesUnavailable(): void
    {
        $customer = new User('customer@example.test', UserType::Customer);
        $this->setEntityId($customer, 10);

        $template = $this->createStub(Template::class);
        $template->method('getGameKey')->willReturn('minecraft');
        $template->method('getInstallResolver')->willReturn(['type' => 'unknown']);

        $instance = $this->createStub(Instance::class);
        $instance->method('getId')->willReturn(7);
        $instance->method('getCustomer')->willReturn($customer);
        $instance->method('getStorageMode')->willReturn(GameserverStorageMode::Auto);
        $instance->method('getStatus')->willReturn(InstanceStatus::Running);
        $instance->method('getSlots')->willReturn(12);
        $instance->method('getMaxSlots')->willReturn(20);
        $instance->method('isLockSlots')->willReturn(false);
        $instance->method('getTemplate')->willReturn($template);
        $instance->method('getConfigOverrides')->willReturn([]);
        $instance->method('getSetupVars')->willReturn([]);
        $instance->method('getUpdatePolicy')->willReturn(InstanceUpdatePolicy::Manual);
        $instance->method('getLockedVersion')->willReturn(null);
        $instance->method('getCurrentVersion')->willReturn(null);
        $instance->method('getPreviousVersion')->willReturn(null);

        $repo = $this->createMock(InstanceRepositoryInterface::class);
        $repo->expects(self::once())->method('find')->with(7)->willReturn($instance);

        $controller = $this->newController($repo);
        $request = Request::create('/api/instances/7/settings', 'GET');
        $request->attributes->set('current_user', $customer);

        $response = $controller->summary($request, 7);
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue((bool) $payload['ok']);
        self::assertSame(false, $payload['data']['automation']['auto_backup']['enabled']);
        self::assertSame('manual', $payload['data']['automation']['auto_backup']['mode']);
        self::assertSame('03:00', $payload['data']['automation']['auto_backup']['time']);
        self::assertSame('04:00', $payload['data']['automation']['auto_restart']['time']);
        self::assertSame('05:00', $payload['data']['automation']['auto_update']['time']);
        self::assertArrayHasKey('request_id', $payload);
    }

    public function testUpdateAutomationRejectsInvalidBackupMode(): void
    {
        $customer = new User('customer@example.test', UserType::Customer);
        $this->setEntityId($customer, 10);

        $instance = $this->createStub(Instance::class);
        $instance->method('getId')->willReturn(7);
        $instance->method('getCustomer')->willReturn($customer);

        $repo = $this->createMock(InstanceRepositoryInterface::class);
        $repo->expects(self::once())->method('find')->with(7)->willReturn($instance);

        $controller = $this->newController($repo);

        $request = Request::create('/api/instances/7/settings/automation', 'PATCH', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'automation' => ['auto_backup' => ['mode' => 'broken']],
        ]));
        $request->attributes->set('current_user', $customer);

        $response = $controller->updateAutomation($request, 7);
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(422, $response->getStatusCode());
        self::assertFalse((bool) $payload['ok']);
        self::assertSame('INVALID_INPUT', $payload['error_code']);
    }



    public function testUpdateAutomationRejectsInvalidBackupTime(): void
    {
        $customer = new User('customer@example.test', UserType::Customer);
        $this->setEntityId($customer, 10);

        $instance = $this->createStub(Instance::class);
        $instance->method('getId')->willReturn(7);
        $instance->method('getCustomer')->willReturn($customer);

        $repo = $this->createMock(InstanceRepositoryInterface::class);
        $repo->expects(self::once())->method('find')->with(7)->willReturn($instance);

        $controller = $this->newController($repo);

        $request = Request::create('/api/instances/7/settings/automation', 'PATCH', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'automation' => ['auto_backup' => ['enabled' => true, 'mode' => 'auto', 'time' => '25:99']],
        ]));
        $request->attributes->set('current_user', $customer);

        $response = $controller->updateAutomation($request, 7);
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(422, $response->getStatusCode());
        self::assertFalse((bool) $payload['ok']);
        self::assertSame('INVALID_INPUT', $payload['error_code']);
        self::assertArrayHasKey('request_id', $payload);
    }

    public function testUpdateAutomationReturnsConflictWhenAutoUpdateAndVersionLockActive(): void
    {
        $customer = new User('customer@example.test', UserType::Customer);
        $this->setEntityId($customer, 10);

        $instance = $this->createStub(Instance::class);
        $instance->method('getId')->willReturn(7);
        $instance->method('getCustomer')->willReturn($customer);
        $instance->method('getLockedVersion')->willReturn('1.20.4');

        $repo = $this->createMock(InstanceRepositoryInterface::class);
        $repo->expects(self::once())->method('find')->with(7)->willReturn($instance);

        $controller = $this->newController($repo);

        $request = Request::create('/api/instances/7/settings/automation', 'PATCH', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'automation' => ['auto_update' => ['enabled' => true]],
        ]));
        $request->attributes->set('current_user', $customer);

        $response = $controller->updateAutomation($request, 7);
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(409, $response->getStatusCode());
        self::assertFalse((bool) $payload['ok']);
        self::assertSame('CONFLICT', $payload['error_code']);
    }

    public function testSharedGameserverCannotEnableVersionLockBeforeApplyingOtherSettings(): void
    {
        [$controller, $instance] = $this->sharedAutomationFixture();
        $request = $this->automationRequest($instance->getCustomer(), [
            'auto_restart' => ['enabled' => true],
            'version_lock' => ['enabled' => true, 'version' => '2026.1', 'build' => '123'],
        ]);
        $request->headers->set('X-Request-ID', 'shared-version-lock');

        $response = $controller->updateAutomation($request, 7);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame([
            'ok' => false,
            'error_code' => 'CONFLICT',
            'message' => 'customer_instance_version_lock_shared_unsupported',
            'request_id' => 'shared-version-lock',
        ], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertNull($instance->getLockedVersion());
        self::assertNull($instance->getLockedBuildId());
    }

    public function testSharedGameserverPreservesAnOmittedLegacyLockAndAcceptsExplicitClearing(): void
    {
        [$controller, $instance] = $this->sharedAutomationFixture();
        $instance->setLockedVersion('2026.1');
        $instance->setLockedBuildId('123');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::exactly(2))->method('flush');
        (new \ReflectionProperty($controller, 'entityManager'))->setValue($controller, $em);

        $response = $controller->updateAutomation($this->automationRequest($instance->getCustomer(), [
            'auto_restart' => ['enabled' => true],
        ]), 7);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2026.1', $instance->getLockedVersion());
        self::assertSame('123', $instance->getLockedBuildId());

        $response = $controller->updateAutomation($this->automationRequest($instance->getCustomer(), [
            'version_lock' => ['enabled' => false],
        ]), 7);
        self::assertSame(200, $response->getStatusCode());
        self::assertNull($instance->getLockedVersion());
        self::assertNull($instance->getLockedBuildId());
        $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($payload['data']['capabilities']['supports_version_lock']);
    }

    public function testStructuredAutomationFieldsAreRejectedWithoutConversionWarnings(): void
    {
        $customer = new User('customer@example.test', UserType::Customer);
        $this->setEntityId($customer, 10);
        $instance = $this->createStub(Instance::class);
        $instance->method('getCustomer')->willReturn($customer);
        $repo = $this->createStub(InstanceRepositoryInterface::class);
        $repo->method('find')->willReturn($instance);
        $controller = $this->newController($repo);

        foreach ([
            ['auto_backup' => ['time' => ['03:00']]],
            ['auto_restart' => ['time' => ['04:00']]],
            ['auto_update' => ['time' => ['05:00']]],
            ['auto_backup' => ['mode' => ['auto']]],
        ] as $automation) {
            $request = Request::create('/api/instances/7/settings/automation', 'PATCH', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['automation' => $automation], JSON_THROW_ON_ERROR));
            $request->attributes->set('current_user', $customer);
            $response = $controller->updateAutomation($request, 7);
            $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(422, $response->getStatusCode());
            self::assertSame('INVALID_INPUT', $payload['error_code']);
        }
    }

    /** @return array{0: CustomerInstanceSettingsApiController, 1: User} */
    private function forbiddenFixture(): array
    {
        $customer = new User('customer@example.test', UserType::Customer);
        $owner = new User('owner@example.test', UserType::Customer);
        $this->setEntityId($customer, 10);
        $this->setEntityId($owner, 20);

        $instance = $this->createStub(Instance::class);
        $instance->method('getCustomer')->willReturn($owner);

        $repo = $this->createMock(InstanceRepositoryInterface::class);
        $repo->expects(self::once())->method('find')->with(7)->willReturn($instance);

        return [$this->newController($repo), $customer];
    }

    /** @return array{CustomerInstanceSettingsApiController, Instance} */
    private function sharedAutomationFixture(): array
    {
        $customer = new User('customer@example.test', UserType::Customer);
        $this->setEntityId($customer, 10);
        $instance = new Instance($customer, $this->createStub(Template::class), new Agent('node-7', []), 1, 2048, 1024, null, InstanceStatus::Stopped);
        $this->setEntityId($instance, 7);
        $instance->setStorageMode(GameserverStorageMode::Shared);
        $repository = $this->createStub(InstanceRepositoryInterface::class);
        $repository->method('find')->willReturn($instance);

        return [$this->newController($repository), $instance];
    }

    /** @param array<string, mixed> $automation */
    private function automationRequest(User $customer, array $automation): Request
    {
        $request = Request::create('/api/instances/7/settings/automation', 'PATCH', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['automation' => $automation], JSON_THROW_ON_ERROR));
        $request->attributes->set('current_user', $customer);

        return $request;
    }

    private function newController(InstanceRepositoryInterface $instanceRepo): CustomerInstanceSettingsApiController
    {
        $reflection = new \ReflectionClass(CustomerInstanceSettingsApiController::class);
        /** @var CustomerInstanceSettingsApiController $controller */
        $controller = $reflection->newInstanceWithoutConstructor();

        $prop = $reflection->getProperty('instanceRepository');
        $prop->setValue($controller, $instanceRepo);
        $reflection->getProperty('jobs')->setValue($controller, $this->createStub(JobRepositoryInterface::class));

        $translatorProp = $reflection->getProperty('translator');
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $translatorProp->setValue($controller, $translator);

        return $controller;
    }

    private function setEntityId(object $entity, int $id): void
    {
        $reflection = new \ReflectionClass($entity);
        $property = $reflection->getProperty('id');
        $property->setValue($entity, $id);
    }
}
