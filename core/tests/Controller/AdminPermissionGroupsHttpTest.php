<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use App\Security\SessionAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;

final class AdminPermissionGroupsHttpTest extends AbstractWebTestCase
{
    private const string GROUPS = '/admin/permission-groups';

    public function testSuperadminCanCombineRightsAndRevokeThemForAnActiveStaffSession(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $superadmin = $this->loginAsRole($client, 'superadmin');
        $ordinary = $this->createUser('ordinary-admin-group@example.test', UserType::Admin);
        $staff = $this->createUser('group-support@example.test', UserType::AdminStaff);
        $staffId = $staff->getId();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $websiteRole = new AccessRole(1, 'Website role fixture', [Permission::MetricsRead]);
        $em->persist($websiteRole);
        $em->flush();
        $websiteRoleId = $websiteRole->getId();

        $client->request('POST', self::GROUPS, ['name' => 'No token', 'permissions' => ['tickets.read']]);
        self::assertResponseStatusCodeSame(403);
        $catalog = $client->request('GET', self::GROUPS);
        foreach ([
            'teamspeak3.inventory.read',
            'teamspeak6.inventory.read',
            'dns.inventory.read',
            'shop.products.inventory.read',
            'shop.orders.inventory.read',
            'shop.contracts.inventory.read',
            'billing.invoices.inventory.read',
            'agents.inventory.read',
            'ports.pools.inventory.read',
            'backups.inventory.read',
        ] as $permission) {
            self::assertCount(1, $catalog->filterXPath('//form[@action="'.self::GROUPS.'"]//input[@name="permissions[]" and @value="'.$permission.'"]'));
        }
        self::assertCount(5, $catalog->filterXPath('//form[@action="'.self::GROUPS.'"]//fieldset[legend]'));
        $token = $this->token($catalog, self::GROUPS);
        $client->request('POST', self::GROUPS, ['_token' => $token, 'name' => 'Reserved', 'permissions' => ['users.manage']]);
        self::assertResponseStatusCodeSame(400);

        $support = $this->createGroup($client, 'Supportgruppe', ['tickets.reply']);
        $metrics = $this->createGroup($client, 'Monitoring', ['metrics.read']);
        $operations = $this->createGroup($client, 'Betrieb', ['audit.read', 'jobs.read', 'database.inventory.read']);
        $assign = self::GROUPS.'/staff/'.$staffId;
        $form = $client->request('GET', self::GROUPS);
        $client->request('POST', $assign, ['_token' => $this->token($form, $assign), 'group_ids' => [$websiteRoleId]]);
        self::assertResponseStatusCodeSame(400);
        $this->assign($client, $assign, [$support, $metrics, $operations]);
        $superadminCookies = $client->getCookieJar()->all();

        $this->login($client, $ordinary);
        $client->request('GET', self::GROUPS);
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('POST', '/api/v1/admin/users', ['email' => 'forbidden-admin-group@example.test', 'password' => 'P@ssw0rd!', 'type' => 'superadmin']);
        self::assertResponseStatusCodeSame(403);

        $this->login($client, $staff);
        self::assertResponseRedirects('/admin/staff');
        $staffCookies = $client->getCookieJar()->all();
        $home = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $home->filterXPath('//a[@href="/admin/tickets"]')->count());
        self::assertGreaterThan(0, $home->filterXPath('//a[@href="/admin/metrics"]')->count());
        self::assertGreaterThan(0, $home->filterXPath('//a[@href="/admin/databases"]')->count());
        self::assertCount(0, $home->filterXPath('//a[@href="/admin/settings" or @href="/admin/api-access" or @href="/admin/schedules"]'));
        $client->request('GET', '/admin/tickets');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/admin/metrics');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/admin/jobs');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/admin/audit-logs');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/admin/databases');
        self::assertResponseIsSuccessful();

        foreach ([
            ['GET', '/admin/settings'],
            ['GET', '/admin/api-access'],
            ['GET', '/api/v1/admin/jobs'],
            ['GET', '/admin/audit-logs/export.csv'],
            ['GET', '/admin/jobs/new'],
            ['POST', '/api/admin/users'],
            ['POST', '/admin/tickets/123/status'],
            ['POST', self::GROUPS.'/staff/'.$staffId],
        ] as [$method, $path]) {
            $client->request($method, $path);
            self::assertResponseStatusCodeSame(403);
        }
        $staffSession = $client->getCookieJar()->get(SessionAuthenticator::ADMIN_SESSION_COOKIE);
        self::assertNotNull($staffSession);
        $client->request('GET', '/admin/metrics', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$staffSession->getValue()]);
        self::assertResponseStatusCodeSame(403);

        $this->restoreCookies($client, $superadminCookies);
        $edit = self::GROUPS.'/'.$support.'/edit';
        $form = $client->request('GET', self::GROUPS);
        $client->request('POST', $edit, ['_token' => $this->token($form, $edit), 'name' => 'Support nur lesend', 'permissions' => ['tickets.read']]);
        self::assertResponseRedirects(self::GROUPS.'?saved=updated#permission-groups', 303);
        $delete = self::GROUPS.'/'.$metrics.'/delete';
        $form = $client->request('GET', self::GROUPS);
        $client->request('POST', $delete, ['_token' => $this->token($form, $delete)]);
        self::assertResponseRedirects(self::GROUPS.'?saved=deleted#permission-groups', 303);

        $this->restoreCookies($client, $staffCookies);
        $client->request('GET', '/admin/metrics');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/admin/tickets');
        self::assertResponseIsSuccessful();
        $client->request('POST', '/admin/tickets/123/messages');
        self::assertResponseStatusCodeSame(403);
        $this->restoreCookies($client, $superadminCookies);
        $this->assign($client, $assign, []);
        $this->restoreCookies($client, $staffCookies);
        $client->request('GET', '/admin/tickets');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/admin/staff');
        self::assertResponseIsSuccessful();

        $audit = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchFirstColumn(
            "SELECT action FROM audit_logs WHERE actor_id = ? AND action LIKE 'admin.permissions.%'",
            [$superadmin->getId()],
        );
        self::assertContains('admin.permissions.group_saved', $audit);
        self::assertContains('admin.permissions.memberships_changed', $audit);
        self::assertContains('admin.permissions.group_deleted', $audit);
    }

    public function testStaffAccountCanBeCreatedInUserManagementAndRoleChangesClearMembership(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $this->loginAsRole($client, 'superadmin');
        $form = $client->request('GET', '/admin/users');
        self::assertCount(1, $form->filterXPath('//form[@action="/admin/users"]//option[@value="admin_staff"]'));
        $email = 'staff-created-in-panel@example.test';
        $client->request('POST', '/admin/users', [
            '_token' => $this->token($form, '/admin/users'),
            'email' => $email,
            'type' => 'admin_staff',
            'password' => 'Testpassword123!',
            'password_confirm' => 'Testpassword123!',
            'customer_access_enabled' => '1',
            'member_access_enabled' => '1',
        ]);
        self::assertResponseStatusCodeSame(302);
        $staff = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $staff);
        self::assertSame(UserType::AdminStaff, $staff->getType());
        self::assertFalse($staff->isAdmin());
        self::assertFalse($staff->isMemberAccessEnabled());
        self::assertFalse($staff->isCustomerAccessEnabled());
        $staffId = $staff->getId();
        $group = $this->createGroup($client, 'Beobachtung', ['audit.read']);
        $this->assign($client, self::GROUPS.'/staff/'.$staffId, [$group]);

        $edit = '/admin/users/'.$staffId.'/details';
        foreach (['customer', 'admin_staff'] as $type) {
            $form = $client->request('GET', '/admin/users');
            $client->request('POST', $edit, ['_token' => $this->token($form, $edit), 'email' => $email, 'type' => $type]);
            self::assertResponseRedirects('/admin/users?updated='.$staffId);
        }
        $assigned = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM access_role_assignments WHERE user_id = ?',
            [$staffId],
        );
        self::assertSame(0, (int) $assigned);
    }

    private function login(KernelBrowser $client, User $user): void
    {
        $client->restart();
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);
        $client->request('POST', '/login', ['email' => $user->getEmail(), 'password' => 'P@ssw0rd!']);
        self::assertResponseRedirects();
    }

    /** @param list<string> $permissions */
    private function createGroup(KernelBrowser $client, string $name, array $permissions): int
    {
        $form = $client->request('GET', self::GROUPS);
        $client->request('POST', self::GROUPS, ['_token' => $this->token($form, self::GROUPS), 'name' => $name, 'permissions' => $permissions]);
        self::assertResponseRedirects(self::GROUPS.'?saved=created#permission-groups', 303);
        $group = self::getContainer()->get(EntityManagerInterface::class)->getRepository(AccessRole::class)->findOneBy(['siteId' => 0, 'name' => $name]);
        $id = $group?->getId();
        self::assertNotNull($id);

        return $id;
    }

    /** @param list<int> $groups */
    private function assign(KernelBrowser $client, string $url, array $groups): void
    {
        $form = $client->request('GET', self::GROUPS);
        $client->request('POST', $url, ['_token' => $this->token($form, $url), 'group_ids' => $groups]);
        self::assertResponseRedirects(self::GROUPS.'?saved=assigned#permission-members', 303);
    }

    private function token(Crawler $page, string $formAction): string
    {
        $token = $page->filterXPath('//form[@action="'.$formAction.'"]//input[@name="_token"]')->attr('value');
        self::assertNotNull($token);

        return $token;
    }

    /** @param list<Cookie> $cookies */
    private function restoreCookies(KernelBrowser $client, array $cookies): void
    {
        $client->getCookieJar()->clear();
        foreach ($cookies as $cookie) {
            $client->getCookieJar()->set($cookie);
        }
    }
}
