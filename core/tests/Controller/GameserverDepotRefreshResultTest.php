<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Extension\Event\JobAfterResultEvent;
use App\Module\Core\Application\GameTemplateSeedCatalog;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\InvoicePreferences;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\JobResult;
use App\Module\Core\Domain\Entity\Notification;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\JobResultStatus;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Module\Gameserver\Application\GameserverDepotCache;
use App\Module\Gameserver\Application\GameserverDepotRefreshResult;
use App\Module\Gameserver\Application\InstanceJobPayloadBuilder;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\PanelCustomer\UI\Controller\Api\AgentApiController;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class GameserverDepotRefreshResultTest extends AbstractWebTestCase
{
    /** @return array{Instance, EntityManagerInterface, array<string, mixed>} */
    private function fixture(string $gameKey = 'cs2', string $language = 'de'): array
    {
        $this->seedSite();
        $instance = $this->seedInstance();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement('DELETE FROM notifications');
        $em->getConnection()->executeStatement('DELETE FROM jobs');
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $row): bool => $row['game_key'] === $gameKey);
        self::assertNotNull($seed);
        $template = $instance->getTemplate();
        $template->setGameKey($gameKey);
        $template->setSteamAppId($seed['steam_app_id']);
        $template->setSniperProfile($seed['sniper_profile']);
        $template->setSupportedOs(['linux']);
        $template->setInstallCommand($seed['install_command']);
        $template->setUpdateCommand($seed['update_command']);
        $template->setStartParams($seed['start_params']);
        $template->setRequiredPorts($seed['required_ports']);
        $template->setEnvVars([['key' => 'STEAM_LOGIN', 'value' => 'anonymous']]);
        $instance->getNode()->setMetadata([
            'os' => 'linux',
            GameserverDepotCache::CAPABILITY => true,
            GameserverDepotCache::SOURCE1_CAPABILITY => true,
            GameserverDepotCache::NATIVE_CAPABILITY => true,
            GameserverDepotCache::NATIVE_APPS => [
                '258550', '2394010', '1690800', '896660', '380870', '376030', '294420', '403240', '443030',
                'factorio', 'terraria', 'fivem', '1829350', '2278520', 'dayz', 'arma3', 'hytale', 'windrose',
            ],
            GameserverDepotCache::REGISTERED_DIRECTORIES => [
                'dayz' => ['/srv/games'], 'arma3' => ['/srv/games'], 'hytale' => ['/srv/games'], 'windrose' => ['/srv/games'],
            ],
            'gameserver_depot_reflink_dirs' => ['/srv/games'],
        ]);
        $instance->setStorageMode(GameserverStorageMode::Shared);
        $instance->setInstanceBaseDir('/srv/games');
        $instance->setInstallPath('/srv/games/'.$gameKey);
        $instance->setInstalledBuildId('100');
        $em->persist(new \App\Module\Core\Domain\Entity\InstanceSftpCredential($instance, 'depot-test', ['key_id' => 'v1', 'nonce' => 'test', 'ciphertext' => 'test']));
        $preference = $em->getRepository(InvoicePreferences::class)->findOneBy(['customer' => $instance->getCustomer()]) ?? new InvoicePreferences($instance->getCustomer(), 'de_DE', true, true, 'manual', 'de');
        $preference->setPortalLanguage($language);
        $em->persist($preference);
        self::getContainer()->get(AppSettingsService::class)->updateSettings([AppSettingsService::KEY_GAMESERVER_DEPOT_AUTO_APPLY => false]);
        $em->flush();
        $payload = self::getContainer()->get(InstanceJobPayloadBuilder::class)->buildDepotRefreshPayload($instance);
        self::assertNotNull($payload);

        return [$instance, $em, $payload];
    }

    public function testSuccessfulChangedBuildCreatesOneLocalizedRestartNoticeAndDoesNotActivateBuild(): void
    {
        [$instance, $em, $payload] = $this->fixture();
        $service = self::getContainer()->get(GameserverDepotRefreshResult::class);
        for ($i = 0; $i < 2; ++$i) {
            $job = new Job('sniper.depot.refresh', $payload);
            $em->persist($job);
            $result = new JobResult($job, JobResultStatus::Succeeded, ['build_id' => '200']);
            $em->persist($result);
            $service->completed(new JobAfterResultEvent($job, $result, $instance->getNode()));
            $em->flush();
        }
        $notifications = $em->getRepository(Notification::class)->findBy(['recipient' => $instance->getCustomer()]);
        self::assertCount(1, $notifications);
        self::assertStringContainsString('kontrolliert', $notifications[0]->getBody());
        self::assertSame('/instances/'.$instance->getId().'/overview', $notifications[0]->getActionUrl());
        self::assertSame('100', $instance->getInstalledBuildId());
        self::assertSame(0, $em->getRepository(Job::class)->count(['type' => 'sniper.update']));
    }

    #[DataProvider('stopRequiredAutoApplyScenarios')]
    public function testSaveSensitiveServersOnlyAutoApplyPreparedBuildWhileStopped(string $gameKey, InstanceStatus $status, int $updates, string $notice, string $language = 'de'): void
    {
        [$instance, $em, $payload] = $this->fixture($gameKey, $language);
        $instance->setStatus($status);
        self::getContainer()->get(AppSettingsService::class)->updateSettings([AppSettingsService::KEY_GAMESERVER_DEPOT_AUTO_APPLY => true]);
        $job = new Job('sniper.depot.refresh', $payload + ['game_depot_auto_apply' => true]);
        $em->persist($job);
        $result = new JobResult($job, JobResultStatus::Succeeded, ['build_id' => '200']);
        $em->persist($result);
        self::getContainer()->get(GameserverDepotRefreshResult::class)->completed(new JobAfterResultEvent($job, $result, $instance->getNode()));
        $em->flush();

        self::assertSame($updates, $em->getRepository(Job::class)->count(['type' => 'sniper.update']));
        $notification = $em->getRepository(Notification::class)->findOneBy(['recipient' => $instance->getCustomer()]);
        self::assertNotNull($notification);
        self::assertStringContainsString($notice, $notification->getBody());
        self::assertSame('100', $instance->getInstalledBuildId());
    }

    /** @return iterable<string, array{string, InstanceStatus, int, string, 4?: string}> */
    public static function stopRequiredAutoApplyScenarios(): iterable
    {
        yield 'Palworld running' => ['palworld', InstanceStatus::Running, 0, 'Speichere die Welt im Spiel mit /Save und beende den Server mit /Shutdown'];
        yield 'Palworld running in English' => ['palworld', InstanceStatus::Running, 0, 'Use /Save and then /Shutdown in the game', 'en'];
        yield 'Palworld stopped' => ['palworld', InstanceStatus::Stopped, 1, 'automatisch angewendet'];
        yield 'satisfactory running' => ['satisfactory', InstanceStatus::Running, 0, 'Speichere zuerst den aktuellen Spielstand'];
        yield 'satisfactory stopped' => ['satisfactory', InstanceStatus::Stopped, 1, 'automatisch angewendet'];
        yield 'zomboid running' => ['project_zomboid', InstanceStatus::Running, 0, 'Speichere mit save und beende den Server mit quit'];
        yield 'zomboid stopped' => ['project_zomboid', InstanceStatus::Stopped, 1, 'automatisch angewendet'];
        yield 'ARK running' => ['ark', InstanceStatus::Running, 0, 'Speichere die Welt per RCON mit SaveWorld und beende den Server mit DoExit'];
        yield 'ARK running in English' => ['ark', InstanceStatus::Running, 0, 'Use SaveWorld and then DoExit over RCON', 'en'];
        yield 'ARK stopped' => ['ark', InstanceStatus::Stopped, 1, 'automatisch angewendet'];
        yield '7 Days to Die running' => ['seven_days_to_die', InstanceStatus::Running, 0, 'Speichere mit saveworld und beende den Server mit shutdown'];
        yield '7 Days to Die running in English' => ['seven_days_to_die', InstanceStatus::Running, 0, 'Use saveworld and then shutdown in the server console', 'en'];
        yield '7 Days to Die stopped' => ['seven_days_to_die', InstanceStatus::Stopped, 1, 'automatisch angewendet'];
        yield 'Squad running' => ['squad', InstanceStatus::Running, 0, 'Speichere den Spielstand und beende den Server'];
        yield 'Conan running' => ['conan_exiles', InstanceStatus::Running, 0, 'Speichere den Spielstand und beende den Server'];
        yield 'Factorio stopped' => ['factorio', InstanceStatus::Stopped, 1, 'automatisch angewendet'];
        yield 'Terraria running' => ['terraria', InstanceStatus::Running, 0, 'Speichere den Spielstand und beende den Server'];
        yield 'FiveM stopped' => ['fivem', InstanceStatus::Stopped, 1, 'automatisch angewendet'];
        yield 'DayZ running' => ['dayz', InstanceStatus::Running, 0, 'Speichere den Spielstand und beende den Server'];
        yield 'Arma 3 stopped' => ['arma3', InstanceStatus::Stopped, 1, 'automatisch angewendet'];
        yield 'Hytale running' => ['hytale', InstanceStatus::Running, 0, 'Speichere den Spielstand und beende den Server'];
        yield 'Windrose stopped' => ['windrose', InstanceStatus::Stopped, 1, 'automatisch angewendet'];
        yield 'V Rising stopped' => ['v_rising', InstanceStatus::Stopped, 1, 'automatisch angewendet'];
        yield 'Enshrouded running' => ['enshrouded', InstanceStatus::Running, 0, 'Speichere den Spielstand und beende den Server'];
    }

    public function testOnlyNativeBooleanAutoApplyQueuesVerifiedPreparedBuild(): void
    {
        [$instance, $em, $payload] = $this->fixture();
        self::getContainer()->get(AppSettingsService::class)->updateSettings([AppSettingsService::KEY_GAMESERVER_DEPOT_AUTO_APPLY => true]);
        $payload['game_depot_auto_apply'] = 'true';
        $job = new Job('sniper.depot.refresh', $payload);
        $em->persist($job);
        $result = new JobResult($job, JobResultStatus::Succeeded, ['build_id' => '200']);
        $em->persist($result);
        $service = self::getContainer()->get(GameserverDepotRefreshResult::class);
        $service->completed(new JobAfterResultEvent($job, $result, $instance->getNode()));
        $em->flush();
        self::assertSame(0, $em->getRepository(Job::class)->count(['type' => 'sniper.update']));
        $payload['game_depot_auto_apply'] = true;
        $job = new Job('sniper.depot.refresh', $payload);
        $em->persist($job);
        $result = new JobResult($job, JobResultStatus::Succeeded, ['build_id' => '200']);
        $em->persist($result);
        $service->completed(new JobAfterResultEvent($job, $result, $instance->getNode()));
        $em->flush();
        $update = $em->getRepository(Job::class)->findOneBy(['type' => 'sniper.update']);
        self::assertNotNull($update);
        self::assertSame('200', $update->getPayload()['game_depot_expected_build_id']);
        self::assertSame('100', $update->getPayload()['game_depot_expected_installed_build_id']);
        self::assertArrayNotHasKey('target_build_id', $update->getPayload());
        self::assertSame('100', $instance->getInstalledBuildId());
        // A subsequent refresh must not create another concurrent update.
        $service->completed(new JobAfterResultEvent($job, $result, $instance->getNode()));
        $em->flush();
        self::assertSame(1, $em->getRepository(Job::class)->count(['type' => 'sniper.update']));
    }

    public function testDisabledAutoApplyKeepsReadyNoticeAndLostCapabilitiesSuppressIt(): void
    {
        [$instance, $em, $payload] = $this->fixture('l4d2');
        $payload['game_depot_auto_apply'] = true;
        $service = self::getContainer()->get(GameserverDepotRefreshResult::class);
        $job = new Job('sniper.depot.refresh', $payload);
        $service->completed(new JobAfterResultEvent($job, new JobResult($job, JobResultStatus::Succeeded, ['build_id' => '200']), $instance->getNode()));
        $em->flush();
        self::assertSame(0, $em->getRepository(Job::class)->count(['type' => 'sniper.update']));
        $notifications = $em->getRepository(Notification::class)->findBy(['recipient' => $instance->getCustomer()]);
        self::assertCount(1, $notifications);
        self::assertStringContainsString('kontrolliert', $notifications[0]->getBody());

        self::getContainer()->get(AppSettingsService::class)->updateSettings([AppSettingsService::KEY_GAMESERVER_DEPOT_AUTO_APPLY => true]);
        $metadata = $instance->getNode()->getMetadata();
        unset($metadata[GameserverDepotCache::SOURCE1_CAPABILITY]);
        $instance->getNode()->setMetadata($metadata);
        $job = new Job('sniper.depot.refresh', $payload);
        $service->completed(new JobAfterResultEvent($job, new JobResult($job, JobResultStatus::Succeeded, ['build_id' => '300']), $instance->getNode()));
        $em->flush();
        self::assertSame(0, $em->getRepository(Job::class)->count(['type' => 'sniper.update']));
        self::assertSame($notifications, $em->getRepository(Notification::class)->findBy(['recipient' => $instance->getCustomer()]));
    }

    public function testRegisteredPublisherBuildIsRestrictedToTheReportedPool(): void
    {
        [$instance, , $payload] = $this->fixture('dayz');
        $node = $instance->getNode();
        $depot = self::getContainer()->get(GameserverDepotCache::class);
        $builder = self::getContainer()->get(InstanceJobPayloadBuilder::class);
        self::assertSame(['source' => 'dayz', 'platforms' => ['linux'], 'require_reflink' => true], $payload['game_depot_cache']);
        self::assertTrue($depot->supportsSharedStorage($node, $instance->getTemplate(), '/srv/games/'));
        self::assertFalse($depot->supportsSharedStorage($node, $instance->getTemplate(), '/srv/games/other-pool'));
        $metadata = $node->getMetadata();
        unset($metadata[GameserverDepotCache::REGISTERED_DIRECTORIES]);
        $node->setMetadata($metadata);
        self::assertFalse($depot->supportsSharedStorage($node, $instance->getTemplate(), '/srv/games'));
        self::assertNull($builder->buildDepotRefreshPayload($instance));
    }

    #[TestWith(['v_rising', '1829350'])]
    #[TestWith(['enshrouded', '2278520'])]
    public function testWineSharedBuildRequestsOnlyTheWindowsDepot(string $game, string $appId): void
    {
        [$instance, , $payload] = $this->fixture($game);
        self::assertSame(['steam_app_id' => $appId, 'platforms' => ['windows'], 'require_reflink' => true], $payload['game_depot_cache']);
        $cache = self::getContainer()->get(GameserverDepotCache::class);
        $instance->getTemplate()->setInstallCommand($instance->getTemplate()->getInstallCommand().' && echo custom');
        self::assertFalse($cache->supportsSharedStorage($instance->getNode(), $instance->getTemplate(), '/srv/games'));
    }

    public function testSource1RefreshOnlyAppliesTheCurrentOrderedRecipe(): void
    {
        [$instance, $em, $payload] = $this->fixture('l4d2');
        self::getContainer()->get(AppSettingsService::class)->updateSettings([AppSettingsService::KEY_GAMESERVER_DEPOT_AUTO_APPLY => true]);
        $payload['game_depot_auto_apply'] = true;
        $key = GameserverDepotCache::PAYLOAD_KEY;
        $recipe = ['steam_app_id' => '222860', 'platforms' => ['windows', 'linux'], 'require_reflink' => true];
        self::assertSame($recipe, $payload[$key]);
        $service = self::getContainer()->get(GameserverDepotRefreshResult::class);
        $stale = [
            array_replace($payload, ['steam_app_id' => '730']),
            array_replace($payload, [$key => array_replace($recipe, ['steam_app_id' => '730'])]),
            array_replace($payload, [$key => array_replace($recipe, ['platforms' => ['linux', 'windows']])]),
            array_replace($payload, [$key => array_replace($recipe, ['platforms' => ['first' => 'windows', 'linux']])]),
            array_replace($payload, [$key => array_replace($recipe, ['require_reflink' => 'true'])]),
            array_replace($payload, [$key => $recipe + ['unexpected_option' => true]]),
        ];
        foreach ($stale as $fields) {
            $job = new Job('sniper.depot.refresh', $fields);
            $service->completed(new JobAfterResultEvent($job, new JobResult($job, JobResultStatus::Succeeded, ['build_id' => '200']), $instance->getNode()));
        }
        $em->flush();
        self::assertSame(0, $em->getRepository(Job::class)->count(['type' => 'sniper.update']));
        self::assertSame(0, $em->getRepository(Notification::class)->count(['recipient' => $instance->getCustomer()]));

        // JSON object keys may be reordered in storage, but the platform list may not be.
        $payload[$key] = array_reverse($recipe, preserve_keys: true);
        $job = new Job('sniper.depot.refresh', $payload);
        $service->completed(new JobAfterResultEvent($job, new JobResult($job, JobResultStatus::Succeeded, ['build_id' => '200']), $instance->getNode()));
        $em->flush();
        $update = $em->getRepository(Job::class)->findOneBy(['type' => 'sniper.update']);
        self::assertNotNull($update);
        self::assertSame('200', $update->getPayload()['game_depot_expected_build_id']);
        self::assertSame('100', $update->getPayload()['game_depot_expected_installed_build_id']);
        self::assertSame($recipe, $update->getPayload()[$key]);
        self::assertSame('100', $instance->getInstalledBuildId());
        self::assertSame(1, $em->getRepository(Notification::class)->count(['recipient' => $instance->getCustomer()]));
    }

    public function testRestartOnlyAcceptsBuildMetadataFromActualSharedReflinkResult(): void
    {
        [$instance, $em, $payload] = $this->fixture();
        $instance->setCurrentBuildId('100');
        $instance->setStatus(\App\Module\Core\Domain\Enum\InstanceStatus::Running);
        $controller = self::getContainer()->get(\App\Module\PanelCustomer\UI\Controller\Api\AgentApiController::class);
        $apply = (new \ReflectionMethod($controller, 'applyInstanceUpdatesFromJob'))->getClosure($controller);
        $refresh = new Job('sniper.depot.refresh', $payload);
        $apply($refresh, JobResultStatus::Succeeded, $instance->getNode()->getId(), ['build_id' => '200', 'game_depot_mode' => 'reflink', 'start_script_path' => '/wrong/cache/script'], new \DateTimeImmutable());
        self::assertSame('100', $instance->getInstalledBuildId());
        self::assertNull($instance->getStartScriptPath());
        $job = new Job('instance.restart', $payload);
        foreach ([['build_id' => '200'], ['build_id' => '200', 'game_depot_mode' => 'copy']] as $output) {
            $apply($job, JobResultStatus::Succeeded, $instance->getNode()->getId(), $output, new \DateTimeImmutable());
            self::assertSame('100', $instance->getInstalledBuildId());
        }
        $apply($job, JobResultStatus::Succeeded, $instance->getNode()->getId(), ['build_id' => '200', 'game_depot_mode' => 'reflink'], new \DateTimeImmutable());
        self::assertSame('200', $instance->getInstalledBuildId());
        self::assertSame('200', $instance->getCurrentBuildId());
    }

    /**
     * @param array<string, bool|list<string|int>> $oldAgentCapabilities
     * @param array<string, bool|list<string|int>> $newAgentCapabilities
     */
    #[DataProvider('mandatoryReflinkCapabilities')]
    public function testMandatoryReflinkJobWaitsForCurrentAssignedAgentCapability(string $gameKey, array $oldAgentCapabilities, array $newAgentCapabilities): void
    {
        [$instance, $em, $payload] = $this->fixture($gameKey);
        $node = $instance->getNode();
        $baseMetadata = ['os' => 'linux', 'gameserver_depot_reflink_dirs' => ['/srv/games']];
        $node->setMetadata($baseMetadata + $oldAgentCapabilities);
        $job = new Job('sniper.update', $payload);
        $em->persist($job);
        $em->flush();
        $controller = self::getContainer()->get(\App\Module\PanelCustomer\UI\Controller\Api\AgentApiController::class);
        $dispatch = (new \ReflectionMethod($controller, 'buildJobsResponse'))->getClosure($controller);
        $foreign = new \App\Module\Core\Domain\Entity\Agent('foreign-depot-node', ['key_id' => 'v1', 'nonce' => 'test', 'ciphertext' => 'test']);
        $em->persist($foreign);
        $em->flush();
        $em->getConnection()->transactional(static fn () => $dispatch($foreign));
        self::assertNull($job->getLastErrorCode(), 'An unrelated polling agent cannot alter the job.');
        $response = $em->getConnection()->transactional(static fn () => $dispatch($node));
        self::assertSame([], json_decode((string) $response->getContent(), true)['jobs']);
        self::assertSame(\App\Module\Core\Domain\Enum\JobStatus::Queued, $job->getStatus());
        self::assertSame('gameserver_depot_capability_missing', $job->getLastErrorCode());
        self::assertNull($job->getLockedBy());
        $node->setMetadata($baseMetadata + $newAgentCapabilities);
        $em->flush();
        $response = $em->getConnection()->transactional(static fn () => $dispatch($node));
        self::assertCount(1, json_decode((string) $response->getContent(), true)['jobs']);
        self::assertSame(\App\Module\Core\Domain\Enum\JobStatus::Claimed, $job->getStatus());
        self::assertNull($job->getLastErrorCode());
    }

    #[TestWith(['sniper.install', true])]
    #[TestWith(['sniper.depot.refresh', false])]
    #[TestWith(['sniper.update', true])]
    public function testMandatoryReflinkJobWaitsUntilItsStoragePathsAreVerified(string $jobType, bool $reportsRejectedPath): void
    {
        [$instance, $em, $payload] = $this->fixture('palworld');
        $node = $instance->getNode();
        $verified = $node->getMetadata() ?? [];
        $job = new Job($jobType, $payload);
        $em->persist($job);
        $unverified = $verified;
        if ($reportsRejectedPath) {
            $unverified['gameserver_depot_non_reflink_dirs'] = [$payload['install_path']];
        } else {
            unset($unverified['gameserver_depot_reflink_dirs']);
        }
        $node->recordHeartbeat(['os' => 'linux'], 'changed-storage', null, [], $unverified);
        $em->flush();

        $controller = self::getContainer()->get(AgentApiController::class);
        $dispatch = (new \ReflectionMethod($controller, 'buildJobsResponse'))->getClosure($controller);
        $response = $em->getConnection()->transactional(static fn () => $dispatch($node));

        self::assertSame([], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['jobs']);
        self::assertSame(JobStatus::Queued, $job->getStatus());
        self::assertSame(0, $job->getAttempts());
        self::assertNull($job->getLockedBy());
        self::assertSame('gameserver_depot_capability_missing', $job->getLastErrorCode());
        self::assertStringContainsString('installation directory', (string) $job->getLastError());

        $node->recordHeartbeat(['os' => 'linux'], 'restored-storage', null, [], $verified);
        $em->flush();
        $response = $em->getConnection()->transactional(static fn () => $dispatch($node));

        $dispatched = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['jobs'];
        self::assertSame([$job->getId()], array_column($dispatched, 'id'));
        self::assertSame(JobStatus::Claimed, $job->getStatus());
        self::assertNull($job->getLastErrorCode());
    }

    #[TestWith([null, false])]
    #[TestWith([GameserverStorageMode::Auto, true])]
    #[TestWith([GameserverStorageMode::Dedicated, true])]
    public function testQueuedStandaloneInstallDoesNotSendStaleDepotToAgent(?GameserverStorageMode $mode, bool $requiresReflink): void
    {
        [$instance, $em, $payload] = $this->fixture('cs2');
        $instance->setStorageMode($mode ?? GameserverStorageMode::Auto);
        $payload[GameserverDepotCache::PAYLOAD_KEY]['require_reflink'] = $requiresReflink;
        if ($mode === null) {
            unset($payload['gameserver_storage_mode']);
        } else {
            $payload['gameserver_storage_mode'] = $mode->value;
        }
        $payload['install_command'] = 'steamcmd +app_update 730 validate +quit';
        $payload['shared_runtime_mode'] = 'bind';
        $job = new Job('sniper.install', $payload);
        $em->persist($job);
        $em->flush();

        $controller = self::getContainer()->get(AgentApiController::class);
        $dispatch = (new \ReflectionMethod($controller, 'buildJobsResponse'))->getClosure($controller);
        $response = $em->getConnection()->transactional(static fn () => $dispatch($instance->getNode()));
        $dispatched = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['jobs'];

        self::assertSame([$job->getId()], array_column($dispatched, 'id'));
        self::assertArrayNotHasKey(GameserverDepotCache::PAYLOAD_KEY, $dispatched[0]['payload']);
        self::assertSame('none', $dispatched[0]['payload']['shared_runtime_mode']);
        self::assertSame($payload['install_command'], $dispatched[0]['payload']['install_command']);
    }

    /** @return iterable<string, array{string, array<string, bool|list<string|int>>, array<string, bool|list<string|int>>}> */
    public static function mandatoryReflinkCapabilities(): iterable
    {
        yield 'CS2 needs only the base capability' => ['cs2', [], [GameserverDepotCache::CAPABILITY => true]];
        yield 'Source 1 also needs the Source 1 capability' => ['l4d2', [GameserverDepotCache::CAPABILITY => true], [
            GameserverDepotCache::CAPABILITY => true,
            GameserverDepotCache::SOURCE1_CAPABILITY => true,
        ]];
        yield 'native games need the independent native capability' => ['palworld', [
            GameserverDepotCache::CAPABILITY => true,
            GameserverDepotCache::SOURCE1_CAPABILITY => true,
        ], [
            GameserverDepotCache::CAPABILITY => true,
            GameserverDepotCache::NATIVE_CAPABILITY => true,
        ]];
        $native = [GameserverDepotCache::CAPABILITY => true, GameserverDepotCache::NATIVE_CAPABILITY => true];
        yield 'explicit native list supersedes legacy support' => ['palworld', $native + [GameserverDepotCache::NATIVE_APPS => ['258550']], $native + [GameserverDepotCache::NATIVE_APPS => ['2394010']]];
        yield 'Valheim needs explicit native app support' => ['valheim', $native, $native + [GameserverDepotCache::NATIVE_APPS => ['896660']]];
        yield 'Project Zomboid needs a native string app ID' => ['project_zomboid', $native + [GameserverDepotCache::NATIVE_APPS => [380870]], $native + [GameserverDepotCache::NATIVE_APPS => ['380870']]];
        yield 'ARK needs explicit native app support' => ['ark', $native, $native + [GameserverDepotCache::NATIVE_APPS => ['376030']]];
        yield '7 Days to Die needs explicit native app support' => ['seven_days_to_die', $native, $native + [GameserverDepotCache::NATIVE_APPS => ['294420']]];
        yield 'publisher builds need their own capability rather than a Steam app ID' => [
            'terraria',
            $native + [GameserverDepotCache::NATIVE_APPS => ['105600']],
            $native + [GameserverDepotCache::NATIVE_APPS => ['terraria']],
        ];
    }

    #[TestWith(['rust', '258550'])]
    #[TestWith(['palworld', '2394010'])]
    #[TestWith(['satisfactory', '1690800'])]
    #[TestWith(['valheim', '896660'])]
    #[TestWith(['project_zomboid', '380870'])]
    #[TestWith(['ark', '376030'])]
    #[TestWith(['seven_days_to_die', '294420'])]
    #[TestWith(['squad', '403240'])]
    #[TestWith(['conan_exiles', '443030'])]
    #[TestWith(['terraria', 'terraria'])]
    #[TestWith(['fivem', 'fivem'])]
    #[TestWith(['rust', null, true])]
    #[TestWith(['valheim', null, false, true])]
    #[TestWith(['terraria', null, false, false, true])]
    public function testDispatchDeterminesCurrentNativeRestartProfile(
        string $gameKey,
        ?string $appId,
        bool $changeStartupAfterQueueing = false,
        bool $downgradeAgentAfterQueueing = false,
        bool $rejectInstallationPathAfterQueueing = false,
    ): void
    {
        [$instance, $em, $payload] = $this->fixture($gameKey);
        $restart = new Job('instance.restart', [
            'agent_id' => $payload['agent_id'],
            'instance_id' => $payload['instance_id'],
            'customer_id' => $payload['customer_id'],
            'install_path' => $payload['install_path'],
            'base_dir' => $payload['base_dir'],
            'reason' => 'scheduled_restart',
            GameserverDepotCache::NATIVE_RESTART_KEY => 'queued-invalid-app',
        ]);
        $em->persist($restart);
        $em->flush();

        if ($changeStartupAfterQueueing) {
            $instance->getTemplate()->setStartParams('/opt/custom/start');
            $em->flush();
        }
        if ($downgradeAgentAfterQueueing) {
            $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'previous-native-agent', null, [], [
                GameserverDepotCache::CAPABILITY => true,
                GameserverDepotCache::NATIVE_CAPABILITY => true,
                'gameserver_depot_reflink_dirs' => ['/srv/games'],
            ]);
            $em->flush();
        }
        if ($rejectInstallationPathAfterQueueing) {
            $node = $instance->getNode();
            $node->recordHeartbeat(['os' => 'linux'], 'changed-storage', null, [], array_replace($node->getMetadata() ?? [], [
                'gameserver_depot_non_reflink_dirs' => [$payload['install_path']],
            ]));
            $em->flush();
        }

        $controller = self::getContainer()->get(\App\Module\PanelCustomer\UI\Controller\Api\AgentApiController::class);
        $dispatch = (new \ReflectionMethod($controller, 'buildJobsResponse'))->getClosure($controller);
        $response = $em->getConnection()->transactional(static fn () => $dispatch($instance->getNode()));
        $jobs = json_decode((string) $response->getContent(), true)['jobs'];
        self::assertCount(1, $jobs);
        self::assertSame($restart->getId(), $jobs[0]['id']);
        if ($appId === null) {
            self::assertArrayNotHasKey(GameserverDepotCache::NATIVE_RESTART_KEY, $jobs[0]['payload']);
        } else {
            self::assertSame($appId, $jobs[0]['payload'][GameserverDepotCache::NATIVE_RESTART_KEY]);
        }
    }

    public function testDispatchCancelsNativeUpdateWhenStartupChangesAfterQueueing(): void
    {
        [$instance, $em, $payload] = $this->fixture('palworld');
        $update = new Job('sniper.update', $payload);
        $em->persist($update);
        $em->flush();
        $instance->getTemplate()->setStartParams('/opt/custom/start');
        $em->flush();

        $controller = self::getContainer()->get(\App\Module\PanelCustomer\UI\Controller\Api\AgentApiController::class);
        $dispatch = (new \ReflectionMethod($controller, 'buildJobsResponse'))->getClosure($controller);
        $response = $em->getConnection()->transactional(static fn () => $dispatch($instance->getNode()));
        self::assertSame([], json_decode((string) $response->getContent(), true)['jobs']);
        self::assertSame(\App\Module\Core\Domain\Enum\JobStatus::Cancelled, $update->getStatus());
        self::assertNull($update->getLockedBy());
    }

    public function testDepotRefreshForAnAvailableNodeIsDispatchedPastOtherNodesJobs(): void
    {
        [$instance, $em, $payload] = $this->fixture();
        $createdAt = new \ReflectionProperty(Job::class, 'createdAt');
        $otherNodeJobs = [];
        for ($number = 0; $number < 21; ++$number) {
            $job = new Job('sniper.depot.refresh', array_replace($payload, ['agent_id' => 'offline-node']));
            $createdAt->setValue($job, new \DateTimeImmutable('-1 minute'));
            $em->persist($job);
            $otherNodeJobs[] = $job;
        }
        $expected = new Job('sniper.depot.refresh', $payload);
        $em->persist($expected);
        $em->flush();

        $controller = self::getContainer()->get(\App\Module\PanelCustomer\UI\Controller\Api\AgentApiController::class);
        $dispatch = (new \ReflectionMethod($controller, 'buildJobsResponse'))->getClosure($controller);
        $response = $em->getConnection()->transactional(static fn () => $dispatch($instance->getNode()));
        $jobs = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['jobs'];

        self::assertSame([$expected->getId()], array_column($jobs, 'id'));
        self::assertSame(\App\Module\Core\Domain\Enum\JobStatus::Claimed, $expected->getStatus());
        foreach ($otherNodeJobs as $job) {
            self::assertSame(\App\Module\Core\Domain\Enum\JobStatus::Queued, $job->getStatus());
        }
    }

    public function testPausedDepotJobsLeaveRoomForAgentUpgradeAndBecomeEligibleAfterHeartbeat(): void
    {
        [$instance, $em, $payload] = $this->fixture('terraria');
        $node = $instance->getNode();
        $node->setJobConcurrency(1);
        $compatible = $node->getMetadata();
        $node->setMetadata(['os' => 'linux']);
        $createdAt = new \ReflectionProperty(Job::class, 'createdAt');
        $depotIds = [];
        for ($number = 0; $number < 21; ++$number) {
            $job = new Job('sniper.depot.refresh', $payload);
            $createdAt->setValue($job, new \DateTimeImmutable('-1 minute'));
            $job->recordFailure('gameserver_depot_capability_missing', 'Waiting for updated agent capabilities.');
            $em->persist($job);
            $depotIds[] = $job->getId();
        }
        $ordinary = new Job('agent.diagnostics', ['agent_id' => $node->getId()]);
        $upgrade = new Job('agent.update', ['agent_id' => $node->getId()]);
        $em->persist($ordinary);
        $em->persist($upgrade);
        $em->flush();

        $controller = self::getContainer()->get(AgentApiController::class);
        $dispatch = (new \ReflectionMethod($controller, 'buildJobsResponse'))->getClosure($controller);
        $connection = $em->getConnection();
        $poll = static function () use ($connection, $dispatch, $node): array {
            $response = $connection->transactional(static fn () => $dispatch($node));

            return array_column(json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['jobs'], 'id');
        };

        self::assertSame([$upgrade->getId()], $poll());
        $upgrade->transitionTo(JobStatus::Running);
        $upgrade->transitionTo(JobStatus::Succeeded);
        $em->flush();
        self::assertSame([$ordinary->getId()], $poll());

        $ordinary->transitionTo(JobStatus::Running);
        $ordinary->transitionTo(JobStatus::Succeeded);
        $node->recordHeartbeat([], '2.0.0', null, metadata: $compatible);
        $em->flush();
        $dispatched = $poll();
        self::assertCount(1, $dispatched);
        self::assertContains($dispatched[0], $depotIds);
        $job = $em->find(Job::class, $dispatched[0]);
        self::assertInstanceOf(Job::class, $job);
        self::assertNull($job->getLastErrorCode());
    }

    public function testInternalRefreshCannotAppearInCustomerTasksOrGenericJobStatus(): void
    {
        [$instance, $em, $payload] = $this->fixture();
        $job = new Job('sniper.depot.refresh', $payload);
        $em->persist($job);
        $em->flush();
        $request = \Symfony\Component\HttpFoundation\Request::create('/api/instances/'.$instance->getId().'/tasks');
        $request->attributes->set('current_user', $instance->getCustomer());
        $controller = self::getContainer()->get(\App\Module\Gameserver\UI\Controller\Customer\CustomerInstanceActionApiController::class);
        $response = $controller->listTasksEnvelope($request, $instance->getId());
        self::assertSame([], json_decode((string) $response->getContent(), true)['data']['tasks']);
        $generic = self::getContainer()->get(\App\Module\PanelCustomer\UI\Controller\Customer\CustomerJobApiController::class);
        $find = (new \ReflectionMethod($generic, 'findCustomerJob'))->getClosure($generic);
        try {
            $find($instance->getCustomer(), $job->getId());
            self::fail('Internal refresh job was exposed to its customer.');
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
            self::assertTrue(true);
        }
        $update = new Job('sniper.update', $payload);
        new JobResult($update, JobResultStatus::Succeeded, ['build_id' => '200', 'game_depot_mode' => 'reflink', 'game_depot_root' => '/private/cache']);
        $normalize = (new \ReflectionMethod($generic, 'normalizeJob'))->getClosure($generic);
        $view = $normalize($update);
        self::assertSame('200', $view['result']['output']['build_id']);
        self::assertArrayNotHasKey('game_depot_mode', $view['result']['output']);
        self::assertArrayNotHasKey('game_depot_root', $view['result']['output']);
    }

    public function testFailedUnchangedOrStaleResultsCannotNotifyOrApply(): void
    {
        [$instance, $em, $payload] = $this->fixture();
        $service = self::getContainer()->get(GameserverDepotRefreshResult::class);
        $variants = [
            [$payload, JobResultStatus::Failed, '200'],
            [$payload, JobResultStatus::Succeeded, '100'],
            [array_replace($payload, ['agent_id' => 'another-node']), JobResultStatus::Succeeded, '200'],
            [array_replace($payload, ['customer_id' => '999999']), JobResultStatus::Succeeded, '200'],
            [array_replace($payload, ['template_id' => '999999']), JobResultStatus::Succeeded, '200'],
            [array_replace($payload, ['installed_build_id' => 'stale']), JobResultStatus::Succeeded, '200'],
            [array_replace($payload, ['install_path' => '/different/path']), JobResultStatus::Succeeded, '200'],
            [$payload, JobResultStatus::Succeeded, '<script>'],
        ];
        foreach ($variants as [$fields, $status, $build]) {
            $fields['game_depot_auto_apply'] = true;
            $job = new Job('sniper.depot.refresh', $fields);
            $em->persist($job);
            $result = new JobResult($job, $status, ['build_id' => $build]);
            $em->persist($result);
            $service->completed(new JobAfterResultEvent($job, $result, $instance->getNode()));
        }
        $em->flush();
        self::assertSame(0, $em->getRepository(Notification::class)->count(['recipient' => $instance->getCustomer()]));
        self::assertSame(0, $em->getRepository(Job::class)->count(['type' => 'sniper.update']));
        $instance->setStorageMode(GameserverStorageMode::Dedicated);
        $job = new Job('sniper.depot.refresh', $payload);
        $result = new JobResult($job, JobResultStatus::Succeeded, ['build_id' => '200']);
        $service->completed(new JobAfterResultEvent($job, $result, $instance->getNode()));
        $em->flush();
        self::assertSame(0, $em->getRepository(Notification::class)->count(['recipient' => $instance->getCustomer()]));
    }
}
