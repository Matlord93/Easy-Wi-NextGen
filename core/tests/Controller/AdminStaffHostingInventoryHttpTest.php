<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Application\ModuleRegistry;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\Database;
use App\Module\Core\Domain\Entity\Domain;
use App\Module\Core\Domain\Entity\Mailbox;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\ModuleKey;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;

final class AdminStaffHostingInventoryHttpTest extends AbstractWebTestCase
{
    public function testDelegatedHostingViewsUseSeparateGrantsAndExposeOnlyPagedInventory(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $staff = $this->createUser('staff-hosting-inventory@example.test', UserType::AdminStaff);
        $admin = $this->createUser('admin-hosting-inventory@example.test', UserType::Admin);
        $customer = $this->createUser('private-customer-contact@example.test', UserType::Customer);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);
        self::getContainer()->get(ModuleRegistry::class)->setEnabled(ModuleKey::Mail->value, true, $admin);
        $group = new AccessRole(0, 'Hosting inventory', [Permission::MailInventoryRead]);
        $em->persist($group);
        $em->persist(new AccessRoleAssignment($group, $staff));
        $domain = new Domain($customer, null, 'staff-inventory-'.bin2hex(random_bytes(5)).'.example.test');
        $em->persist($domain);
        $secret = ['key_id' => 'v1', 'nonce' => 'private-inventory-nonce', 'ciphertext' => 'private-inventory-ciphertext'];
        $firstMailbox = new Mailbox($domain, 'first', 'private-mailbox-hash', $secret, 1024);
        $secondMailbox = new Mailbox($domain, 'second', 'private-mailbox-hash', $secret, 2048, false);
        $firstDatabase = new Database($customer, 'mysql', 'private-db-host.example.test', 3306, 'older_inventory_db', 'private_inventory_user_one', $secret);
        $secondDatabase = new Database($customer, 'mysql', 'private-db-host.example.test', 3306, 'newer_inventory_db', 'private_inventory_user_two', $secret);
        $secondDatabase->setLastError('private_database_error', 'private raw database error');
        foreach ([$firstMailbox, $secondMailbox, $firstDatabase, $secondDatabase] as $entry) {
            $em->persist($entry);
        }
        $em->flush();
        $groupId = $group->getId();
        $mailboxId = $secondMailbox->getId();
        $databaseId = $secondDatabase->getId();
        $adminId = $admin->getId();
        self::assertNotNull($groupId);
        self::assertNotNull($mailboxId);
        self::assertNotNull($databaseId);
        self::assertNotNull($adminId);

        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
        self::assertResponseRedirects('/admin/staff');
        $mailPage = $client->request('GET', '/admin/mailboxes?limit=1');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($secondMailbox->getAddress(), $mailPage->text());
        self::assertStringContainsString('2048', $mailPage->text());
        self::assertStringNotContainsString($firstMailbox->getAddress(), $mailPage->text());
        self::assertStringNotContainsString($customer->getEmail(), $client->getResponse()->getContent());
        self::assertStringNotContainsString('private-mailbox-hash', $client->getResponse()->getContent());
        self::assertStringNotContainsString('private-inventory-ciphertext', $client->getResponse()->getContent());
        self::assertCount(1, $mailPage->filterXPath('//table[@data-staff-inventory="admin_mailboxes"]'));
        self::assertCount(0, $mailPage->filterXPath('//form//input[@name="password"]'));
        $nextMailPage = $client->click($mailPage->filterXPath('//a[@rel="next"]')->link());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($firstMailbox->getAddress(), $nextMailPage->text());
        self::assertStringNotContainsString($secondMailbox->getAddress(), $nextMailPage->text());

        foreach (['/admin/databases', '/admin/mailboxes/table', '/admin/mailboxes/form', '/admin/mailboxes/'.$mailboxId.'/edit'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(403);
        }
        foreach (['/admin/mailboxes', '/admin/mailboxes/'.$mailboxId.'/disable'] as $path) {
            $client->request('POST', $path, ['password' => 'blocked']);
            self::assertResponseStatusCodeSame(403);
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $group = $em->find(AccessRole::class, $groupId);
        self::assertInstanceOf(AccessRole::class, $group);
        $group->setPermissions([Permission::DatabaseInventoryRead]);
        $em->flush();

        $client->request('GET', '/admin/mailboxes');
        self::assertResponseStatusCodeSame(403);
        $dbPage = $client->request('GET', '/admin/databases?limit=1');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('newer_inventory_db', $dbPage->text());
        self::assertStringContainsString('mysql', $dbPage->text());
        self::assertStringNotContainsString('older_inventory_db', $dbPage->text());
        foreach (['private-db-host.example.test', 'private_inventory_user_two', 'private raw database error', 'private-inventory-ciphertext', $customer->getEmail()] as $privateData) {
            self::assertStringNotContainsString($privateData, $client->getResponse()->getContent());
        }
        self::assertCount(1, $dbPage->filterXPath('//table[@data-staff-inventory="admin_databases"]'));
        self::assertCount(0, $dbPage->filterXPath('//form//input[@name="password"]'));
        $nextDatabasePage = $client->click($dbPage->filterXPath('//a[@rel="next"]')->link());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('older_inventory_db', $nextDatabasePage->text());
        self::assertStringNotContainsString('newer_inventory_db', $nextDatabasePage->text());
        foreach (['/admin/databases', '/admin/databases/'.$databaseId.'/password', '/admin/databases/'.$databaseId.'/delete'] as $path) {
            $client->request('POST', $path, ['password' => 'blocked']);
            self::assertResponseStatusCodeSame(403);
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $group = $em->find(AccessRole::class, $groupId);
        self::assertInstanceOf(AccessRole::class, $group);
        $group->setPermissions([Permission::DatabaseInventoryRead, Permission::MailInventoryRead]);
        $em->flush();
        $this->setMailModule($adminId, false);
        try {
            $client->request('GET', '/admin/mailboxes');
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', '/admin/databases');
            self::assertResponseIsSuccessful();
        } finally {
            $this->setMailModule($adminId, true);
        }

        $client->restart();
        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => $admin->getEmail(), 'password' => 'P@ssw0rd!']);
        $mailManagement = $client->request('GET', '/admin/mailboxes');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $mailManagement->filterXPath('//form//input[@name="password"]')->count());
        $databaseManagement = $client->request('GET', '/admin/databases');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $databaseManagement->filterXPath('//form//input[@name="password"]')->count());
    }

    private function setMailModule(int $adminId, bool $enabled): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $admin = $em->find(User::class, $adminId);
        self::assertInstanceOf(User::class, $admin);
        self::getContainer()->get(ModuleRegistry::class)->setEnabled(ModuleKey::Mail->value, $enabled, $admin);
        $em->flush();
    }
}
