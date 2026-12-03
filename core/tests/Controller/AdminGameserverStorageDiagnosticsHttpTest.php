<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\JobResult;
use App\Module\Core\Domain\Enum\JobResultStatus;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Module\Gameserver\Application\GameserverStorageDiagnostics;
use Doctrine\ORM\EntityManagerInterface;

final class AdminGameserverStorageDiagnosticsHttpTest extends AbstractWebTestCase
{
    private const string SETTINGS = '/admin/settings?tab=gameserver';
    private const string CHECK = '/admin/settings/gameserver/storage-check';

    public function testConfiguredNodePathCanBeCheckedAndShowsGuestStorageEvidence(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $this->loginAsRole($client, 'admin');
        $settings = self::getContainer()->get(AppSettingsService::class);
        $previousMode = $settings->getSettings()[AppSettingsService::KEY_JOB_HISTORY_MODE] ?? 'all';
        $settings->updateSettings([AppSettingsService::KEY_JOB_HISTORY_MODE => 'errors']);
        $node = $this->node('gameserver-storage-node', ['/srv/games & data', '/srv/extra']);
        $old = $this->node('old-storage-node', []);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($node);
        $em->persist($old);
        $em->flush();

        $jobIds = [];
        try {
            $page = $client->request('GET', self::SETTINGS);
            self::assertResponseIsSuccessful();
            $form = $page->filterXPath('//*[@id="storage-check"]//form');
            self::assertSame(self::CHECK, $form->attr('action'));
            self::assertCount(1, $page->filterXPath('//*[@id="storage-check"]//a[@href="/admin/settings/gameserver/storage-guide"]'));
            self::assertStringContainsString('old-storage-node', $page->filterXPath('//*[@id="storage-check"]//details')->text());
            $token = $form->filterXPath('.//input[@name="_token"]')->attr('value');
            $target = $form->filterXPath('.//option[normalize-space(.)="/srv/games & data"]')->attr('value');
            self::assertNotNull($token);
            self::assertNotNull($target);

            $client->request('POST', self::CHECK, ['target' => $target]);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', self::CHECK, [
                'target' => json_encode(['node' => $node->getId(), 'path' => '/srv/games & data/unconfigured'], JSON_THROW_ON_ERROR),
                '_token' => $token,
            ]);
            self::assertResponseStatusCodeSame(400);
            $client->request('POST', self::CHECK, [
                'target' => json_encode(['node' => $old->getId(), 'path' => '/srv/games & data'], JSON_THROW_ON_ERROR),
                '_token' => $token,
            ]);
            self::assertResponseStatusCodeSame(409);

            $client->request('POST', self::CHECK, ['target' => $target, '_token' => $token]);
            self::assertResponseStatusCodeSame(303);
            $location = $client->getResponse()->headers->get('Location') ?? '';
            self::assertMatchesRegularExpression('~^/admin/settings\?tab=gameserver&storage_probe=[a-f0-9]{32}#storage-check$~D', $location);
            $jobId = substr($location, strlen(self::SETTINGS.'&storage_probe='), 32);
            $jobIds[] = $jobId;
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $job = $em->find(Job::class, $jobId);
            self::assertInstanceOf(Job::class, $job);
            self::assertSame(GameserverStorageDiagnostics::JOB_TYPE, $job->getType());
            self::assertSame(['agent_id' => $node->getId(), 'path' => '/srv/games & data'], $job->getPayload());

            (new \ReflectionProperty(Job::class, 'createdAt'))->setValue($job, new \DateTimeImmutable('-30 seconds'));
            for ($i = 0; $i < 41; ++$i) {
                $other = new Job(GameserverStorageDiagnostics::JOB_TYPE, ['agent_id' => 'different-node', 'path' => '/srv/other']);
                $em->persist($other);
                $jobIds[] = $other->getId();
            }
            $em->flush();
            $client->request('POST', self::CHECK, ['target' => $target, '_token' => $token]);
            self::assertResponseRedirects($location, 303);

            $crawler = $client->request('GET', $location);
            self::assertResponseIsSuccessful();
            self::assertSame(self::CHECK.'/'.$jobId, $crawler->filterXPath('//*[@id="gameserver-storage-probe-result"]')->attr('hx-get'));
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $job = $em->find(Job::class, $jobId);
            self::assertInstanceOf(Job::class, $job);
            $job->transitionTo(JobStatus::Running);
            $job->transitionTo(JobStatus::Succeeded);
            $em->persist(new JobResult($job, JobResultStatus::Succeeded, [
                'path' => '/srv/games & data',
                'mount_point' => '/srv',
                'filesystem' => 'ext4',
                'device_source' => '/dev/vdb1',
                'virtualization' => 'kvm',
                'storage_scope' => 'guest',
                'software_raid' => 'none_detected',
                'hardware_raid' => 'unknown',
                'reflink' => 'unsupported',
                'atomic_exchange' => 'passed',
                'depot_cache_supported' => 'true',
                'builder_access' => 'passed',
                'probe_reason' => 'reflink_unsupported',
                'backing_devices' => '[{"device":"/dev/vdb1","type":"partition","parents":["/dev/vdb"]}]',
            ]));
            $em->flush();

            $result = $client->request('GET', self::CHECK.'/'.$jobId, [], [], ['HTTP_HX_REQUEST' => 'true']);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control') ?? '');
            self::assertNull($result->filterXPath('//*[@id="gameserver-storage-probe-result"]')->attr('hx-get'));
            self::assertCount(1, $result->filterXPath('//*[@id="gameserver-storage-probe-result"]//*[contains(@class, "ui-badge--warning")]'));
            self::assertStringContainsString('kvm', $result->text());
            self::assertStringContainsString('/dev/vdb1', $result->filterXPath('//tbody')->text());
            self::assertStringContainsString('/dev/vdb', $result->filterXPath('//tbody')->text());

            $client->request('POST', self::CHECK, [
                'target' => json_encode(['node' => $node->getId(), 'path' => '/srv/extra'], JSON_THROW_ON_ERROR),
                '_token' => $token,
            ]);
            self::assertResponseStatusCodeSame(303);
            $btrfsLocation = $client->getResponse()->headers->get('Location') ?? '';
            $btrfsJobId = substr($btrfsLocation, strlen(self::SETTINGS.'&storage_probe='), 32);
            $jobIds[] = $btrfsJobId;
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $btrfsJob = $em->find(Job::class, $btrfsJobId);
            self::assertInstanceOf(Job::class, $btrfsJob);
            $btrfsJob->transitionTo(JobStatus::Running);
            $btrfsJob->transitionTo(JobStatus::Succeeded);
            $em->persist(new JobResult($btrfsJob, JobResultStatus::Succeeded, [
                'path' => '/srv/extra',
                'filesystem' => 'btrfs',
                'reflink' => 'passed',
                'atomic_exchange' => 'passed',
                'depot_cache_supported' => 'true',
                'builder_access' => 'passed',
                'probe_reason' => 'ok',
                'btrfs_membership' => 'complete',
                'btrfs_devices' => '["/dev/vdc","/dev/vdd"]',
                'btrfs_profiles' => '{"mixed":["raid1"]}',
            ]));
            $em->flush();
            $btrfsResult = $client->request('GET', self::CHECK.'/'.$btrfsJobId, [], [], ['HTTP_HX_REQUEST' => 'true']);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $btrfsResult->filterXPath('//*[@id="gameserver-storage-probe-result"]//*[contains(@class, "ui-badge--success")]'));
            self::assertStringContainsString('/dev/vdc, /dev/vdd', $btrfsResult->text());
            self::assertStringContainsString('raid1', $btrfsResult->text());
            $client->request('GET', '/admin/settings/gameserver/storage-guide');
            self::assertResponseIsSuccessful();
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            foreach ($jobIds as $id) {
                $em->getConnection()->delete('job_results', ['job_id' => $id]);
                $em->getConnection()->delete('jobs', ['id' => $id]);
            }
            self::getContainer()->get(AppSettingsService::class)->updateSettings([AppSettingsService::KEY_JOB_HISTORY_MODE => $previousMode]);
        }
    }

    public function testCustomerCannotStartOrReadStorageDiagnostics(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $this->loginAsRole($client, 'customer');
        $client->request('POST', self::CHECK, ['_token' => 'invalid']);
        self::assertContains($client->getResponse()->getStatusCode(), [401, 403]);
        $client->request('GET', self::CHECK.'/'.str_repeat('a', 32));
        self::assertContains($client->getResponse()->getStatusCode(), [401, 403]);
    }

    /** @param list<string> $paths */
    private function node(string $id, array $paths): Agent
    {
        $node = new Agent($id, ['key_id' => 'fixture', 'nonce' => 'fixture', 'ciphertext' => 'fixture']);
        $node->recordHeartbeat(['os' => 'linux'], 'v1', '192.0.2.10', metadata: [
            'os' => 'linux',
            'gameserver_storage_diagnostics' => $paths !== [],
            'gameserver_storage_diagnostics_dirs' => $paths,
        ]);

        return $node;
    }
}
