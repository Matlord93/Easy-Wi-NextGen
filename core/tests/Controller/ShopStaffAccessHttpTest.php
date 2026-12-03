<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\ShopCategory;
use App\Module\Core\Domain\Entity\ShopProduct;
use App\Module\Core\Domain\Entity\Site;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class ShopStaffAccessHttpTest extends AbstractWebTestCase
{
    private ?bool $originalShopEnabled = null;

    protected function setUp(): void
    {
        $this->seedSite();
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $module = $em->find(ModuleSetting::class, 'shop');
        $this->originalShopEnabled = $module?->isEnabled();
        if ($module === null) {
            $em->persist(new ModuleSetting('shop', '1.0.0', true));
        } else {
            $module->setEnabled(true);
        }
        $em->flush();
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        if (self::$kernel !== null) {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $module = $em->find(ModuleSetting::class, 'shop');
            if ($module !== null) {
                if ($this->originalShopEnabled === null) {
                    $em->remove($module);
                } else {
                    $module->setEnabled($this->originalShopEnabled);
                }
                $em->flush();
            }
        }
        parent::tearDown();
    }

    public function testWebsiteRoleControlsCatalogAndPriceEditsAndCanBeRevoked(): void
    {
        $client = self::createClient();
        $superadmin = $this->createUser('catalog-superadmin@example.test', UserType::Superadmin);
        $administrator = $this->createUser('catalog-admin@example.test', UserType::Admin);
        $staff = $this->createUser('catalog-staff@example.test', UserType::ShopStaff);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $foreignSite = new Site('Other', 'other.example.test');
        $em->persist($foreignSite);
        $em->flush();
        self::assertNotNull($site?->getId());
        self::assertNotNull($foreignSite->getId());
        $own = $this->product($em, $site->getId(), 'Local offer');
        $foreign = $this->product($em, $foreignSite->getId(), 'Foreign offer');
        $id = $own->getId();
        $foreignId = $foreign->getId();

        $this->signIn($client, $staff);
        self::assertResponseRedirects('/staff/shop');
        $client->request('GET', '/staff/shop');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/api/ts3/instances');
        self::assertResponseStatusCodeSame(403);

        $this->signIn($client, $administrator);
        $client->request('GET', '/admin/shop/catalog-access');
        self::assertResponseStatusCodeSame(403);

        $this->signIn($client, $superadmin);
        $client->request('POST', '/admin/shop/catalog-access', ['_token' => 'wrong', 'user_id' => $staff->getId(), 'permission' => 'shop.read']);
        self::assertResponseStatusCodeSame(403);
        $this->setPermission($client, $staff, 'shop.read');

        $this->signIn($client, $staff);
        $catalog = $client->request('GET', '/staff/shop');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Local offer', $catalog->text());
        self::assertStringNotContainsString('Foreign offer', $catalog->text());
        self::assertCount(0, $catalog->filterXPath('//a[contains(@href, "/edit")]'));
        $client->request('POST', '/staff/shop/'.$id.'/edit', ['name' => 'Denied']);
        self::assertResponseStatusCodeSame(403);

        $this->signIn($client, $superadmin);
        $this->setPermission($client, $staff, 'shop.manage');
        $this->signIn($client, $staff);
        $client->request('GET', '/staff/shop/'.$foreignId.'/edit');
        self::assertResponseStatusCodeSame(404);
        $form = $client->request('GET', '/staff/shop/'.$id.'/edit');
        self::assertResponseIsSuccessful();
        $token = $form->filterXPath('//input[@name="_token"]')->attr('value');
        $client->request('POST', '/staff/shop/'.$id.'/edit', [
            '_token' => $token,
            'name' => 'New offer title',
            'price' => '12,50',
            'description' => 'New description',
            'site_id' => $foreignSite->getId(),
            'public' => '1',
        ]);
        self::assertResponseRedirects('/staff/shop/'.$id.'/edit?saved=1', 303);
        $changed = self::getContainer()->get(EntityManagerInterface::class)->find(ShopProduct::class, $id);
        self::assertSame('New offer title', $changed?->getName());
        self::assertSame(1250, $changed->getPriceMonthlyCents());
        self::assertSame($site->getId(), $changed->getSiteId());
        self::assertFalse($changed->isPublicActive());

        $this->signIn($client, $superadmin);
        $this->setPermission($client, $staff, 'none');
        $this->signIn($client, $staff);
        $client->request('GET', '/staff/shop');
        self::assertResponseStatusCodeSame(403);
    }

    private function signIn(KernelBrowser $client, User $user): void
    {
        $client->restart();
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);
        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => $user->getEmail(), 'password' => 'P@ssw0rd!']);
        self::assertResponseRedirects();
    }

    private function setPermission(KernelBrowser $client, User $staff, string $choice): void
    {
        $form = $client->request('GET', '/admin/shop/catalog-access');
        self::assertResponseIsSuccessful();
        $client->request('POST', '/admin/shop/catalog-access', [
            '_token' => $form->filterXPath('//input[@name="_token"]')->first()->attr('value'),
            'user_id' => $staff->getId(),
            'permission' => $choice,
        ]);
        self::assertResponseRedirects('/admin/shop/catalog-access?saved=1', 303);
    }

    private function product(EntityManagerInterface $em, int $siteId, string $name): ShopProduct
    {
        $category = new ShopCategory($siteId, 'Test', 'test');
        $product = new ShopProduct($siteId, $category, $name, 'Original description', 1000, null, null, 1, 1, 10);
        $product->setIsPublicActive(false);
        $em->persist($category);
        $em->persist($product);
        $em->flush();

        return $product;
    }
}
