<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\AgentOrchestrator\Domain\Entity\AgentJob;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\Ts3Instance;
use App\Module\Core\Domain\Entity\Ts3Node;
use App\Module\Core\Domain\Entity\Ts3VirtualServer;
use App\Module\Core\Domain\Entity\Ts6Instance;
use App\Module\Core\Domain\Entity\Ts6Node;
use App\Module\Core\Domain\Entity\Ts6VirtualServer;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\Ts3DatabaseMode;
use App\Module\Core\Domain\Enum\Ts3InstanceStatus;
use App\Module\Core\Domain\Enum\Ts6InstanceStatus;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;

final class AdminStaffTeamspeakInventoryHttpTest extends AbstractWebTestCase
{
    public function testSeparatePermissionsListStoredStandaloneAndActiveVirtualServersWithoutQueueingSync(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $staff = $this->createUser('staff-teamspeak@example.test', UserType::AdminStaff);
        $customer = $this->createUser('teamspeak-inventory-customer@example.test', UserType::Customer);
        $customerId = EntityIdentifier::require($customer->getId());
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $group = new AccessRole(0, 'TeamSpeak inventory', [Permission::Teamspeak3InventoryRead]);
        $em->persist($group);
        $em->persist(new AccessRoleAssignment($group, $staff));
        $agent = new Agent('staff-teamspeak-inventory-node', ['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'private-agent-ciphertext']);
        $node3 = new Ts3Node('Private TS3 node', $agent, 'https://private-ts3.example.test', 'private-ts3-token', '', '/private/ts3', 'ts3', 'ts3');
        $node6 = new Ts6Node('Private TS6 node', $agent, 'https://private-ts6.example.test', 'private-ts6-token', '', '/private/ts6', 'ts6', 'ts6');
        $standalone3 = new Ts3Instance($customer, $agent, 'TS3 standalone fixture', 9987, 10011, 30033, Ts3DatabaseMode::Mysql, 'private-db.example.test', 3306, 'ts3db', 'private-db-user', null, Ts3InstanceStatus::Running);
        $standalone6 = new Ts6Instance($customer, $agent, 'TS6 standalone fixture', Ts6InstanceStatus::Planned);
        $standalone6->setInstallPath('/private/standalone-ts6');
        $virtual3 = new Ts3VirtualServer($node3, $customerId, 17, 'TS3 virtual fixture');
        $virtual3->setStatus('private-status-detail');
        $virtual3->setPublicHost('private-server.example.test');
        $virtual6 = new Ts6VirtualServer($node6, $customerId, 19, 'TS6 virtual fixture', 72);
        $virtual6->setStatus('stopped');
        $archived3 = new Ts3VirtualServer($node3, $customerId, 20, 'TS3 archived fixture');
        $archived3->archive();
        $archived6 = new Ts6VirtualServer($node6, $customerId, 21, 'TS6 archived fixture', 64);
        $archived6->archive();

        $fixtures = [$agent, $node3, $node6, $standalone3, $standalone6, $virtual3, $virtual6, $archived3, $archived6];
        foreach ($fixtures as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $groupId = EntityIdentifier::require($group->getId());
        $jobCount = $em->getRepository(AgentJob::class)->count([]);

        $settings = self::getContainer()->get(AppSettingsService::class);
        $twoFactorPolicy = [
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
        ];
        $previousPolicy = array_intersect_key($settings->getSettings(), $twoFactorPolicy);
        $settings->updateSettings($twoFactorPolicy);
        $previousModuleStates = [];
        foreach (['ts', 'ts6'] as $module) {
            $setting = $em->find(ModuleSetting::class, $module);
            $previousModuleStates[$module] = $setting?->isEnabled();
            $setting ??= new ModuleSetting($module, '1.0.0', true);
            $setting->setEnabled(true);
            $em->persist($setting);
        }
        $em->flush();

        try {
            $client->request('GET', '/');
            $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertResponseRedirects('/admin/staff');

            $ts3 = $client->request('GET', '/admin/ts3/servers?limit=1&lang=en');
            self::assertResponseIsSuccessful();
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            $ts3Rows = '//table[@data-staff-inventory="admin_ts3_servers_index"]/tbody/tr';
            self::assertCount(1, $ts3->filterXPath($ts3Rows));
            $firstPage = $ts3->filterXPath($ts3Rows)->text();
            $second = $client->click($ts3->filterXPath('//a[@rel="next"]')->link());
            self::assertResponseIsSuccessful();
            self::assertCount(1, $second->filterXPath($ts3Rows));
            self::assertCount(0, $second->filterXPath('//a[@rel="next"]'));
            $pages = $firstPage.' '.$second->filterXPath($ts3Rows)->text();
            foreach (['TS3 standalone fixture', 'Online', 'TS3 virtual fixture', 'Unknown', 'Standalone instance', 'Virtual server'] as $visible) {
                self::assertStringContainsString($visible, $pages);
            }
            foreach ([$customer->getEmail(), 'private-status-detail', 'private-server.example.test', 'private-db.example.test', 'TS3 archived fixture'] as $hidden) {
                self::assertStringNotContainsString($hidden, (string) $ts3->html().(string) $second->html());
            }

            foreach (['/admin/ts6/servers', '/admin/ts3/servers/create', '/admin/voice'] as $forbidden) {
                $client->request('GET', $forbidden);
                self::assertResponseStatusCodeSame(403);
            }
            $client->request('POST', '/admin/ts3/servers/'.$virtual3->getId().'/delete');
            self::assertResponseStatusCodeSame(403);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $storedGroup = $em->find(AccessRole::class, $groupId);
            self::assertInstanceOf(AccessRole::class, $storedGroup);
            $storedGroup->setPermissions([Permission::Teamspeak6InventoryRead]);
            $em->flush();

            $client->request('GET', '/admin/ts3/servers');
            self::assertResponseStatusCodeSame(403);
            $ts6 = $client->request('GET', '/admin/ts6/servers');
            self::assertResponseIsSuccessful();
            $ts6Rows = $ts6->filterXPath('//table[@data-staff-inventory="admin_ts6_servers_index"]/tbody/tr');
            self::assertCount(2, $ts6Rows);
            self::assertStringContainsString('TS6 standalone fixture', $ts6->text());
            self::assertStringContainsString('Planned', $ts6->text());
            $virtualRow = $ts6->filterXPath('//table[@data-staff-inventory="admin_ts6_servers_index"]/tbody/tr[td[contains(., "TS6 virtual fixture")]]');
            self::assertStringContainsString('Offline', $virtualRow->text());
            self::assertSame('72', $virtualRow->filterXPath('//td[last()]')->text());
            foreach (['TS6 archived fixture', 'private-ts6-token', '/private/standalone-ts6', 'private-ts6.example.test', $customer->getEmail()] as $hidden) {
                self::assertStringNotContainsString($hidden, (string) $client->getResponse()->getContent());
            }

            $em = self::getContainer()->get(EntityManagerInterface::class);
            self::assertSame($jobCount, $em->getRepository(AgentJob::class)->count([]));
            $ts6Setting = $em->find(ModuleSetting::class, 'ts6');
            self::assertInstanceOf(ModuleSetting::class, $ts6Setting);
            $ts6Setting->setEnabled(false);
            $em->flush();
            $client->request('GET', '/admin/ts6/servers');
            self::assertResponseStatusCodeSame(404);
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            foreach (array_reverse($fixtures) as $fixture) {
                $id = $fixture->getId();
                $entity = $id !== null ? $em->find($fixture::class, $id) : null;
                if ($entity !== null) {
                    $em->remove($entity);
                }
            }
            foreach ($previousModuleStates as $module => $enabled) {
                $setting = $em->find(ModuleSetting::class, $module);
                if ($setting !== null) {
                    if ($enabled === null) {
                        $em->remove($setting);
                    } else {
                        $setting->setEnabled($enabled);
                    }
                }
            }
            $em->flush();
            self::getContainer()->get(AppSettingsService::class)->updateSettings($previousPolicy);
        }
    }
}
