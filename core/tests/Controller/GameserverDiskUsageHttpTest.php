<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AgentSignatureVerifier;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Application\Scheduler\CentralSchedulerRunner;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Repository\AgentRepositoryInterface;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\JobRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class GameserverDiskUsageHttpTest extends AbstractWebTestCase
{
    private const SECRET = 'gameserver-disk-test-secret';
    private const NODE = 'smoke-node-01';

    #[WithEnvironmentVariable('APP_ENCRYPTION_KEYS', 'v1:dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHQ=')]
    #[WithEnvironmentVariable('ACTIVE_ENCRYPTION_KEY_ID', 'v1')]
    public function testStoppedGameserverIsMeasuredRepeatedlyAndFailedResultsPreserveUsage(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $client->disableReboot();
        $instance = $this->seedInstance();
        $id = $instance->getId();
        self::assertNotNull($id);
        $node = $instance->getNode();
        $node->setSecretPayload(self::getContainer()->get(EncryptionServiceInterface::class)->encrypt(self::SECRET));
        $node->setDiskScanIntervalSeconds(60);
        $instance->setInstanceBaseDir('/srv/game volume');
        $instance->setInstallPath('/srv/game volume/customer/game');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->heartbeat($client, 40, 'ok');

        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => 'instance-customer@example.test', 'password' => 'P@ssw0rd!']);
        $url = '/instances/'.$id.'/disk-usage';
        $this->assertDiskCard($client, $url, 'unknown');

        $now = new \DateTimeImmutable();
        $scheduler = self::getContainer()->get(CentralSchedulerRunner::class);
        $jobs = self::getContainer()->get(JobRepositoryInterface::class);
        self::assertSame('success', $scheduler->runNow('core.disk_scan', 'system', 'core.disk_scan', $now)->status);
        $first = $jobs->findActiveByTypeAndPayloadField('instance.disk.scan', 'instance_id', (string) $id);
        self::assertNotNull($first);
        self::assertSame('/srv/game volume', $first->getPayload()['base_dir']);
        self::assertSame('/srv/game volume/customer/game', $first->getPayload()['instance_dir']);
        self::assertSame('auto', $first->getPayload()['disk_usage_mode']);
        self::assertSame('skipped', $scheduler->runNow('core.disk_scan', 'system', 'core.disk_scan', $now)->status);

        $this->reportUsage($client, $first, $now, '2097152');
        $this->assertDiskCard($client, $url, 'current', '2.0 MB');
        self::assertSame('skipped', $scheduler->runNow('core.disk_scan', 'system', 'core.disk_scan', $now->modify('+30 seconds'))->status);

        $this->heartbeat($client, 87, 'warning');
        $next = $now->modify('+61 seconds');
        self::assertSame('success', $scheduler->runNow('core.disk_scan', 'system', 'core.disk_scan', $next)->status);
        $second = $jobs->findActiveByTypeAndPayloadField('instance.disk.scan', 'instance_id', (string) $id);
        self::assertNotNull($second);
        self::assertNotSame($first->getId(), $second->getId());
        $this->reportUsage($client, $second, $next, '-1');
        $this->assertDiskCard($client, $url, 'stale', '2.0 MB');

        $this->heartbeat($client, 98, 'critical');
        $retry = $next->modify('+61 seconds');
        self::assertSame('success', $scheduler->runNow('core.disk_scan', 'system', 'core.disk_scan', $retry)->status);
        $third = $jobs->findActiveByTypeAndPayloadField('instance.disk.scan', 'instance_id', (string) $id);
        self::assertNotNull($third);
        self::assertNotSame($second->getId(), $third->getId());
        $this->reportUsage($client, $third, $retry, '3145728');
        $this->assertDiskCard($client, $url, 'current', '3.0 MB');
        self::assertSame('skipped', $scheduler->runNow('core.disk_scan', 'system', 'core.disk_scan', $retry->modify('+10 minutes'))->status);
    }

    #[WithEnvironmentVariable('APP_ENCRYPTION_KEYS', 'v1:dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHQ=')]
    #[WithEnvironmentVariable('ACTIVE_ENCRYPTION_KEY_ID', 'v1')]
    #[TestWith([GameserverStorageMode::Shared, 'reflink'])]
    #[TestWith([GameserverStorageMode::Auto, 'auto'])]
    public function testExclusiveDiskUsageNeverReplacesTheLogicalQuota(GameserverStorageMode $storageMode, string $expectedScanMode): void
    {
        $this->seedSite();
        $client = self::createClient();
        $client->disableReboot();
        $instance = $this->seedInstance();
        $id = $instance->getId();
        self::assertNotNull($id);
        $node = $instance->getNode();
        $node->setSecretPayload(self::getContainer()->get(EncryptionServiceInterface::class)->encrypt(self::SECRET));
        $node->setDiskScanIntervalSeconds(60);
        $instance->setInstanceBaseDir('/srv/games');
        $instance->setInstallPath('/srv/games/customer/game');
        $instance->setDiskLimitBytes(128 * 1024 ** 3);
        $instance->setStorageMode($storageMode);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->heartbeat($client, 40, 'ok');

        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => 'instance-customer@example.test', 'password' => 'P@ssw0rd!']);
        $url = '/instances/'.$id.'/disk-usage';
        $now = new \DateTimeImmutable();
        $scheduler = self::getContainer()->get(CentralSchedulerRunner::class);
        $jobs = self::getContainer()->get(JobRepositoryInterface::class);
        self::assertSame('success', $scheduler->runNow('core.disk_scan', 'system', 'core.disk_scan', $now)->status);
        $first = $jobs->findActiveByTypeAndPayloadField('instance.disk.scan', 'instance_id', (string) $id);
        self::assertNotNull($first);
        self::assertSame($expectedScanMode, $first->getPayload()['disk_usage_mode']);

        $this->reportUsage($client, $first, $now, '80530636800', 'reflink', '1073741824');
        $this->assertDiskCard($client, $url, 'current', '1.0 GB', showsMeter: false);
        $this->assertStoredUsage($id, 1073741824, true);
        $list = $client->request('GET', '/instances/disk-usage')->filterXPath('//*[@data-disk-measurement]');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('1.0 GB', $list->text());
        self::assertStringNotContainsString('75.0 GB', $list->text());
        $dashboard = $client->request('GET', '/dashboard')->filterXPath('//p[@class="pm-music-usage"]');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('1.0 GB', $dashboard->text());
        self::assertStringNotContainsString('75.0 GB', $dashboard->text());

        $this->reportUsage($client, $this->newScanJob($first), $now->modify('+1 second'), '80530636800', 'reflink', '0');
        $this->assertDiskCard($client, $url, 'current', '0 B', showsMeter: false);
        $this->assertStoredUsage($id, 0, true);

        $this->reportUsage($client, $this->newScanJob($first), $now->modify('+2 seconds'), '-1');
        $this->assertDiskCard($client, $url, 'stale', '0 B', showsMeter: false);

        $this->reportUsage($client, $this->newScanJob($first), $now->modify('+3 seconds'), '80530636800');
        $this->assertDiskCard($client, $url, 'unknown', showsMeter: false);
        $this->assertStoredUsage($id, null, true);

        $this->reportUsage($client, $this->newScanJob($first), $now->modify('+4 seconds'), '80530636800', 'dedicated');
        if ($storageMode === GameserverStorageMode::Shared) {
            $this->assertDiskCard($client, $url, 'unknown', showsMeter: false);
        } else {
            $this->assertDiskCard($client, $url, 'current', '75.0 GB');
        }
        $this->assertStoredUsage($id, null, false);

        $this->reportUsage($client, $this->newScanJob($first), $now->modify('+5 seconds'), '80530636800', 'reflink', '1073741824');
        $this->loginAsRole($client, 'superadmin');
        $adminTable = $client->request('GET', '/admin/instances/table')->filterXPath('//*[@id="instances-table"]');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('1.0 GB', $adminTable->text());
        self::assertStringNotContainsString('75.0 GB', $adminTable->text());
    }

    private function assertStoredUsage(int $instanceId, ?int $exclusiveBytes, bool $isReflink): void
    {
        $instance = self::getContainer()->get(InstanceRepositoryInterface::class)->find($instanceId);
        self::assertNotNull($instance);
        self::assertSame(80530636800, $instance->getDiskUsedBytes());
        self::assertSame($exclusiveBytes, $instance->getDiskExclusiveBytes());
        self::assertSame($isReflink, $instance->isDiskMeasuredWithReflink());
    }

    private function assertDiskCard(KernelBrowser $client, string $url, string $state, ?string $value = null, bool $showsMeter = true): void
    {
        $card = $client->request('GET', $url)->filterXPath('//*[@data-disk-measurement]');
        self::assertResponseIsSuccessful();
        self::assertSame($state, $card->attr('data-disk-measurement'));
        if ($value !== null) {
            self::assertStringContainsString($value, $card->text());
        }
        self::assertCount($showsMeter && $value !== null ? 1 : 0, $card->filterXPath('.//meter'));
    }

    private function newScanJob(Job $firstScan): Job
    {
        $job = new Job('instance.disk.scan', $firstScan->getPayload());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($job);
        $entityManager->flush();

        return $job;
    }

    private function reportUsage(KernelBrowser $client, Job $job, \DateTimeImmutable $completedAt, string $bytes, ?string $mode = null, ?string $exclusiveBytes = null): void
    {
        $job->lock(self::NODE, 'disk-test-lock', $completedAt->modify('+10 minutes'));
        $job->claim(self::NODE, $completedAt);
        $job->transitionTo(JobStatus::Claimed);
        $job->transitionTo(JobStatus::Running);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $id = $job->getId();
        $output = ['used_bytes' => $bytes];
        if ($mode !== null) {
            $output['disk_usage_mode'] = $mode;
        }
        if ($exclusiveBytes !== null) {
            $output['exclusive_bytes'] = $exclusiveBytes;
        }
        $this->postAsAgent($client, '/api/v1/agent/jobs/'.$id.'/result', [
            'job_id' => $id,
            'status' => 'success',
            'output' => $output,
            'completed_at' => $completedAt->format(DATE_RFC3339),
        ]);
    }

    private function heartbeat(KernelBrowser $client, int $diskPercent, string $status): void
    {
        $this->postAsAgent($client, '/api/v1/agent/heartbeat', [
            'version' => 'test',
            'stats' => ['os' => 'linux', 'metrics' => ['disk' => ['percent' => $diskPercent]]],
        ]);
        self::assertSame($status, self::getContainer()->get(AgentRepositoryInterface::class)->find(self::NODE)?->getStatus());
    }

    private function postAsAgent(KernelBrowser $client, string $path, array $payload): void
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        $nonce = bin2hex(random_bytes(16));
        $now = time();
        $timestamp = gmdate(DATE_RFC3339, $now);
        $signature = hash_hmac('sha256', AgentSignatureVerifier::buildSignaturePayload(self::NODE, 'POST', $path, $timestamp, $nonce, $body), self::SECRET);
        $base64 = static fn (string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $container = self::getContainer();
        $claims = ['iss' => $container->getParameter('app.agent_jwt_issuer'), 'aud' => $container->getParameter('app.agent_jwt_audience'), 'sub' => self::NODE, 'iat' => $now, 'exp' => $now + 60, 'jti' => $nonce];
        $token = $base64('{"alg":"HS256"}').'.'.$base64(json_encode($claims, JSON_THROW_ON_ERROR));
        $token .= '.'.$base64(hash_hmac('sha256', $token, self::SECRET, true));
        $client->request('POST', $path, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_AGENT_ID' => self::NODE,
            'HTTP_X_TIMESTAMP' => $timestamp,
            'HTTP_X_NONCE' => $nonce,
            'HTTP_X_SIGNATURE' => $signature,
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ], content: $body);
        self::assertResponseIsSuccessful();
    }
}
