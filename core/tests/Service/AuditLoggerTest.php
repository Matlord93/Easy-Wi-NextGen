<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLogger;
use App\Module\Core\Application\AuditLogHasher;
use App\Module\Core\Application\DatabaseLogFilter;
use App\Module\Core\Application\JobPayloadMasker;
use App\Module\Core\Domain\Entity\AuditLog;
use App\Module\Core\Domain\Enum\ActivityLogMode;
use App\Repository\AuditLogRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class AuditLoggerTest extends TestCase
{
    public function testLogChainsHashValues(): void
    {
        $repository = $this->createMock(AuditLogRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findLatestHash')
            ->willReturn('prev-hash');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())
            ->method('persist')
            ->with(self::isInstanceOf(AuditLog::class));

        $hasher = new AuditLogHasher();
        $logger = new AuditLogger($repository, $hasher, $entityManager, new JobPayloadMasker());

        $auditLog = $logger->log(null, 'user.created', ['email' => 'admin@example.test']);

        self::assertSame('prev-hash', $auditLog->getHashPrev());
        self::assertSame($hasher->compute('prev-hash', $auditLog), $auditLog->getHashCurrent());
    }

    public function testFilteredActivityNeverReachesStorageButLargeErrorsDo(): void
    {
        $settings = $this->createStub(AppSettingsServiceInterface::class);
        $settings->method('getActivityLogMode')->willReturn(ActivityLogMode::Errors);
        $settings->method('shouldStoreRoutineDatabaseLogs')->willReturn(true);
        $repository = $this->createMock(AuditLogRepositoryInterface::class);
        $repository->expects(self::once())->method('findLatestHash')->willReturn('prev-hash');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('persist')->with(self::callback(
            static fn (AuditLog $log): bool => $log->getAction() === 'agent.job.completed',
        ));
        $logger = new AuditLogger($repository, new AuditLogHasher(), $entityManager, new JobPayloadMasker(), new DatabaseLogFilter($settings));

        self::assertNull($logger->log(null, 'agent.job.completed', ['status' => 'succeeded']));

        $error = $logger->log(null, 'agent.job.completed', ['output' => str_repeat('error details', 6000), 'status' => 'failed']);
        self::assertNotNull($error);
        self::assertTrue($error->getPayload()['_truncated']);
        self::assertSame('prev-hash', $error->getHashPrev());
    }
}
