<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class ApiPowerJobReadHttpTest extends AbstractWebTestCase
{
    private const string READ_SCOPE = 'games.power.jobs.read';

    /** @var list<string> */
    private array $jobIds = [];

    #[\Override]
    protected function tearDown(): void
    {
        try {
            if ($this->jobIds !== []) {
                self::getContainer()->get(EntityManagerInterface::class)
                    ->createQuery('DELETE FROM '.Job::class.' job WHERE job.id IN (:ids)')
                    ->setParameter('ids', $this->jobIds)
                    ->execute();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testPowerResponseCanBeFollowedWithAnIndependentReadCredential(): void
    {
        $instance = $this->seedPowerFixture();
        $instanceId = EntityIdentifier::require($instance->getId());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $instance->setStatus(InstanceStatus::Running);

        // seedSite resets instance IDs and keeps jobs from other tests.
        $em->createQuery('DELETE FROM '.Job::class.' job')->execute();
        $unassociated = new Job('instance.stop', ['instance_id' => $instanceId]);
        $em->persist($unassociated);
        $read = $this->issueCredential($em, $instance->getCustomer(), [self::READ_SCOPE]);
        $power = $this->issueCredential($em, $instance->getCustomer(), ['games.power']);
        $em->flush();
        $unassociatedId = $unassociated->getId();
        $this->jobIds[] = $unassociatedId;
        static::ensureKernelShutdown();

        $client = static::createClient();
        $powerRoute = '/api/v1/customer/instances/'.$instanceId.'/power';
        $client->request('POST', $powerRoute, server: self::headers($power), content: '{"action":"stop"}');
        self::assertResponseStatusCodeSame(409);
        $conflict = JsonMap::decode((string) $client->getResponse()->getContent());
        self::assertNotNull($conflict);
        self::assertSame('POWER_ACTION_IN_PROGRESS', $conflict['error_code']);
        self::assertArrayNotHasKey('context', $conflict);
        self::assertStringNotContainsString($unassociatedId, (string) $client->getResponse()->getContent());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $unassociated = $em->find(Job::class, $unassociatedId);
        self::assertInstanceOf(Job::class, $unassociated);
        $unassociated->transitionTo(JobStatus::Cancelled);
        $em->flush();

        $client->request('POST', $powerRoute, server: self::headers($power), content: '{"action":"stop"}');
        self::assertResponseStatusCodeSame(202);
        $action = $this->data($client);
        self::assertIsString($action['job_id']);
        $jobId = $action['job_id'];
        $this->jobIds[] = $jobId;
        $statusRoute = self::statusRoute($instanceId, $jobId);
        $client->request('POST', $powerRoute, server: self::headers($power), content: '{"action":"stop"}');
        self::assertResponseStatusCodeSame(202);
        self::assertSame($jobId, $this->data($client)['job_id']);

        $client->request('GET', $statusRoute, server: self::headers($read));
        self::assertResponseIsSuccessful();
        $queued = $this->data($client);
        self::assertEqualsCanonicalizing(
            ['job_id', 'instance_id', 'action', 'status', 'terminal', 'progress', 'created_at', 'updated_at'],
            array_keys($queued),
        );
        self::assertSame($jobId, $queued['job_id']);
        self::assertSame($instanceId, $queued['instance_id']);
        self::assertSame('stop', $queued['action']);
        self::assertSame('queued', $queued['status']);
        self::assertFalse($queued['terminal']);
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $job = $em->find(Job::class, $jobId);
        self::assertInstanceOf(Job::class, $job);
        $job->transitionTo(JobStatus::Running);
        $job->setProgress(75);
        $job->recordFailure('private-agent-code', 'private-node-error');
        $job->transitionTo(JobStatus::Failed);
        $em->flush();
        $jobCount = $em->getRepository(Job::class)->count([]);

        $client->request('GET', $statusRoute, server: self::headers($read));
        self::assertResponseIsSuccessful();
        $completed = $this->data($client);
        self::assertEqualsCanonicalizing(array_keys($queued), array_keys($completed));
        self::assertSame($queued['created_at'], $completed['created_at']);
        self::assertSame('failed', $completed['status']);
        self::assertTrue($completed['terminal']);
        self::assertSame(75, $completed['progress']);
        self::assertStringNotContainsString('private-', (string) $client->getResponse()->getContent());
        self::assertSame($jobCount, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Job::class)->count([]));

        $client->request('GET', $statusRoute, server: self::headers($power));
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', $powerRoute, server: self::headers($read), content: '{"action":"stop"}');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/api/v1/customer/jobs/'.$jobId, server: self::headers($read));
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/api/v1/customer/jobs/'.$jobId.'/logs', server: self::headers($read));
        self::assertResponseStatusCodeSame(403);
    }

    public function testOnlyOwnedPowerJobsWithMatchingStoredIdentifiersCanBeRead(): void
    {
        $instance = $this->seedPowerFixture();
        $owner = $instance->getCustomer();
        $instanceId = EntityIdentifier::require($instance->getId());
        $ownerId = EntityIdentifier::require($owner->getId());
        $foreign = $this->createUser('foreign-power-check@example.test', UserType::Customer);
        $foreign->setCustomerAccessEnabled(true);
        $foreignId = EntityIdentifier::require($foreign->getId());
        $admin = $this->createUser('admin-power-check@example.test', UserType::Admin);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $otherInstance = new Instance($foreign, $instance->getTemplate(), $instance->getNode(), 1, 512, 10, null, InstanceStatus::Stopped);
        $em->persist($otherInstance);
        $read = $this->issueCredential($em, $owner, [self::READ_SCOPE]);
        $foreignRead = $this->issueCredential($em, $foreign, [self::READ_SCOPE]);
        $adminRead = $this->issueCredential($em, $admin, [self::READ_SCOPE]);
        $em->flush();
        $otherInstanceId = EntityIdentifier::require($otherInstance->getId());

        $ownerIds = ['instance_id' => $instanceId, 'customer_id' => $ownerId];
        $owned = new Job('instance.restart', $ownerIds + ['password' => 'private-payload', 'action' => 'different-label']);
        $owned->transitionTo(JobStatus::Running);
        $owned->transitionTo(JobStatus::Succeeded);
        $em->persist($owned);
        $hiddenJobs = [
            new Job('instance.backup.create', $ownerIds),
            new Job('instance.start', ['instance_id' => $instanceId, 'customer_id' => $foreignId]),
            new Job('instance.stop', ['instance_id' => $otherInstanceId, 'customer_id' => $ownerId]),
            new Job('instance.restart', ['instance_id' => $instanceId]),
            new Job('instance.restart', ['instance_id' => $instanceId, 'customer_id' => '0'.$ownerId]),
            new Job('instance.restart', ['instance_id' => [$instanceId], 'customer_id' => $ownerId]),
        ];
        foreach ($hiddenJobs as $job) {
            $em->persist($job);
        }
        $em->flush();
        $ownedId = $owned->getId();
        $hiddenIds = array_map(static fn (Job $job): string => $job->getId(), $hiddenJobs);
        $this->jobIds = [$ownedId, ...$hiddenIds];
        static::ensureKernelShutdown();

        $client = static::createClient();
        $ownedRoute = self::statusRoute($instanceId, $ownedId);
        $client->request('GET', $ownedRoute, server: self::headers($read));
        self::assertResponseIsSuccessful();
        $data = $this->data($client);
        self::assertSame('restart', $data['action']);
        self::assertSame('succeeded', $data['status']);
        self::assertTrue($data['terminal']);
        self::assertStringNotContainsString('private-payload', (string) $client->getResponse()->getContent());

        $client->request('GET', self::statusRoute($instanceId, bin2hex(random_bytes(16))), server: self::headers($read));
        $notFound = $this->notFound($client);
        foreach ($hiddenIds as $hiddenId) {
            $client->request('GET', self::statusRoute($instanceId, $hiddenId), server: self::headers($read));
            self::assertSame($notFound, $this->notFound($client));
        }
        $client->request('GET', self::statusRoute($otherInstanceId, $ownedId), server: self::headers($read));
        self::assertSame($notFound, $this->notFound($client));
        $client->request('GET', $ownedRoute, server: self::headers($foreignRead));
        self::assertSame($notFound, $this->notFound($client));
        $client->request('GET', $ownedRoute, server: self::headers($adminRead));
        self::assertResponseStatusCodeSame(403);
    }

    private function seedPowerFixture(): Instance
    {
        $this->seedSite();
        $instance = $this->seedInstance();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $game = $em->find(ModuleSetting::class, 'game') ?? new ModuleSetting('game', '1', true);
        $game->setEnabled(true);
        $em->persist($game);
        $em->flush();
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_GAMESERVER_ALLOW_START_STOP => true,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => false,
        ]);

        return $instance;
    }

    /** @param list<string> $scopes */
    private function issueCredential(EntityManagerInterface $em, User $owner, array $scopes): string
    {
        $raw = 'ewi_'.bin2hex(random_bytes(32));
        $em->persist(new ApiToken($owner, 'Power job test', $scopes, substr($raw, 0, 12), hash('sha256', $raw)));

        return $raw;
    }

    private static function statusRoute(int $instanceId, string $jobId): string
    {
        return '/api/v1/customer/instances/'.$instanceId.'/power-jobs/'.$jobId;
    }

    /** @return array<string, string> */
    private static function headers(string $credential): array
    {
        return [
            'HTTP_AUTHORIZATION' => 'Bearer '.$credential,
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
        ];
    }

    /** @return array<string, mixed> */
    private function data(KernelBrowser $client): array
    {
        $payload = JsonMap::decode((string) $client->getResponse()->getContent());
        self::assertTrue($payload['ok'] ?? null);
        $data = JsonMap::fromValue($payload['data'] ?? null);
        self::assertNotNull($data);

        return $data;
    }

    /** @return array<string, mixed> */
    private function notFound(KernelBrowser $client): array
    {
        self::assertResponseStatusCodeSame(404);
        $payload = JsonMap::decode((string) $client->getResponse()->getContent());
        self::assertNotNull($payload);
        unset($payload['request_id'], $payload['correlation_id']);
        $error = JsonMap::fromValue($payload['error'] ?? null);
        if ($error !== null) {
            unset($error['request_id'], $error['correlation_id']);
            $payload['error'] = $error;
        }

        return $payload;
    }
}
