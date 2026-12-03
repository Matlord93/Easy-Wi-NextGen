<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Application\GameTemplateSeedCatalog;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\GameserverDepotCache;
use App\Module\Gameserver\Application\Scheduler\GameserverDepotRefreshScheduleHandler;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;

final class AdminGameserverDepotSchedulesHttpTest extends AbstractWebTestCase
{
    public function testAdminSchedulesDailyRefreshForEligibleSharedGameservers(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $this->loginAsRole($client, 'admin');
        $previousSettings = array_intersect_key(self::getContainer()->get(AppSettingsService::class)->getSettings(), [
            AppSettingsService::KEY_GAMESERVER_DEPOT_CHECK_ENABLED => true,
            AppSettingsService::KEY_GAMESERVER_DEPOT_CHECK_TIME => true,
            AppSettingsService::KEY_GAMESERVER_DEPOT_AUTO_APPLY => true,
        ]);
        $path = '/admin/settings';
        $page = $client->request('GET', $path.'?tab=gameserver');
        self::assertResponseIsSuccessful();
        $form = $page->filterXPath('//form[@action="/admin/settings" and input[@name="_token"]]');
        $token = $form->filterXPath('//input[@name="_token"]')->attr('value');
        self::assertNotNull($token);
        $settings = array_replace($form->form()->getPhpValues(), [
            'tab' => 'gameserver',
            'gameserver_depot_check_enabled' => '1',
            'gameserver_depot_auto_apply' => '1',
        ]);
        unset($settings['_token'], $settings['gameserver_depot_check_time']);

        $client->request('POST', $path, $settings + ['gameserver_depot_check_time' => '04:15']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', $path, $settings + ['gameserver_depot_check_time' => '25:00', '_token' => $token]);
        self::assertResponseStatusCodeSame(400);
        $client->request('POST', $path, $settings + ['gameserver_depot_check_time' => '04:15', '_token' => $token]);
        self::assertResponseRedirects('/admin/settings?saved=1&tab=gameserver');

        $schedulePage = $client->request('GET', '/admin/schedules');
        self::assertResponseIsSuccessful();
        $scheduleType = GameserverDepotRefreshScheduleHandler::TYPE;
        $manualForm = $schedulePage->filterXPath('//form[@action="/admin/schedules/run-now" and input[@value="'.$scheduleType.'"]]');
        $scheduleToken = $manualForm->filterXPath('//input[@name="_token"]')->attr('value');
        self::assertNotNull($scheduleToken);
        self::assertStringContainsString('15 4 * * *', $schedulePage->text());

        $now = new \DateTimeImmutable('2024-06-02 04:17:00', new \DateTimeZone('UTC'));
        $cacheKey = $scheduleType.'.'.$now->format('Y-m-d');
        $cache = self::getContainer()->get(CacheItemPoolInterface::class);
        $cache->deleteItem($cacheKey);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $owner = $this->createUser('scheduled-depot-update@example.test', UserType::Customer);
        $node = new Agent('scheduled-depot-node', ['test-secret' => 'fixture']);
        $metadata = [
            'os' => 'linux',
            GameserverDepotCache::CAPABILITY => true,
            GameserverDepotCache::SOURCE1_CAPABILITY => true,
            'gameserver_depot_reflink_dirs' => ['/srv/games'],
        ];
        $node->recordHeartbeat(['os' => 'linux'], 'v1', '192.0.2.10', metadata: $metadata);
        $lateNode = new Agent('late-depot-node', ['test-secret' => 'fixture']);
        $lateNode->recordHeartbeat(['os' => 'linux'], 'v1', '192.0.2.11', metadata: $metadata);
        $lastHeartbeatAt = new \ReflectionProperty(Agent::class, 'lastHeartbeatAt');
        $lastHeartbeatAt->setValue($node, $now);
        $lastHeartbeatAt->setValue($lateNode, $now->modify('-1 hour'));
        $command = 'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 730 +quit';
        $template = new Template('cs2', 'CS2', null, 730, 'steam', [], 'cs2.sh', [['key' => 'STEAM_LOGIN', 'value' => 'anonymous']], [], [], [],
            str_replace(' +quit', ' validate +quit', $command), $command, [], [], supportedOs: ['linux']);
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $row): bool => $row['game_key'] === 'l4d2');
        self::assertNotNull($seed);
        $source1Template = new Template('l4d2', 'Left 4 Dead 2', null, 222860, 'steam', [], 'l4d2.sh', [['key' => 'STEAM_LOGIN', 'value' => 'anonymous']], [], [], [],
            $seed['install_command'], $seed['update_command'], [], [], supportedOs: ['linux']);
        $shared = new Instance($owner, $template, $node, 100, 4096, 50, null, InstanceStatus::Running);
        $dedicated = new Instance($owner, $template, $node, 100, 4096, 50, null, InstanceStatus::Stopped);
        $source1Shared = new Instance($owner, $source1Template, $node, 100, 4096, 50, null, InstanceStatus::Stopped);
        $lateShared = new Instance($owner, $template, $lateNode, 100, 4096, 50, null, InstanceStatus::Stopped);
        $shared->setStorageMode(GameserverStorageMode::Shared);
        $dedicated->setStorageMode(GameserverStorageMode::Dedicated);
        $source1Shared->setStorageMode(GameserverStorageMode::Shared);
        $lateShared->setStorageMode(GameserverStorageMode::Shared);
        foreach ([$shared, $dedicated, $source1Shared, $lateShared] as $index => $instance) {
            $instance->setInstallPath('/srv/games/tenant-'.$index.'/instance');
            $instance->setInstanceBaseDir('/srv/games');
            $instance->setInstalledBuildId('12345');
        }
        foreach ([$node, $lateNode, $template, $source1Template, $shared, $dedicated, $source1Shared, $lateShared] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        $handler = self::getContainer()->get(GameserverDepotRefreshScheduleHandler::class);
        $jobIds = [];
        try {
            self::assertSame('skipped', $handler->runDue($now->modify('-3 minutes'))->status);
            $due = $handler->runDue($now);
            self::assertSame('success', $due->status);
            $jobIds = $due->createdJobIds;
            self::assertCount(2, $jobIds);
            $expected = [
                [(string) $shared->getId(), '730', ['linux']],
                [(string) $source1Shared->getId(), '222860', ['windows', 'linux']],
            ];
            foreach ($jobIds as $index => $jobId) {
                $job = $em->find(Job::class, $jobId);
                self::assertNotNull($job);
                self::assertSame(GameserverDepotRefreshScheduleHandler::JOB_TYPE, $job->getType());
                $payload = $job->getPayload();
                [$instanceId, $steamApp, $platforms] = $expected[$index];
                self::assertSame($instanceId, $payload['instance_id']);
                self::assertSame($node->getId(), $payload['agent_id']);
                self::assertSame('12345', $payload['installed_build_id']);
                self::assertSame($steamApp, $payload['steam_app_id']);
                self::assertSame($platforms, $payload['game_depot_cache']['platforms']);
                self::assertTrue($payload['game_depot_auto_apply']);
                self::assertArrayNotHasKey('env_vars', $payload);
                self::assertArrayNotHasKey('install_command', $payload);
            }
            self::assertSame('skipped', $handler->runDue($now)->status);
            self::assertSame('skipped', $handler->runNow('system', $scheduleType, $now)->status);

            foreach ($jobIds as $jobId) {
                $job = $em->find(Job::class, $jobId);
                self::assertInstanceOf(Job::class, $job);
                $job->transitionTo(JobStatus::Running);
                $job->transitionTo(JobStatus::Succeeded);
            }
            $later = $now->modify('+1 minute');
            $lastHeartbeatAt->setValue($lateNode, $later);
            $em->flush();
            $caughtUp = $handler->runDue($later);
            array_push($jobIds, ...$caughtUp->createdJobIds);
            self::assertSame('success', $caughtUp->status);
            self::assertCount(1, $caughtUp->createdJobIds);
            $lateJob = $em->find(Job::class, $caughtUp->createdJobIds[0]);
            self::assertInstanceOf(Job::class, $lateJob);
            self::assertSame((string) $lateShared->getId(), $lateJob->getPayload()['instance_id']);
            self::assertSame($lateNode->getId(), $lateJob->getPayload()['agent_id']);
            self::assertSame('skipped', $handler->runDue($later)->status);

            $manual = ['type' => $scheduleType, 'source' => 'system', 'id' => $scheduleType];
            $client->request('POST', '/admin/schedules/run-now', $manual);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/admin/schedules/run-now', $manual + ['_token' => $scheduleToken]);
            self::assertResponseRedirects('/admin/schedules');
            $client->request('POST', '/admin/schedules/toggle', $manual + ['enabled' => '0']);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/admin/schedules/toggle', $manual + ['enabled' => '0', '_token' => $scheduleToken]);
            self::assertResponseRedirects('/admin/schedules');
            self::assertFalse(self::getContainer()->get(AppSettingsService::class)->getSettings()[AppSettingsService::KEY_GAMESERVER_DEPOT_CHECK_ENABLED]);
        } finally {
            $cache->deleteItem($cacheKey);
            foreach ($jobIds as $jobId) {
                self::getContainer()->get(EntityManagerInterface::class)->getConnection()->delete('jobs', ['id' => $jobId]);
            }
            self::getContainer()->get(AppSettingsService::class)->updateSettings($previousSettings);
        }
    }
}
