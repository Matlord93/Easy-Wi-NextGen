<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Application\GameTemplateSeedCatalog;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\PanelAdmin\Application\AdminPermissionGroups;
use Doctrine\ORM\EntityManagerInterface;

final class AdminInstancesUiRefactorSmokeTest extends AbstractWebTestCase
{
    public function testAdminInstancesLegacyRouteLoadsWithActions(): void
    {
        putenv('APP_UI_REFACTOR_FLAGS=');
        putenv('APP_UI_REFACTOR_INSTANCES=0');

        $this->seedSite();
        $instance = $this->seedInstance();
        $instance->setServerName('Smoke Hostname');
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->flush();
        static::ensureKernelShutdown();
        $client = static::createClient();
        $this->loginAsRole($client, 'admin');

        $client->request('GET', '/admin/instances');
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('id="instances-table"', $html);
        self::assertStringContainsString('/admin/instances/provision', $html);

        $client->request('GET', '/admin/instances/table');
        self::assertResponseIsSuccessful();
        $table = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Kunde-Einstellungen', $table);
        self::assertStringContainsString('Smoke Hostname', $table);
        self::assertStringContainsString('hx-post="/admin/instances/', $table);
        self::assertStringNotContainsString('data-instance-shared-storage', $table);

        $form = $client->request('GET', '/admin/instances/provision');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $form->filterXPath('//input[@name="gameserver_storage_mode"]'));
    }

    public function testAdminInstancesRefactorRouteLoadsWithCoreActions(): void
    {
        putenv('APP_UI_REFACTOR_FLAGS=instances');
        putenv('APP_UI_REFACTOR_INSTANCES=1');

        $this->seedSite();
        $instance = $this->seedInstance();
        $instance->setServerName('Refactor Hostname');
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->flush();
        static::ensureKernelShutdown();
        $client = static::createClient();
        $this->loginAsRole($client, 'admin');

        $client->request('GET', '/admin/instances');
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('id="instances-table"', $html);
        self::assertStringContainsString('/admin/instances/provision', $html);

        $client->request('GET', '/admin/instances/table');
        self::assertResponseIsSuccessful();
        $table = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Kunde-Einstellungen', $table);
        self::assertStringContainsString('Refactor Hostname', $table);
        self::assertStringContainsString('hx-post="/admin/instances/', $table);
    }

    public function testDirectCreationRequiresOptInAndAReportedDirectoryForSharedStorage(): void
    {
        $this->seedSite();
        $client = static::createClient();
        $this->loginAsRole($client, 'admin');
        $legacy = $this->seedInstance();
        $legacy->setSharedStorageEnabled(true);
        $template = $legacy->getTemplate();
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'cs2');
        self::assertNotNull($seed);
        $template->setGameKey('cs2');
        $template->setSteamAppId($seed['steam_app_id']);
        $template->setSniperProfile($seed['sniper_profile']);
        $template->setInstallCommand($seed['install_command']);
        $template->setUpdateCommand($seed['update_command']);
        $template->setStartParams($seed['start_params']);
        $template->setSupportedOs(['linux']);
        $legacy->getNode()->setMetadata(['instance_base_dirs' => ['/srv/game-builds', '/srv/full-installs']]);
        $legacy->getNode()->recordHeartbeat(['os' => 'linux'], '1.0.0', null, metadata: [
            'os' => 'linux',
            'gameserver_depot_cache' => true,
            'gameserver_depot_source1' => true,
            'gameserver_depot_reflink_dirs' => ['/srv/game-builds'],
            'gameserver_depot_non_reflink_dirs' => ['/srv/game-builds/ext4'],
        ]);
        $smallSeed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'hl2dm');
        self::assertNotNull($smallSeed);
        $small = new Template('hl2dm', 'Half-Life 2: Deathmatch', null, 232370, $smallSeed['sniper_profile'], $smallSeed['required_ports'],
            $smallSeed['start_params'], $smallSeed['env_vars'], [], [], [], $smallSeed['install_command'], $smallSeed['update_command'], [], [], supportedOs: ['linux']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($small);
        $em->flush();
        $smallId = $small->getId();

        $form = $client->request('GET', '/admin/instances/provision');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $form->filterXPath('//*[@data-shared-storage-row][@hidden]//input[@name="gameserver_storage_mode"][@disabled]'));
        $reports = $form->filterXPath('//option[@data-shared-storage-directories]')->attr('data-shared-storage-directories');
        self::assertSame([$legacy->getNode()->getId() => [
            'verified' => ['/srv/game-builds'],
            'rejected' => ['/srv/game-builds/ext4'],
            'exact' => false,
        ]], json_decode($reports ?? '', true, flags: JSON_THROW_ON_ERROR));
        self::assertCount(1, $form->filterXPath('//select[@name="template_id"]/option[@value="'.$smallId.'" and not(@data-shared-storage-directories)]'));

        $values = [
            'customer_id' => $legacy->getCustomer()->getId(),
            'template_id' => $template->getId(),
            'node_id' => $legacy->getNode()->getId(),
            'cpu_limit' => '100',
            'ram_limit' => '4096',
            'disk_limit' => '10240',
            'server_name' => 'Shared CS2 from admin',
            'gameserver_storage_mode' => 'shared',
        ];
        $error = $client->request('POST', '/admin/instances', $values + ['instance_base_dir' => '/srv/game-builds-other']);
        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('Shared Storage benötigt', $error->text());
        $error = $client->request('POST', '/admin/instances', $values + ['instance_base_dir' => '/srv/game-builds/ext4']);
        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('Shared Storage benötigt', $error->text());
        $blocked = $client->request('POST', '/admin/instances', array_replace($values, [
            'template_id' => $smallId,
            'instance_base_dir' => '/srv/game-builds',
        ]));
        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('über 5 GB', $blocked->text());
        $client->request('POST', '/admin/instances', $values + [
            'instance_base_dir' => '/srv/game-builds',
            'steam_login_mode' => 'account',
            'steam_account' => 'fixture',
            'steam_password' => 'synthetic',
        ]);
        self::assertResponseStatusCodeSame(400);

        $client->request('POST', '/admin/instances', $values + ['instance_base_dir' => '/srv/game-builds']);
        self::assertResponseStatusCodeSame(303);
        self::assertStringContainsString('install=queued', (string) $client->getResponse()->headers->get('Location'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $created = $em->getRepository(Instance::class)->findOneBy(['serverName' => 'Shared CS2 from admin']);
        self::assertInstanceOf(Instance::class, $created);
        self::assertSame(GameserverStorageMode::Shared, $created->getStorageMode());
        self::assertFalse($created->isSharedStorageEnabled());
        $job = array_find($em->getRepository(Job::class)->findBy(['type' => 'sniper.install']), static fn (Job $job): bool => ($job->getPayload()['instance_id'] ?? null) === (string) $created->getId());
        self::assertInstanceOf(Job::class, $job);
        self::assertSame(
            ['steam_app_id' => '730', 'platforms' => ['linux'], 'require_reflink' => true],
            $job->getPayload()['game_depot_cache'] ?? null,
        );
        self::assertArrayNotHasKey('use_shared_storage', $job->getPayload());

        unset($values['gameserver_storage_mode']);
        $values['server_name'] = 'Dedicated CS2 from admin';
        $client->request('POST', '/admin/instances', $values + ['instance_base_dir' => '/srv/game-builds']);
        self::assertResponseStatusCodeSame(303);
        self::assertStringContainsString('install=queued', (string) $client->getResponse()->headers->get('Location'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $created = $em->getRepository(Instance::class)->findOneBy(['serverName' => 'Dedicated CS2 from admin']);
        self::assertInstanceOf(Instance::class, $created);
        self::assertSame(GameserverStorageMode::Dedicated, $created->getStorageMode());
        self::assertFalse($created->isSharedStorageEnabled());
        $job = array_find($em->getRepository(Job::class)->findBy(['type' => 'sniper.install']), static fn (Job $job): bool => ($job->getPayload()['instance_id'] ?? null) === (string) $created->getId());
        self::assertInstanceOf(Job::class, $job);
        self::assertArrayNotHasKey('game_depot_cache', $job->getPayload());
        self::assertArrayNotHasKey('use_shared_storage', $job->getPayload());

        $list = $client->request('GET', '/admin/instances/table');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $list->filterXPath('//*[@data-instance-shared-storage]'));
    }

    public function testStaffInventoryPaginatesWithoutCredentialsOrManagementActions(): void
    {
        $this->seedSite();
        $older = $this->seedInstance();
        $older->setServerName('Older inventory host');
        $newer = new Instance(
            $older->getCustomer(),
            $older->getTemplate(),
            $older->getNode(),
            100,
            1024,
            10240,
            null,
            InstanceStatus::Running,
            InstanceUpdatePolicy::Manual,
        );
        $newer->setServerName('Recent inventory host');
        $newer->setSteamAccount('inventory-private-steam-account');
        $newer->setInstallPath('/srv/inventory-private-install-path');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($newer);
        $em->flush();

        $admin = $this->createUser('inventory-superadmin@example.test', UserType::Superadmin);
        $staff = $this->createUser('inventory-staff@example.test', UserType::AdminStaff);
        $permissions = self::getContainer()->get(AdminPermissionGroups::class);
        $groupName = 'Inventory '.bin2hex(random_bytes(6));
        $permissions->saveGroup($admin, null, $groupName, [Permission::GamesInventoryRead]);
        $groupId = null;
        foreach ($permissions->groups() as $group) {
            if ($group->getName() === $groupName) {
                $groupId = $group->getId();
                break;
            }
        }
        self::assertNotNull($groupId);
        $permissions->setMemberships($admin, (int) $staff->getId(), [$groupId]);
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);
        static::ensureKernelShutdown();

        $client = static::createClient();
        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
        self::assertResponseRedirects('/admin/staff');

        $page = $client->request('GET', '/admin/instances?limit=1&lang=en');
        self::assertResponseIsSuccessful();
        $row = $page->filterXPath('//table[@data-staff-gameserver-inventory]/tbody/tr');
        self::assertCount(1, $row);
        self::assertStringContainsString('Recent inventory host', $row->text());
        self::assertStringContainsString('Running', $row->text());
        self::assertStringContainsString('1024 MiB', $row->text());
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        $html = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('inventory-private-steam-account', $html);
        self::assertStringNotContainsString('/srv/inventory-private-install-path', $html);
        self::assertStringNotContainsString('/admin/instances/provision', $html);
        self::assertStringNotContainsString('/admin/instances/table', $html);

        $page = $client->click($page->filterXPath('//nav//a[@rel="next"]')->link());
        self::assertResponseIsSuccessful();
        $row = $page->filterXPath('//table[@data-staff-gameserver-inventory]/tbody/tr');
        self::assertCount(1, $row);
        self::assertStringContainsString('Older inventory host', $row->text());
        self::assertCount(1, $page->filterXPath('//nav//a[@rel="prev"]'));

        $client->request('GET', '/admin/instances/table');
        self::assertResponseStatusCodeSame(403);
    }
}
