<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\AgentOrchestrator\Domain\Entity\AgentJob;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Application\SecretsCrypto;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Nodes\Application\Proxmox\ProxmoxApiClient;
use App\Module\Nodes\Domain\Entity\KvmGuestAssignment;
use App\Module\Nodes\Domain\Entity\ProxmoxCluster;
use App\Module\Nodes\Domain\Entity\ProxmoxGuestAssignment;
use App\Module\Nodes\Domain\Proxmox\ProxmoxConnection;
use App\Tests\Support\ProxmoxFixture;
use Doctrine\ORM\EntityManagerInterface;

final class AdminStaffVirtualizationInventoryHttpTest extends AbstractWebTestCase
{
    public function testKvmAndProxmoxHaveIndependentReadOnlyAccessToStoredAssignments(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $staff = $this->createUser('staff-virtualization@example.test', UserType::AdminStaff);
        $customer = $this->createUser('virtualization-inventory-customer@example.test', UserType::Customer);
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $group = new AccessRole(0, 'Virtualization inventory', [Permission::KvmInventoryRead]);
        $em->persist($group);
        $em->persist(new AccessRoleAssignment($group, $staff));
        $node = new Agent('virtualization-inventory-node', ['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'private-agent-ciphertext'], 'KVM inventory host');
        $olderKvm = new KvmGuestAssignment($node, '11111111-1111-4111-8111-111111111111', $customer);
        $newerKvm = new KvmGuestAssignment($node, '22222222-2222-4222-8222-222222222222', $customer);
        $newerKvm->setRootPasswordHandoff(['operation' => 'install', 'expires_at' => time() + 60, 'ciphertext' => 'private-root-handoff']);
        $cluster = new ProxmoxCluster('Proxmox inventory cluster', new ProxmoxConnection('https://pve-private.example.test:8006', 'panel@pve!private-token', 'private-token-secret'), self::getContainer()->get(SecretsCrypto::class));
        $olderProxmox = new ProxmoxGuestAssignment($cluster, 71001, 'qemu', $customer, 'easywi-owned-0123456789abcdef', 'private-backup-storage');
        $newerProxmox = new ProxmoxGuestAssignment($cluster, 71002, 'lxc', $customer, 'easywi-owned-fedcba9876543210', 'private-backup-storage');
        foreach ([$node, $olderKvm, $newerKvm, $cluster, $olderProxmox, $newerProxmox] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $jobCount = $em->getRepository(AgentJob::class)->count([]);
        $groupId = EntityIdentifier::require($group->getId());
        $clusterId = EntityIdentifier::require($cluster->getId());

        $settings = self::getContainer()->get(AppSettingsService::class);
        $twoFactorPolicy = [
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
        ];
        $previousPolicy = array_intersect_key($settings->getSettings(), $twoFactorPolicy);
        $settings->updateSettings($twoFactorPolicy);
        $previousModuleStates = [];
        foreach (['kvm', 'proxmox'] as $module) {
            $setting = $em->find(ModuleSetting::class, $module);
            $previousModuleStates[$module] = $setting?->isEnabled();
            $setting ??= new ModuleSetting($module, '1.0.0', true);
            $setting->setEnabled(true);
            $em->persist($setting);
        }
        $em->flush();

        $client->disableReboot();
        $fixture = new ProxmoxFixture();
        self::getContainer()->set(ProxmoxApiClient::class, $fixture->client());

        try {
            $client->request('GET', '/');
            $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertResponseRedirects('/admin/staff');

            $kvm = $client->request('GET', '/admin/kvm?limit=1&lang=en');
            self::assertResponseIsSuccessful();
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            $row = $kvm->filterXPath('//table[@data-staff-inventory="admin_kvm"]/tbody/tr');
            self::assertCount(1, $row);
            self::assertStringContainsString($newerKvm->getVmUuid(), $row->text());
            self::assertStringContainsString('KVM inventory host', $row->text());
            self::assertStringNotContainsString('private-root-handoff', (string) $client->getResponse()->getContent());
            self::assertStringNotContainsString('private-agent-ciphertext', (string) $client->getResponse()->getContent());
            self::assertStringNotContainsString($customer->getEmail(), (string) $client->getResponse()->getContent());

            $kvm = $client->click($kvm->filterXPath('//a[@rel="next"]')->link());
            self::assertResponseIsSuccessful();
            self::assertStringContainsString($olderKvm->getVmUuid(), $kvm->filterXPath('//table[@data-staff-inventory="admin_kvm"]/tbody')->text());
            self::assertCount(1, $kvm->filterXPath('//a[@rel="prev"]'));

            $client->request('GET', '/admin/kvm/nodes/'.$node->getId());
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/admin/kvm/nodes/'.$node->getId().'/actions', ['action' => 'inspect']);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/admin/proxmox');
            self::assertResponseStatusCodeSame(403);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $storedGroup = $em->find(AccessRole::class, $groupId);
            self::assertInstanceOf(AccessRole::class, $storedGroup);
            $storedGroup->setPermissions([Permission::ProxmoxInventoryRead]);
            $em->flush();

            $client->request('GET', '/admin/kvm');
            self::assertResponseStatusCodeSame(403);
            $proxmox = $client->request('GET', '/admin/proxmox?limit=1');
            self::assertResponseIsSuccessful();
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            $row = $proxmox->filterXPath('//table[@data-staff-inventory="admin_proxmox"]/tbody/tr');
            self::assertCount(1, $row);
            self::assertStringContainsString('71002', $row->text());
            self::assertStringContainsString('LXC', strtoupper($row->text()));
            self::assertStringContainsString('Proxmox inventory cluster', $row->text());
            $html = (string) $client->getResponse()->getContent();
            foreach ([$customer->getEmail(), 'pve-private.example.test', 'private-token', 'private-backup-storage', 'easywi-owned-'] as $hidden) {
                self::assertStringNotContainsString($hidden, $html);
            }
            self::assertCount(0, $proxmox->filterXPath('//form[@action="/admin/proxmox" and @method="post"]'));

            $proxmox = $client->click($proxmox->filterXPath('//a[@rel="next"]')->link());
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('71001', $proxmox->filterXPath('//table[@data-staff-inventory="admin_proxmox"]/tbody')->text());

            $client->request('HEAD', '/admin/proxmox');
            self::assertResponseIsSuccessful();
            $client->request('POST', '/admin/proxmox', ['name' => 'Denied cluster']);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/admin/proxmox/'.$clusterId.'/resources');
            self::assertResponseStatusCodeSame(403);
            self::assertSame([], $fixture->requests);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            self::assertSame(1, $em->getRepository(ProxmoxCluster::class)->count([]));
            self::assertSame($jobCount, $em->getRepository(AgentJob::class)->count([]));
            $proxmoxSetting = $em->find(ModuleSetting::class, 'proxmox');
            self::assertInstanceOf(ModuleSetting::class, $proxmoxSetting);
            $proxmoxSetting->setEnabled(false);
            $em->flush();
            $client->request('GET', '/admin/proxmox');
            self::assertResponseStatusCodeSame(404);
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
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
