<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\Webspace;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;

final class AdminStaffWebspaceInventoryHttpTest extends AbstractWebTestCase
{
    public function testStaffCanViewWebspaceInventoryOnlyWhenItsModuleIsActive(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $module = $em->find(ModuleSetting::class, 'web');
        $previousModuleState = $module?->isEnabled();
        $module ??= new ModuleSetting('web', '1', true);
        $module->setEnabled(true);
        $em->persist($module);
        $owner = $this->createUser('staff-webspace-private-owner@example.test', UserType::Customer);
        $staff = $this->createUser('staff-webspace-reader@example.test', UserType::AdminStaff);
        $node = new Agent('staff-webspace-node', ['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'c']);
        $em->persist($node);

        $fixture = [];
        foreach ([
            'older' => Webspace::STATUS_ACTIVE,
            'recent' => Webspace::STATUS_SUSPENDED,
            'deleted' => Webspace::STATUS_DELETED,
        ] as $label => $status) {
            $webspace = new Webspace(
                $owner,
                $node,
                '/srv/staff-webspace-private',
                '/srv/staff-webspace-private/public',
                $label.'.staff-webspace.example.test',
                'php8.4',
                512,
                status: $status,
                systemUsername: 'staff-webspace-private-system-user',
            );
            $webspace->setApplyError('failed', 'staff-webspace-private-agent-context');
            $em->persist($webspace);
            $fixture[$label] = $webspace;
        }
        $group = new AccessRole(0, 'Webspace inventory staff', [Permission::WebspaceInventoryRead]);
        $em->persist($group);
        $em->persist(new AccessRoleAssignment($group, $staff));
        $em->flush();
        $fixtureIds = array_map(static fn (Webspace $webspace): int => EntityIdentifier::require($webspace->getId()), $fixture);
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);

        try {
            $client->request('GET', '/');
            $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertResponseRedirects('/admin/staff');
            $page = $client->request('GET', '/admin/webspaces?limit=1');
            self::assertResponseIsSuccessful();
            $row = $page->filterXPath('//table[@data-staff-inventory="admin_webspaces"]/tbody/tr');
            self::assertCount(1, $row);
            self::assertStringContainsString('recent.staff-webspace.example.test', $row->text());
            self::assertStringContainsString('php8.4', $row->text());
            self::assertStringContainsString('512', $row->text());
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            $html = (string) $client->getResponse()->getContent();
            self::assertStringNotContainsString('deleted.staff-webspace.example.test', $html);
            self::assertStringNotContainsString('staff-webspace-private', $html);
            self::assertCount(0, $page->filterXPath('//form[starts-with(@action, "/admin/webspaces")]'));

            $page = $client->click($page->filterXPath('//nav//a[@rel="next"]')->link());
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('older.staff-webspace.example.test', $page->filterXPath('//table[@data-staff-inventory="admin_webspaces"]/tbody/tr')->text());
            self::assertCount(1, $page->filterXPath('//nav//a[@rel="prev"]'));

            $client->request('POST', '/admin/webspaces/'.$fixtureIds['recent'].'/resume');
            self::assertResponseStatusCodeSame(403);
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $module = $em->find(ModuleSetting::class, 'web');
            self::assertInstanceOf(ModuleSetting::class, $module);
            $module->setEnabled(false);
            $em->flush();
            $client->request('GET', '/admin/webspaces');
            self::assertResponseStatusCodeSame(404);
            $home = $client->request('GET', '/admin/staff');
            self::assertResponseIsSuccessful();
            self::assertCount(0, $home->filterXPath('//a[@href="/admin/webspaces"]'));

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $module = $em->find(ModuleSetting::class, 'web');
            self::assertInstanceOf(ModuleSetting::class, $module);
            $module->setEnabled(true);
            $em->flush();
            $client->restart();
            $this->loginAsRole($client, 'admin');
            $page = $client->request('GET', '/admin/webspaces');
            self::assertResponseIsSuccessful();
            self::assertCount(1, $page->filterXPath('//form[@action="/admin/webspaces"]'));
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            foreach ($fixtureIds as $id) {
                $em->getConnection()->delete('webspaces', ['id' => $id]);
            }
            $module = $em->find(ModuleSetting::class, 'web');
            if ($module !== null) {
                if ($previousModuleState === null) {
                    $em->remove($module);
                } else {
                    $module->setEnabled($previousModuleState);
                }
                $em->flush();
            }
        }
    }
}
