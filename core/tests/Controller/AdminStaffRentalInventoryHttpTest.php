<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\RentalAccount;
use App\Module\Core\Domain\Entity\ShopCategory;
use App\Module\Core\Domain\Entity\ShopContract;
use App\Module\Core\Domain\Entity\ShopOrder;
use App\Module\Core\Domain\Entity\ShopProduct;
use App\Module\Core\Domain\Entity\Site;
use App\Module\Core\Domain\Enum\ModuleKey;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\ShopOrderStatus;
use App\Module\Core\Domain\Enum\ShopOrderType;
use App\Module\Core\Domain\Enum\ShopProductKind;
use App\Module\Core\Domain\Enum\UserType;
use App\Security\SessionAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\BrowserKit\Cookie;

final class AdminStaffRentalInventoryHttpTest extends AbstractWebTestCase
{
    public function testRentalInventoryIsIndependentReadOnlyAndScopedToTheResolvedSite(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $staff = $this->createUser('staff-rentals@example.test', UserType::AdminStaff);
        $admin = $this->createUser('admin-rentals@example.test', UserType::Admin);
        $customer = $this->createUser('private-rental-customer@example.test', UserType::Customer);
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $foreignSite = new Site('Second rental site', 'foreign-rentals.example.test');
        $em->persist($foreignSite);
        $group = new AccessRole(0, 'Independent rental inventory', [Permission::DatabaseInventoryRead]);
        $em->persist($group);
        $em->persist(new AccessRoleAssignment($group, $staff));
        $account = new RentalAccount($customer, 'EUR');
        $account->credit(314159);
        $em->persist($account);
        $em->flush();
        $siteId = $site?->getId();
        $foreignSiteId = $foreignSite->getId();
        $groupId = $group->getId();
        self::assertNotNull($siteId);
        self::assertNotNull($foreignSiteId);
        self::assertNotNull($groupId);
        $this->contract($em, $siteId, $account, 'Local rental first', 'local-first');
        $second = $this->contract($em, $siteId, $account, 'Local rental second', 'local-second');
        $this->contract($em, $foreignSiteId, $account, 'Foreign rental must stay private', 'foreign');
        $em->flush();
        $contractId = $second->getId();
        self::assertNotNull($contractId);
        $originalShopEnabled = $em->find(ModuleSetting::class, ModuleKey::Shop->value)?->isEnabled();
        $this->setShopModule(true);

        try {
            $path = '/admin/shop/contracts';
            $client->request('GET', '/');
            $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertResponseRedirects('/admin/staff');
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(403);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $storedGroup = $em->find(AccessRole::class, $groupId);
            self::assertInstanceOf(AccessRole::class, $storedGroup);
            $storedGroup->setPermissions([Permission::ShopContractsInventoryRead]);
            $em->flush();

            $page = $client->request('GET', $path.'?limit=1&site_id='.$foreignSiteId);
            self::assertResponseIsSuccessful();
            $table = $page->filterXPath('//table[@data-staff-inventory="admin_rental_contracts"]');
            self::assertCount(5, $table->filterXPath('.//tbody/tr/td'));
            self::assertStringContainsString('Local rental second', $table->text());
            self::assertStringNotContainsString('Local rental first', $page->text());
            self::assertStringNotContainsString('Foreign rental must stay private', $page->text());
            foreach ([$customer->getEmail(), '3.141,59', 'private-rental-configuration', 'private-rental-root-password', 'private-rental-registrar'] as $privateData) {
                self::assertStringNotContainsString($privateData, $client->getResponse()->getContent());
            }
            self::assertCount(0, $page->filterXPath('//form//input[@name="contract_id"] | //form//select[@name="customer_id"]'));
            $nextPage = $client->click($page->filterXPath('//a[@rel="next"]')->link());
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Local rental first', $nextPage->text());
            self::assertCount(0, $nextPage->filterXPath('//a[@rel="next"]'));

            $cookie = $client->getCookieJar()->get(SessionAuthenticator::ADMIN_SESSION_COOKIE);
            self::assertNotNull($cookie);
            $client->getCookieJar()->set(new Cookie($cookie->getName(), $cookie->getValue(), domain: 'unknown-rentals.example.test'));
            $client->request('GET', 'http://unknown-rentals.example.test'.$path.'?site_id='.$siteId);
            self::assertResponseStatusCodeSame(404);
            self::assertStringNotContainsString('Local rental', $client->getResponse()->getContent());
            $client->request('POST', 'http://localhost'.$path, ['action' => 'cancel', 'contract_id' => $contractId]);
            self::assertResponseStatusCodeSame(403);
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $storedContract = $em->find(ShopContract::class, $contractId);
            self::assertInstanceOf(ShopContract::class, $storedContract);
            self::assertNull($storedContract->getCancelledAt());
            $client->request('GET', '/admin/databases');
            self::assertResponseStatusCodeSame(403);
            $this->setShopModule(false);
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(404);

            $this->setShopModule(true);
            $client->restart();
            $client->request('GET', 'http://localhost/');
            $client->request('POST', '/login', ['email' => $admin->getEmail(), 'password' => 'P@ssw0rd!']);
            $adminPage = $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $adminPage->filterXPath('//form//select[@name="customer_id"]'));
            self::assertStringContainsString($customer->getEmail(), $adminPage->text());
            self::assertStringContainsString('private-rental-configuration', $adminPage->text());
        } finally {
            $this->setShopModule($originalShopEnabled);
        }
    }

    private function contract(EntityManagerInterface $em, int $siteId, RentalAccount $account, string $productName, string $slug): ShopContract
    {
        $category = new ShopCategory($siteId, $productName, $slug);
        $product = new ShopProduct($siteId, $category, $productName, 'Private description', 1000, null, null, 1, 1024, 1024);
        $order = new ShopOrder($account->getCustomer(), $product, ShopOrderType::New, ShopOrderStatus::Pending, 1, 1000, 1000);
        $contract = new ShopContract($order, $account, ShopProductKind::Gameserver, 'postpaid', [
            'name' => 'private-rental-configuration',
            'registrar' => 'private-rental-registrar',
            'password' => 'private-rental-root-password',
        ], 1000);
        $em->persist($category);
        $em->persist($product);
        $em->persist($order);
        $em->persist($contract);

        return $contract;
    }

    private function setShopModule(?bool $enabled): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $module = $em->find(ModuleSetting::class, ModuleKey::Shop->value);
        if ($enabled === null) {
            if ($module !== null) {
                $em->remove($module);
            }
        } elseif ($module === null) {
            $em->persist(new ModuleSetting(ModuleKey::Shop->value, '1.0.0', $enabled));
        } else {
            $module->setEnabled($enabled);
        }
        $em->flush();
    }
}
