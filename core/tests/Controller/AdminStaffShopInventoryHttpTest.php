<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\ShopCategory;
use App\Module\Core\Domain\Entity\ShopOrder;
use App\Module\Core\Domain\Entity\ShopProduct;
use App\Module\Core\Domain\Entity\Site;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\ShopOrderStatus;
use App\Module\Core\Domain\Enum\ShopOrderType;
use App\Module\Core\Domain\Enum\ShopProductKind;
use App\Module\Core\Domain\Enum\UserType;
use App\Security\SessionAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\BrowserKit\Cookie;

final class AdminStaffShopInventoryHttpTest extends AbstractWebTestCase
{
    private const string PRODUCTS = '/admin/shop/products';
    private const string ORDERS = '/admin/shop/orders';
    private const string UNKNOWN_HOST = 'shop-unconfigured.example.test';
    private const string BUYER = 'staff-shop-private-buyer@example.test';

    public function testShopInventoriesUseIndependentGrantsAndTheCurrentSite(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $module = $em->find(ModuleSetting::class, 'shop');
        $previousState = $module?->isEnabled();
        $module ??= new ModuleSetting('shop', '1', true);
        $module->setEnabled(true);
        $em->persist($module);
        $buyer = $this->createUser(self::BUYER, UserType::Customer);
        $staff = $this->createUser('staff-shop-inventory@example.test', UserType::AdminStaff);
        $localSite = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        self::assertInstanceOf(Site::class, $localSite);
        $foreignSite = new Site('Other shop', 'other-shop.example.test');
        $em->persist($foreignSite);
        $em->flush();
        $localId = EntityIdentifier::require($localSite->getId());
        $foreignId = EntityIdentifier::require($foreignSite->getId());
        $localCategory = new ShopCategory($localId, 'Local category', 'local-category');
        $foreignCategory = new ShopCategory($foreignId, 'Foreign-only category', 'foreign-category');
        $em->persist($localCategory);
        $em->persist($foreignCategory);

        $products = [
            $this->product($localId, $localCategory, 'Older local product'),
            $this->product($localId, $foreignCategory, 'Recent local product'),
            $this->product($foreignId, $foreignCategory, 'Foreign-only product'),
        ];
        $orders = [];
        foreach ($products as $product) {
            $em->persist($product);
            $order = new ShopOrder($buyer, $product, ShopOrderType::New, ShopOrderStatus::Pending, 1, 765432, 765432);
            $order->checkout(null, ['currency' => 'EUR', 'password' => 'staff-shop-private-password'], 'fixture-'.$product->getName());
            $em->persist($order);
            $orders[] = $order;
        }
        $group = new AccessRole(0, 'Shop inventory staff', [Permission::ShopProductsInventoryRead]);
        $em->persist($group);
        $em->persist(new AccessRoleAssignment($group, $staff));
        $em->flush();
        $groupId = EntityIdentifier::require($group->getId());
        $productIds = array_map(static fn (ShopProduct $product): int => EntityIdentifier::require($product->getId()), $products);
        $orderIds = array_map(static fn (ShopOrder $order): int => EntityIdentifier::require($order->getId()), $orders);
        $categoryIds = [EntityIdentifier::require($localCategory->getId()), EntityIdentifier::require($foreignCategory->getId())];
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);

        try {
            $client->request('GET', '/');
            $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertResponseRedirects('/admin/staff');
            $session = $client->getCookieJar()->get(SessionAuthenticator::ADMIN_SESSION_COOKIE);
            self::assertNotNull($session);
            $client->getCookieJar()->set(new Cookie($session->getName(), $session->getValue(), domain: self::UNKNOWN_HOST));

            $client->request('GET', self::ORDERS);
            self::assertResponseStatusCodeSame(403);
            $first = $client->request('GET', self::PRODUCTS.'?limit=1&site_id='.$foreignId);
            self::assertResponseIsSuccessful();
            $rows = '//table[@data-staff-inventory="admin_shop_products"]/tbody/tr';
            $row = $first->filterXPath($rows);
            self::assertCount(1, $row);
            self::assertStringContainsString('Recent local product', $row->text());
            self::assertStringContainsString('Gameserver', $row->text());
            self::assertStringNotContainsString('Foreign-only', (string) $client->getResponse()->getContent());
            self::assertStringNotContainsString('staff-shop-private', (string) $client->getResponse()->getContent());
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            self::assertCount(0, $first->filterXPath('//a[contains(@href, "/edit")] | //form[starts-with(@action, "/admin/shop")]'));

            $second = $client->click($first->filterXPath('//nav//a[@rel="next"]')->link());
            self::assertResponseIsSuccessful();
            $row = $second->filterXPath($rows);
            self::assertCount(1, $row);
            self::assertStringContainsString('Older local product', $row->text());
            self::assertStringContainsString('Local category', $row->text());

            $editor = '/admin/shop/rental-products/gameserver/'.$productIds[0].'/edit';
            foreach ([['GET', '/admin/shop/rental-products'], ['GET', $editor], ['POST', $editor], ['POST', self::PRODUCTS]] as [$method, $url]) {
                $client->request($method, $url);
                self::assertResponseStatusCodeSame(403);
            }
            $client->request('GET', 'http://'.self::UNKNOWN_HOST.self::PRODUCTS);
            self::assertResponseStatusCodeSame(404);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $group = $em->find(AccessRole::class, $groupId);
            self::assertInstanceOf(AccessRole::class, $group);
            $group->setPermissions([Permission::ShopOrdersInventoryRead]);
            $em->flush();
            $client->request('GET', 'http://localhost'.self::PRODUCTS);
            self::assertResponseStatusCodeSame(403);
            $first = $client->request('GET', self::ORDERS.'?limit=1&site_id='.$foreignId);
            self::assertResponseIsSuccessful();
            $rows = '//table[@data-staff-inventory="admin_shop_orders"]/tbody/tr';
            $row = $first->filterXPath($rows);
            self::assertCount(1, $row);
            self::assertStringContainsString((string) $orderIds[1], $row->text());
            self::assertStringContainsString('Recent local product', $row->text());
            self::assertStringNotContainsString('Foreign-only', (string) $client->getResponse()->getContent());
            self::assertStringNotContainsString('staff-shop-private', (string) $client->getResponse()->getContent());
            self::assertStringNotContainsString('7.654,32', $row->text());

            $second = $client->click($first->filterXPath('//nav//a[@rel="next"]')->link());
            self::assertResponseIsSuccessful();
            $row = $second->filterXPath($rows);
            self::assertCount(1, $row);
            self::assertStringContainsString('Older local product', $row->text());
            $client->request('GET', 'http://'.self::UNKNOWN_HOST.self::ORDERS);
            self::assertResponseStatusCodeSame(404);

            $this->setShopEnabled(false);
            $client->request('GET', 'http://localhost'.self::ORDERS);
            self::assertResponseStatusCodeSame(404);
            $home = $client->request('GET', '/admin/staff');
            self::assertResponseIsSuccessful();
            self::assertCount(0, $home->filterXPath('//a[@href="/admin/shop/orders"]'));

            $this->setShopEnabled(true);
            $client->restart();
            $this->loginAsRole($client, 'admin');
            $page = $client->request('GET', self::ORDERS);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString(self::BUYER, $page->text());
            $page = $client->request('GET', self::PRODUCTS);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $page->filterXPath('//a[@data-shop-kind="gameserver"]'));
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $db = $em->getConnection();
            foreach (['shop_orders' => $orderIds, 'shop_products' => $productIds, 'shop_categories' => $categoryIds, 'sites' => [$foreignId]] as $table => $ids) {
                foreach ($ids as $id) {
                    $db->delete($table, ['id' => $id]);
                }
            }
            $module = $em->find(ModuleSetting::class, 'shop');
            if ($module !== null) {
                if ($previousState === null) {
                    $em->remove($module);
                } else {
                    $module->setEnabled($previousState);
                }
                $em->flush();
            }
        }
    }

    private function product(int $siteId, ShopCategory $category, string $name): ShopProduct
    {
        $product = new ShopProduct($siteId, $category, $name, 'staff-shop-private-description', 765432, null, null, 100, 512, 10);
        $product->configureKind(ShopProductKind::Gameserver, ['instance_base_dir' => '/srv/staff-shop-private-provisioning']);

        return $product;
    }

    private function setShopEnabled(bool $enabled): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $module = $em->find(ModuleSetting::class, 'shop');
        self::assertInstanceOf(ModuleSetting::class, $module);
        $module->setEnabled($enabled);
        $em->flush();
    }
}
