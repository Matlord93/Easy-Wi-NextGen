<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\MessageHandler\InstanceActionMessageHandler;
use App\Module\Core\Domain\Entity\Backup;
use App\Module\Core\Domain\Entity\BackupDefinition;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Enum\BackupStatus;
use App\Repository\BackupRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BackupGameTemplateScopeTest extends TestCase
{
    private function instance(int $current, int $original): Instance
    {
        $template = $this->createStub(Template::class);
        $template->method('getId')->willReturn($current);
        $instance = $this->createStub(Instance::class);
        $instance->method('getTemplate')->willReturn($template);
        $instance->method('getOriginalGameTemplateId')->willReturn($original);

        return $instance;
    }

    /** @return iterable<string, array{?int, int, int, bool}> */
    public static function scopes(): iterable
    {
        yield 'legacy before switching' => [null, 1, 1, true];
        yield 'legacy cannot enter alternate' => [null, 2, 1, false];
        yield 'legacy after returning to original' => [null, 1, 1, true];
        yield 'tagged original cannot enter alternate' => [1, 2, 1, false];
        yield 'tagged alternate matches active game' => [2, 2, 1, true];
        yield 'tagged alternate cannot enter original' => [2, 1, 1, false];
    }

    #[DataProvider('scopes')]
    public function testBackupScopeSurvivesJobRemoval(?int $templateId, int $current, int $original, bool $expected): void
    {
        $backup = new Backup($this->createStub(BackupDefinition::class), BackupStatus::Succeeded);
        $backup->setGameTemplateId($templateId);
        $backup->setJob(null);
        self::assertSame($templateId, $backup->getGameTemplateId());
        self::assertSame($expected, $backup->matchesGameTemplate($this->instance($current, $original)));
    }

    public function testForeignBackupIsRejectedBeforeAnyPreBackupOrRestoreJobCreation(): void
    {
        $backup = new Backup($this->createStub(BackupDefinition::class), BackupStatus::Succeeded);
        $backup->setGameTemplateId(1);
        $entityRepository = $this->createStub(EntityRepository::class);
        $entityRepository->method('find')->willReturn($backup);
        $repository = new BackupRepository($this->createStub(ManagerRegistry::class));
        (new \ReflectionProperty(ServiceEntityRepository::class, 'repository'))->setValue($repository, $entityRepository);
        $reflection = new \ReflectionClass(InstanceActionMessageHandler::class);
        $handler = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('backupRepository')->setValue($handler, $repository);
        // No entity manager or job logger is supplied: rejection must precede
        // creating either the requested pre-backup or the restore job.
        $restore = $reflection->getMethod('handleBackupRestore')->getClosure($handler);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('backup_game_template_mismatch');
        $restore($this->instance(2, 1), null, ['backup_id' => 7, 'confirm' => 'true', 'pre_backup' => 'true']);
    }
    /** @return iterable<string, array{bool}> */
    public static function apiRoles(): iterable
    {
        yield 'customer' => [false];
        yield 'admin' => [true];
    }

    #[DataProvider('apiRoles')]
    public function testApisReturnLocalizedMismatchBeforeDispatch(bool $admin): void
    {
        $actor = new \App\Module\Core\Domain\Entity\User('user@example.test', $admin ? \App\Module\Core\Domain\Enum\UserType::Admin : \App\Module\Core\Domain\Enum\UserType::Customer);
        $instance = $this->instance(2, 1);
        $instance->method('getId')->willReturn(42);
        $instance->method('getCustomer')->willReturn($actor);
        $definition = new BackupDefinition($actor, \App\Module\Core\Domain\Enum\BackupTargetType::Game, '42', 'Game backup');
        $backup = new Backup($definition, BackupStatus::Succeeded);
        $backup->setGameTemplateId(1);
        $entityRepository = $this->createStub(EntityRepository::class);
        $entityRepository->method('find')->willReturn($backup);
        $repository = new BackupRepository($this->createStub(ManagerRegistry::class));
        (new \ReflectionProperty(ServiceEntityRepository::class, 'repository'))->setValue($repository, $entityRepository);
        $instances = $this->createStub(\App\Repository\InstanceRepositoryInterface::class);
        $instances->method('find')->willReturn($instance);
        $translator = $this->createMock(\Symfony\Contracts\Translation\TranslatorInterface::class);
        $translator->expects(self::once())->method('trans')->with('backup_game_template_mismatch')->willReturn('Switch back to the saved game first.');
        $class = $admin ? \App\Module\PanelAdmin\UI\Controller\Admin\AdminBackupController::class : \App\Module\Gameserver\UI\Controller\Customer\CustomerInstanceActionApiController::class;
        $reflection = new \ReflectionClass($class);
        $controller = $reflection->newInstanceWithoutConstructor();
        foreach (['backupRepository' => $repository, 'instanceRepository' => $instances, 'translator' => $translator] as $name => $value) {
            $reflection->getProperty($name)->setValue($controller, $value);
        }
        if ($admin) {
            $reflection->getProperty('responseEnvelopeFactory')->setValue($controller, new \App\Module\Core\UI\Api\ResponseEnvelopeFactory());
        }
        $request = \Symfony\Component\HttpFoundation\Request::create('/backup-restore', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"backup_id":7,"confirm":true,"pre_backup":true}');
        $request->attributes->set('current_user', $actor);
        $response = $admin ? $controller->restoreBackupForInstance($request, 42) : $controller->restoreBackup($request, 42, 7);
        self::assertSame(409, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true);
        self::assertSame('BACKUP_GAME_TEMPLATE_MISMATCH', $payload['error_code']);
        self::assertSame('Switch back to the saved game first.', $payload['message']);
    }

}
