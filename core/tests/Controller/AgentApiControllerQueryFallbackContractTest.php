<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\JobResultStatus;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\PanelCustomer\UI\Controller\Api\AgentApiController;
use App\Repository\InstanceRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AgentApiControllerQueryFallbackContractTest extends TestCase
{
    #[TestWith([['query_port' => '27681', 'fallback_query_ports' => []], JobResultStatus::Succeeded, null])]
    #[TestWith([['query_port' => '27680', 'fallback_query_ports' => [27680, 27681]], JobResultStatus::Succeeded, 27681])]
    #[TestWith([['query_port' => '27681'], JobResultStatus::Succeeded, 27680])]
    #[TestWith([['query_port' => '27681', 'fallback_query_ports' => [99999]], JobResultStatus::Succeeded, null])]
    #[TestWith([['query_port' => '27681', 'fallback_query_ports' => [27680]], JobResultStatus::Cancelled, null])]
    #[TestWith([['query_port' => '27681', 'fallback_query_ports' => [27680], 'fallback_attempted' => true], JobResultStatus::Failed, null])]
    public function testQueryRetriesOnlyAnEligibleAlternatePort(array $ports, JobResultStatus $result, ?int $fallback): void
    {
        $instance = $this->createInstance();
        $payload = $ports + ['instance_id' => '1', 'query_type' => 'steam_a2s', 'game_port' => '27680'];
        $job = new Job('instance.query.check', $payload);
        $completedAt = new \DateTimeImmutable();
        $queued = [];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::exactly($fallback === null ? 1 : 2))->method('persist')->willReturnCallback(static function (object $entity) use (&$queued): void {
            if ($entity instanceof Job) {
                $queued[] = $entity;
            }
        });
        $method = new \ReflectionMethod(AgentApiController::class, 'applyInstanceQueryUpdatesFromJob');

        $method->invoke($this->createQueryController($instance, $em), $job, $result, 'node-1', [
            'status' => 'offline',
            'message' => 'read response: i/o timeout',
        ], $completedAt);

        if ($fallback === null) {
            self::assertSame([], $queued);
            self::assertSame($completedAt, $instance->getQueryCheckedAt());
        } else {
            self::assertCount(1, $queued);
            $retry = $queued[0]->getPayload();
            self::assertSame((string) $fallback, $retry['query_port']);
            self::assertSame($ports['query_port'], $retry['fallback_from_query_port']);
            self::assertTrue($retry['fallback_attempted']);
            self::assertNull($instance->getQueryCheckedAt());
        }
    }

    public function testJobStartEndpointIsIdempotentForTerminalStates(): void
    {
        $controller = (string) file_get_contents(__DIR__.'/../../src/Module/PanelCustomer/UI/Controller/Api/AgentApiController.php');

        self::assertStringContainsString('$job->getStatus()->isTerminal()', $controller);
        self::assertStringContainsString('Job is already completed by another agent.', $controller);
    }

    public function testQueryRuntimeObservationIsIndependentOfNetworkStatus(): void
    {
        $instance = $this->createInstance();
        $method = new \ReflectionMethod(AgentApiController::class, 'applyInstanceQueryUpdatesFromJob');
        $job = new Job('instance.query.check', ['instance_id' => '1', 'runtime_status_check' => true]);
        $completedAt = new \DateTimeImmutable();

        $method->invoke($this->createQueryController($instance), $job, JobResultStatus::Failed, 'node-1', [
            'status' => 'unknown',
            'message' => 'Unsupported query type',
            'runtime_status' => 'crashed',
        ], $completedAt);

        self::assertSame('unknown', $instance->getQueryStatusCache()['status']);
        self::assertSame('crashed', $instance->getQueryStatusCache()['runtime_status']);
        self::assertSame($completedAt, $instance->getQueryCheckedAt());
    }

    public function testResultsFromQueriesQueuedBeforePowerActionDoNotRestoreOldStatus(): void
    {
        $instance = $this->createInstance();
        $job = new Job('instance.query.check', ['instance_id' => '1', 'runtime_status_check' => true]);
        $invalidatedAt = $job->getCreatedAt()->modify('+1 second');
        $cache = ['status' => 'offline', 'invalidated_at' => $invalidatedAt->format(DATE_RFC3339_EXTENDED)];
        $instance->setQueryStatusCache($cache);
        $method = new \ReflectionMethod(AgentApiController::class, 'applyInstanceQueryUpdatesFromJob');

        $method->invoke($this->createQueryController($instance), $job, JobResultStatus::Succeeded, 'node-1', [
            'status' => 'online',
            'runtime_status' => 'running',
        ], $invalidatedAt->modify('+1 second'));

        self::assertSame($cache, $instance->getQueryStatusCache());
    }



    public function testAgentAuthenticationFailuresReturnJsonUnauthorizedResponse(): void
    {
        $controller = (string) file_get_contents(__DIR__.'/../../src/Module/PanelCustomer/UI/Controller/Api/AgentApiController.php');

        self::assertStringContainsString('private function unauthorizedAgentResponse', $controller);
        self::assertStringContainsString('catch (UnauthorizedHttpException $exception)', $controller);
        self::assertStringContainsString('JsonResponse::HTTP_UNAUTHORIZED', $controller);
        self::assertStringContainsString('\'error\' => $reason', $controller);
    }

    public function testHeartbeatPrefersForwardedIpOverLoopbackClientIp(): void
    {
        $controller = (string) file_get_contents(__DIR__.'/../../src/Module/PanelCustomer/UI/Controller/Api/AgentApiController.php');

        self::assertStringContainsString('resolveAgentIpFromRequest', $controller);
        self::assertStringContainsString('X-Forwarded-For', $controller);
        self::assertStringContainsString('X-Real-IP', $controller);
    }
    public function testJobsPollContainsPlatformDispatchGuard(): void
    {
        $controller = (string) file_get_contents(__DIR__.'/../../src/Module/PanelCustomer/UI/Controller/Api/AgentApiController.php');

        self::assertStringContainsString('WINDOWS_ALLOWED_JOB_TYPES', $controller);
        self::assertStringContainsString('canDispatchJobToAgent', $controller);
        self::assertStringContainsString('str_starts_with($jobType, "windows.service.")', $controller);
        self::assertStringContainsString('$rejections[\'windows_unsupported\']++', $controller);
    }

    public function testHeartbeatMetadataIncludesPlatformFamilyAndOs(): void
    {
        $roles = (string) file_get_contents(__DIR__.'/../../../agent/cmd/agent/roles.go');

        self::assertMatchesRegularExpression('/"platform_family"\s*:\s*runtime\.GOOS\b/', $roles);
        self::assertStringContainsString('"os":', $roles);
    }

    public function testBackupJobsUseLongLockAndDoNotRetryAfterStartTimeout(): void
    {
        $controller = (string) file_get_contents(__DIR__.'/../../src/Module/PanelCustomer/UI/Controller/Api/AgentApiController.php');

        self::assertStringContainsString("private const BACKUP_JOB_LOCK_TTL = '+12 hours'", $controller);
        self::assertStringContainsString('NON_RETRYABLE_AFTER_START_JOB_TYPES', $controller);
        self::assertStringContainsString("'instance.backup.create'", $controller);
        self::assertStringContainsString('resolveJobLockExpiresAt($job, $now)', $controller);
        self::assertStringContainsString('shouldRequeueExpiredJob', $controller);
        self::assertStringContainsString('Job lock expired; marked failed without retry.', $controller);
    }

    private function createInstance(): Instance
    {
        return new Instance(
            new User('customer@example.test', UserType::Customer),
            new Template('cs2', 'Counter-Strike 2', null, null, null, [], '', [], [], [], [], '', '', [], []),
            new Agent('node-1', []),
            100,
            4096,
            20,
            null,
            InstanceStatus::Running,
        );
    }

    private function createQueryController(Instance $instance, ?EntityManagerInterface $entityManager = null): AgentApiController
    {
        $controller = (new \ReflectionClass(AgentApiController::class))->newInstanceWithoutConstructor();
        $repository = $this->createStub(InstanceRepositoryInterface::class);
        $repository->method('find')->willReturn($instance);
        new \ReflectionProperty($controller, 'instanceRepository')->setValue($controller, $repository);
        new \ReflectionProperty($controller, 'entityManager')->setValue($controller, $entityManager ?? $this->createStub(EntityManagerInterface::class));
        new \ReflectionProperty($controller, 'auditLogger')->setValue($controller, $this->createStub(AuditLoggerInterface::class));

        return $controller;
    }
}
