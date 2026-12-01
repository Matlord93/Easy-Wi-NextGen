<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Message\SendTemplateMailMessage;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Application\Billing\DunningWorkflow;
use App\Module\Core\Application\Billing\PaymentRecorder;
use App\Module\Core\Domain\Entity\CustomerProfile;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Invoice;
use App\Module\Core\Domain\Entity\InvoiceArchive;
use App\Module\Core\Domain\Entity\InvoicePreferences;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\RentalAccount;
use App\Module\Core\Domain\Entity\ShopCategory;
use App\Module\Core\Domain\Entity\ShopContract;
use App\Module\Core\Domain\Entity\ShopCoupon;
use App\Module\Core\Domain\Entity\ShopOrder;
use App\Module\Core\Domain\Entity\ShopProduct;
use App\Module\Core\Domain\Entity\Site;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\PaymentStatus;
use App\Module\Core\Domain\Enum\ShopOrderStatus;
use App\Module\Core\Domain\Enum\ShopOrderType;
use App\Module\Core\Domain\Enum\ShopProductKind;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class ShopCmsHttpTest extends AbstractWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSite();
        self::bootKernel();
        $this->resetShop();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new ModuleSetting('shop', '1.0.0', true));
        $em->flush();
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        if (null !== self::$kernel) {
            $this->resetShop();
        }
        parent::tearDown();
    }

    public function testShopEditorsRetainTargetsAndRejectUnsignedChanges(): void
    {
        $client = self::createClient();
        $this->loginAsRole($client, 'admin');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $instance = $this->seedInstance();
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $category = new ShopCategory($site->getId(), 'Workspace category', 'workspace-category');
        $category->configure('Hidden catalogue category', false);
        $product = new ShopProduct($site->getId(), $category, 'Workspace product', 'Editor fixture', 500, $instance->getTemplate(), $instance->getNode(), 1, 2, 20);
        $em->persist($category);
        $em->persist($product);
        $em->flush();
        foreach (['products' => $product->getId(), 'categories' => $category->getId()] as $kind => $id) {
            $index = $client->request('GET', '/admin/shop/'.$kind);
            self::assertResponseIsSuccessful();
            if ('products' === $kind) {
                self::assertCount(count(\App\Module\Core\Domain\Enum\ShopProductKind::cases()), $index->filterXPath('//*[@data-shop-kind]'));
                self::assertCount(0, $index->filterXPath('//form'));
            } else {
                self::assertCount(1, $index->filterXPath('//*[@id="shop-'.$kind.'-table"]'));
                self::assertCount(1, $index->filterXPath('//*[@id="shop-'.$kind.'-form"]'));
            }
            for ($refresh = 0; $refresh < 2; ++$refresh) {
                $table = $client->request('GET', '/admin/shop/'.$kind.'/table');
                self::assertResponseIsSuccessful();
                self::assertCount(1, $table->filterXPath('//*[@id="shop-'.$kind.'-table"]'));
                $editor = $client->request('GET', '/admin/shop/'.$kind.'/'.$id.'/edit');
                if ('products' === $kind) {
                    self::assertResponseRedirects('/admin/shop/rental-products/gameserver/'.$id.'/edit', 303);
                    $editor = $client->followRedirect();
                    self::assertCount(1, $editor->filterXPath('//form[@data-shop-editor="gameserver"]'));
                } else {
                    self::assertResponseIsSuccessful();
                    self::assertCount(1, $editor->filterXPath('//*[@id="shop-'.$kind.'-form"]//form'));
                }
            }
            $client->request('POST', '/admin/shop/'.$kind.'/'.$id, ['_token' => 'invalid']);
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testAdminCanReleaseAndClearCompatibleGamesForFutureRentals(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loginAsRole($client, 'admin');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $instance = $this->seedInstance();
        $node = $instance->getNode();
        $node->recordHeartbeat(['os' => 'linux'], 'test', null);
        $default = $instance->getTemplate();
        $default->setSupportedOs(['linux']);
        $default->setRequiredPorts([['name' => 'game', 'protocol' => 'udp']]);
        $compatible = new Template('shop-alternative', 'Alternative', '', null, null, [
            ['name' => 'game', 'protocol' => 'tcp'],
            ['name' => 'query', 'protocol' => 'udp'],
        ], './server', [], [], [], [], 'true', 'true', [], [], [], [], ['linux']);
        $incompatible = new Template('shop-incompatible', 'Windows Only', '', null, null, [], './server', [], [], [], [], 'true', 'true', [], [], [], [], ['windows']);
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $category = new ShopCategory($site->getId(), 'Games', 'games');
        $product = new ShopProduct($site->getId(), $category, 'Games to test', 'Editor fixture', 500, $default, $node, 1, 2, 20);
        foreach ([$compatible, $incompatible, $category, $product] as $item) {
            $em->persist($item);
        }
        $em->flush();

        $productId = $product->getId();
        $productOptions = static fn (): array => self::getContainer()->get(EntityManagerInterface::class)->find(ShopProduct::class, $productId)->getProvisioningOptions();
        $path = '/admin/shop/rental-products/gameserver/'.$productId.'/edit';
        $editor = $client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $editor->filterXPath('//select[@name="game_template_ids[]" and @multiple]'));
        self::assertSame('usage', $editor->filterXPath('//select[@name="billing_policy"]/option[@selected]')->attr('value'));
        $input = [
            '_token' => $editor->filterXPath('//form[@data-shop-editor="gameserver"]//input[@name="_token"]')->attr('value'),
            'kind' => 'gameserver', 'product_id' => $product->getId(), 'category_id' => $category->getId(),
            'name' => $product->getName(), 'description' => $product->getDescription(), 'price' => '5,00',
            'node_id' => $node->getId(), 'template_id' => $default->getId(), 'slots' => 32,
            'edit_game_templates' => '1', 'active' => '1', 'public' => '1', 'customer' => '1',
        ];
        $client->request('POST', $path, $input + ['game_template_ids' => [$incompatible->getId()]]);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayNotHasKey('game_template_ids', $productOptions());

        $client->request('POST', $path, $input + ['billing_policy' => ['monthly_prepaid']]);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayNotHasKey('billing_policy', $productOptions());

        $client->request('POST', $path, $input + ['game_template_ids' => [$compatible->getId(), $compatible->getId()], 'billing_policy' => 'monthly_prepaid']);
        self::assertResponseRedirects($path.'?saved=1', 303);
        $allowed = [$default->getId(), $compatible->getId()];
        sort($allowed, SORT_NUMERIC);
        self::assertSame(implode(',', $allowed), $productOptions()['game_template_ids'] ?? null);
        $saved = $client->followRedirect();
        self::assertSame((string) $compatible->getId(), $saved->filterXPath('//select[@name="game_template_ids[]"]/option[@selected]')->attr('value'));
        self::assertSame('monthly_prepaid', $saved->filterXPath('//select[@name="billing_policy"]/option[@selected]')->attr('value'));

        $client->request('POST', $path, array_diff_key($input, ['edit_game_templates' => true]));
        self::assertResponseRedirects($path.'?saved=1', 303);
        self::assertSame(implode(',', $allowed), $productOptions()['game_template_ids'] ?? null);
        self::assertSame('monthly_prepaid', $productOptions()['billing_policy'] ?? null);

        $client->request('POST', $path, $input + ['billing_policy' => 'choice']);
        self::assertResponseRedirects($path.'?saved=1', 303);
        self::assertSame('', $productOptions()['game_template_ids'] ?? null);
        self::assertSame('choice', $productOptions()['billing_policy'] ?? null);
    }

    public function testCmsBlockWorkspaceAndFragmentsKeepTargetsAndBlockData(): void
    {
        $client = self::createClient();
        $this->loginAsRole($client, 'admin');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $page = new \App\Module\Core\Domain\Entity\CmsPage($site, 'Workspace blocks', 'workspace-blocks', false);
        $block = new \App\Module\Core\Domain\Entity\CmsBlock($page, 'hero', '', 1);
        $block->setVersion(2);
        $block->setPayloadJson(['headline' => 'Workspace headline', 'subheadline' => 'Kept content', 'backgroundImagePath' => '', 'ctaText' => 'Continue', 'ctaUrl' => '/shop']);
        $em->persist($page);
        $em->persist($block);
        $em->flush();
        $index = $client->request('GET', '/admin/cms/pages');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $index->filterXPath('//*[@id="cms-pages-table"]'));
        self::assertCount(1, $index->filterXPath('//*[@id="cms-page-form"]'));
        $view = $client->request('GET', '/admin/cms/pages/'.$page->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $view->filterXPath('//*[@id="cms-blocks-table"]'));
        self::assertCount(1, $view->filterXPath('//*[@id="cms-block-form"]'));
        for ($refresh = 0; $refresh < 2; ++$refresh) {
            $table = $client->request('GET', '/admin/cms/pages/'.$page->getId().'/blocks/table');
            self::assertResponseIsSuccessful();
            self::assertCount(1, $table->filterXPath('//*[@id="cms-blocks-table"]'));
            self::assertSame('Workspace headline · Kept content', trim($table->filterXPath('//tbody/tr/td')->eq(2)->text()));
            $editor = $client->request('GET', '/admin/cms/pages/'.$page->getId().'/blocks/'.$block->getId().'/edit');
            self::assertResponseIsSuccessful();
            self::assertCount(1, $editor->filterXPath('//*[@id="cms-block-form"]//form'));
            self::assertSame('Workspace headline', $editor->filterXPath('//input[@name="hero_headline"]')->attr('value'));
            self::assertSame('2', $editor->filterXPath('//select[@name="version"]/option[@selected]')->attr('value'));
        }
    }

    public function testCmsBlockWorkspaceRejectsOtherSitesAndCustomers(): void
    {
        $client = self::createClient();
        $this->loginAsRole($client, 'admin');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $foreignSite = new Site('Foreign workspace', 'foreign-workspace.example.test');
        $own = new \App\Module\Core\Domain\Entity\CmsPage($site, 'Own workspace', 'own-workspace', false);
        $foreign = new \App\Module\Core\Domain\Entity\CmsPage($foreignSite, 'Private foreign page', 'foreign-workspace', false);
        $block = new \App\Module\Core\Domain\Entity\CmsBlock($foreign, 'text', 'PRIVATE-FOREIGN-CONTENT', 1);
        foreach ([$foreignSite, $own, $foreign, $block] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        foreach (['', '/blocks/table', '/blocks/form', '/blocks/'.$block->getId().'/edit'] as $suffix) {
            $client->request('GET', '/admin/cms/pages/'.$foreign->getId().$suffix);
            self::assertResponseStatusCodeSame(404);
            self::assertStringNotContainsString('PRIVATE-FOREIGN-CONTENT', $client->getResponse()->getContent());
        }
        $client->request('GET', '/admin/cms/pages/'.$own->getId().'/blocks/'.$block->getId().'/edit');
        self::assertResponseStatusCodeSame(404);
        $client->getCookieJar()->clear();
        $this->loginAsRole($client, 'customer');
        foreach (['', '/blocks/table', '/blocks/form', '/blocks/'.$block->getId().'/edit'] as $suffix) {
            $client->request('GET', '/admin/cms/pages/'.$own->getId().$suffix);
            self::assertContains($client->getResponse()->getStatusCode(), [401, 403]);
            self::assertStringNotContainsString('PRIVATE-FOREIGN-CONTENT', $client->getResponse()->getContent());
        }
    }

    private function resetShop(): void
    {
        $db = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $db->executeStatement("DELETE FROM cms_blocks WHERE type='shop_products'");
        foreach (['registrar_operations', 'registrar_contacts', 'rental_capacity_leases', 'wallet_entries', 'rental_notices', 'shop_domain_terms', 'shop_contracts', 'payment_checkouts', 'wallet_topups', 'rental_credits', 'rental_accounts', 'shop_orders', 'payment_checkouts', 'shop_rentals', 'shop_product_variants', 'shop_products', 'shop_categories', 'shop_coupons', 'rental_capacity_pools'] as $table) {
            $db->executeStatement('DELETE FROM '.$table);
        }
        $db->executeStatement("DELETE FROM module_settings WHERE module_key IN ('cms', 'billing', 'shop')");
        $db->executeStatement("DELETE FROM app_settings WHERE setting_key='shop_payment_options'");
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    public function testCmsCanBeDisabledWithoutDisablingPanelOrPaymentCallbacks(): void
    {
        $client = self::createClient();
        $this->loginAsRole($client, 'admin');
        $client->request('POST', '/admin/cms/settings/mode', ['enabled' => '0']);
        self::assertResponseStatusCodeSame(403);
        $crawler = $client->request('GET', '/admin/cms/settings');
        self::assertResponseIsSuccessful();
        $token = $crawler->filterXPath('//form[@action="/admin/cms/settings/mode"]//input[@name="_token"]')->attr('value');
        $client->request('POST', '/admin/cms/settings/mode', ['_token' => $token]);
        self::assertResponseRedirects('/admin/cms/settings?saved=1', 303);
        $client->request('GET', '/blog');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/shop');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/admin/cms/settings');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/');
        self::assertResponseRedirects('/admin');
        $client->request('POST', '/billing/webhook/stripe', content: '{}');
        self::assertResponseStatusCodeSame(401);
        $client->request('GET', '/billing/paypal/return/'.str_repeat('a', 48).'?token=FORGED');
        self::assertResponseRedirects('/customer/billing?payment=unconfirmed', 303);
        $client->request('GET', '/login');
        self::assertNotSame(404, $client->getResponse()->getStatusCode());
    }

    public function testShopAdminSettingsAndManagementRenderAndWritesRequireCsrf(): void
    {
        $client = self::createClient();
        $this->loginAsRole($client, 'admin');
        $client->request('GET', '/admin/shop/settings');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Klarna', $client->getResponse()->getContent());
        $client->request('GET', '/admin/shop/manage');
        self::assertResponseIsSuccessful();
        foreach (['/admin/shop/contracts', '/admin/shop/rental-products', '/admin/shop/operations', '/admin/shop/registrar'] as $path) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
        }
        foreach (['/admin/shop/contracts', '/admin/shop/rental-products', '/admin/shop/operations', '/admin/shop/registrar', '/admin/shop/settings', '/admin/shop/manage', '/admin/shop/products', '/admin/shop/categories'] as $path) {
            $client->request('POST', $path);
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testPublicCatalogAndCustomerCheckoutKeepTenantAndPaymentBoundaries(): void
    {
        $client = self::createClient();
        $this->loginAsRole($client, 'customer');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $instance = $this->seedInstance();
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $em->persist(new \App\Module\Core\Domain\Entity\RentalCapacityPool('agent:'.$instance->getNode()->getId(), ['cpu' => 1000, 'ram_mib' => 10000000, 'disk_mib' => 10000000, 'ports' => 10000, 'ipv4' => 1000, 'slots' => 10000, 'systems' => 1000]));
        $category = new ShopCategory($site->getId(), 'Games', 'games');
        $em->persist($category);
        $product = new ShopProduct($site->getId(), $category, 'HTTP game package', 'Server package', 500, $instance->getTemplate(), $instance->getNode(), 1, 2, 20, null, true, true, true);
        $em->persist($product);
        $em->flush();
        $id = $product->getId();
        $home = $em->getRepository(\App\Module\Core\Domain\Entity\CmsPage::class)->findOneBy(['site' => $site, 'slug' => 'startseite']);
        $block = new \App\Module\Core\Domain\Entity\CmsBlock($home, 'shop_products', '', 0);
        $block->setVersion(2);
        $block->setPayloadJson(['limit' => 3]);
        $em->persist($block);
        $em->flush();
        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('HTTP game package', $client->getResponse()->getContent());

        $client->request('GET', '/shop');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('HTTP game package', $client->getResponse()->getContent());
        $client->request('GET', '/marketplace');
        self::assertResponseIsSuccessful();
        $crawler = $client->request('GET', '/marketplace/checkout?product_id='.$id);
        $preview = $crawler->filterXPath('//form[input[@name="stage" and @value="preview"]]')->form(['billing_mode' => 'wallet']);
        $crawler = $client->submit($preview);
        self::assertResponseIsSuccessful();
        self::assertSame('wallet', $crawler->filterXPath('//form[input[@name="stage" and @value="profile"]]//input[@name="billing_mode"]')->attr('value'));
        $crawler = $client->request('GET', '/shop/products/'.$id);
        self::assertResponseIsSuccessful();
        $form = $crawler->filterXPath('//form[input[@name="stage" and @value="profile"]]')->form([
            'firstname' => 'Ada', 'lastname' => 'Lovelace', 'address' => 'Musterstraße 1', 'postal' => '10115',
            'city' => 'Berlin', 'country' => 'DE',
        ]);
        $client->submit($form);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ShopOrder::class)->count([]));
        $crawler = $client->followRedirect();
        $form = $crawler->filterXPath('//form[input[@name="stage" and @value="order"]]')->form(['rental_terms' => '1']);
        $values = $form->getPhpValues();
        $client->submit($form);
        self::assertResponseStatusCodeSame(303);
        $location = $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/shop/contracts/', $location);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Mietvertrag', $client->getResponse()->getContent());
        $client->request('POST', '/shop/products/'.$id, $values);
        self::assertResponseRedirects($location, 303);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame(1, $em->getRepository(ShopOrder::class)->count([]));
        self::assertSame(1, $em->getRepository(\App\Module\Core\Domain\Entity\ShopContract::class)->count([]));
        self::assertSame(2, $em->getRepository(Instance::class)->count([]));
        $contract = $em->getRepository(\App\Module\Core\Domain\Entity\ShopContract::class)->findOneBy([]);
        $contractId = $contract->getId();
        $em->getRepository(ModuleSetting::class)->findOneBy(['moduleKey' => 'shop'])->setEnabled(false);
        $em->flush();

        $crawler = $client->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();
        $contractsLink = $crawler->filterXPath('//nav[contains(@class,"ng-sidebar__nav")]//details[@open]//a[@href="/marketplace/contracts"]');
        self::assertCount(1, $contractsLink);
        self::assertSame('Mietverträge', $contractsLink->text());
        $crawler = $client->click($contractsLink->link());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//a[@href="/marketplace/contracts"][@aria-current="page"]'));
        self::assertCount(0, $crawler->filterXPath('//main//a[@href="/marketplace"]'));
        $contractLink = $crawler->filterXPath('//tbody//a[@href="/marketplace/contracts/'.$contractId.'"]')->first();
        self::assertSame('HTTP game package', $contractLink->text());
        $crawler = $client->click($contractLink->link());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//a[@href="/marketplace/contracts"][@aria-current="page"]'));
        $client->submit($crawler->filterXPath('//form[input[@name="_token"]]')->form());
        self::assertResponseRedirects('/marketplace/contracts/'.$contractId, 303);
        $contract = self::getContainer()->get(EntityManagerInterface::class)->find(\App\Module\Core\Domain\Entity\ShopContract::class, $contractId);
        self::assertNotNull($contract->getCancelledAt());
        self::assertSame('ended', $contract->getStatus());

        $client->request('POST', '/marketplace/order', ['product_id' => $id]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnonymousCmsContractSelectionIsRestoredAfterLoginWithoutPlacingAnOrder(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $instance = $this->seedInstance();
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $em->persist(new \App\Module\Core\Domain\Entity\RentalCapacityPool('agent:'.$instance->getNode()->getId(), ['cpu' => 1000, 'ram_mib' => 10000000, 'disk_mib' => 10000000, 'ports' => 10000, 'ipv4' => 1000, 'slots' => 10000, 'systems' => 1000]));
        $category = new ShopCategory($site->getId(), 'Voice', 'voice');
        $em->persist($category);
        $product = new ShopProduct($site->getId(), $category, 'Public contract', '', 500, $instance->getTemplate(), $instance->getNode(), 1, 2, 20, null, true, true, true);
        $em->persist($product);
        $em->flush();
        $productId = $product->getId();
        $alternativeId = (string) $this->enableAlternativeCheckoutGame($product)->getId();
        $crawler = $client->request('GET', '/shop/products/'.$productId.'?billing_mode=wallet');
        self::assertResponseIsSuccessful();
        $crawler = $client->submit($crawler->filterXPath('//form[input[@name="stage" and @value="preview"]]')->form(['game_template_id' => $alternativeId]));
        self::assertResponseIsSuccessful();
        $form = $crawler->filterXPath('//form[input[@name="stage" and @value="account"]]')->form();
        $client->submit($form);
        self::assertResponseStatusCodeSame(303);
        $location = $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/login?target=', $location);
        $target = rawurldecode(substr($location, strlen('/login?target=')));
        self::assertStringStartsWith('/shop/products/'.$productId.'?intent=', $target);
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ShopOrder::class)->count([]));
        $this->loginAsRole($client, 'customer');
        $crawler = $client->request('GET', $target);
        self::assertResponseIsSuccessful();
        $profile = $crawler->filterXPath('//form[input[@name="stage" and @value="profile"]]');
        self::assertSame('wallet', $profile->filterXPath('.//input[@name="billing_mode"]')->attr('value'));
        self::assertSame($alternativeId, $profile->filterXPath('.//input[@name="game_template_id"]')->attr('value'));
        $client->submit($profile->form([
            'firstname' => 'Ada', 'lastname' => 'Lovelace', 'address' => 'Musterstraße 1',
            'postal' => '10115', 'city' => 'Berlin', 'country' => 'DE',
        ]));
        self::assertResponseStatusCodeSame(303);
        $final = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame($alternativeId, $final->filterXPath('//form[input[@name="stage" and @value="order"]]//input[@name="game_template_id"]')->attr('value'));
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ShopOrder::class)->count([]));
    }

    public function testUnauthenticatedCheckoutRetainsItsProductAcrossLogin(): void
    {
        $client = self::createClient();
        $target = '/marketplace/checkout?product_id=42&months=3';
        $client->request('GET', $target);
        self::assertResponseRedirects('/login?target='.rawurlencode($target));
    }

    public function testFirstTimeCustomerCanBrowseAndConfigurePanelProductsWithCmsDisabled(): void
    {
        $client = self::createClient();
        $customer = $this->loginAsRole($client, 'customer');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $customer->setCustomerAccessEnabled(true);
        $em->persist(new ModuleSetting('cms', '1.0.0', false));
        $instance = $this->seedInstance();
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $em->persist(new \App\Module\Core\Domain\Entity\RentalCapacityPool('agent:'.$instance->getNode()->getId(), ['cpu' => 1000, 'ram_mib' => 10000000, 'disk_mib' => 10000000, 'ports' => 10000, 'ipv4' => 1000, 'slots' => 10000, 'systems' => 1000]));
        $category = new ShopCategory($site->getId(), 'Games', 'panel-games');
        $inactive = new ShopCategory($site->getId(), 'Inactive', 'inactive-panel-games');
        $inactive->configure('', false);
        $em->persist($category);
        $em->persist($inactive);
        $panelProduct = new ShopProduct($site->getId(), $category, 'Panel only game', 'Customer panel offer', 500, $instance->getTemplate(), $instance->getNode(), 1, 2, 20, isPublicActive: false);
        $publicProduct = new ShopProduct($site->getId(), $category, 'CMS only game', '', 500, $instance->getTemplate(), $instance->getNode(), 1, 2, 20, isCustomerActive: false);
        $inactiveProduct = new ShopProduct($site->getId(), $inactive, 'Unavailable category game', '', 500, $instance->getTemplate(), $instance->getNode(), 1, 2, 20);
        $em->persist($panelProduct);
        $em->persist($publicProduct);
        $em->persist($inactiveProduct);
        $em->flush();
        $alternative = $this->enableAlternativeCheckoutGame($panelProduct);
        $alternativeId = (string) $alternative->getId();

        $client->request('GET', '/shop');
        self::assertResponseStatusCodeSame(404);
        $dashboard = $client->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $dashboard->filterXPath('//nav[contains(@class,"ng-sidebar__nav")]//a[@href="/marketplace"]'));
        self::assertCount(0, $dashboard->filterXPath('//main//a[@href="/shop"]'));
        $catalogLink = $dashboard->filterXPath('//main//a[@href="/marketplace"]');
        self::assertCount(1, $catalogLink);
        $catalog = $client->click($catalogLink->link());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Panel only game', $catalog->text());
        self::assertStringNotContainsString('CMS only game', $catalog->text());
        self::assertStringNotContainsString('Unavailable category game', $catalog->text());
        $productLink = $catalog->filterXPath('//main//a[@href="/marketplace/products/'.$panelProduct->getId().'"]');
        $product = $client->click($productLink->link());
        self::assertResponseIsSuccessful();
        self::assertSame('Panel only game', $product->filterXPath('//main//h1')->text());
        $checkout = $client->click($product->filterXPath('//main//a[@href="/marketplace/contracts/new/'.$panelProduct->getId().'"]')->link());
        self::assertResponseIsSuccessful();
        $preview = $checkout->filterXPath('//main//form[input[@name="stage" and @value="preview"]]')->form(['billing_mode' => 'wallet', 'game_template_id' => $alternativeId]);
        $quote = $client->submit($preview);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $quote->filterXPath('//main//form[input[@name="stage" and @value="profile"]]//input[@name="billing_mode" and @value="wallet"]'));
        $confirmation = $quote->filterXPath('//main//form[input[@name="stage" and @value="profile"]]');
        self::assertSame($alternativeId, $confirmation->filterXPath('.//input[@name="game_template_id"]')->attr('value'));
        self::assertStringContainsString($alternative->getDisplayName(), $quote->filterXPath('//main//form[input[@name="stage" and @value="profile"]]/ancestor::section[1]')->text());
        $legacyToken = self::getContainer()->get(CsrfTokenManagerInterface::class)->getToken('shop')->getValue();
        $client->request('POST', '/marketplace/order', ['_token' => $legacyToken, 'product_id' => $panelProduct->getId(), 'terms' => '1']);
        self::assertResponseRedirects('/marketplace/contracts/new/'.$panelProduct->getId(), 303);
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ShopOrder::class)->count([]));

        $client->request('GET', '/marketplace/products/'.$publicProduct->getId());
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/marketplace/contracts/new/'.$inactiveProduct->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testShopRegistrationStoresBillingDataAndReturnsToTheSelectedPlanAfterVerification(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $transport = new InMemoryTransport();
        self::getContainer()->set('messenger.transport.async', $transport);
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_REGISTRATION_ENABLED => true,
            AppSettingsService::KEY_ANTI_ABUSE_ENABLE_POW_REGISTRATION => false,
            AppSettingsService::KEY_ANTI_ABUSE_ENABLE_CAPTCHA_REGISTRATION => false,
            AppSettingsService::KEY_ANTI_ABUSE_MIN_SUBMIT_SECONDS => 1,
        ]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $instance = $this->seedInstance();
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $em->persist(new \App\Module\Core\Domain\Entity\RentalCapacityPool('agent:'.$instance->getNode()->getId(), ['cpu' => 1000, 'ram_mib' => 10000000, 'disk_mib' => 10000000, 'ports' => 10000, 'ipv4' => 1000, 'slots' => 10000, 'systems' => 1000]));
        $category = new ShopCategory($site->getId(), 'Games', 'registration-games');
        $product = new ShopProduct($site->getId(), $category, 'Registration product', '', 500, $instance->getTemplate(), $instance->getNode(), 1, 2, 20);
        $em->persist($category);
        $em->persist($product);
        $em->flush();
        $alternativeId = (string) $this->enableAlternativeCheckoutGame($product)->getId();

        $page = $client->request('GET', '/shop/products/'.$product->getId().'?billing_mode=wallet');
        $page = $client->submit($page->filterXPath('//form[input[@name="stage" and @value="preview"]]')->form(['game_template_id' => $alternativeId]));
        self::assertResponseIsSuccessful();
        $client->submit($page->filterXPath('//form[input[@name="stage" and @value="account"]]//button[@name="register"]')->form());
        self::assertResponseStatusCodeSame(303);
        $register = $client->followRedirect();
        self::assertResponseIsSuccessful();
        $target = $register->filterXPath('//input[@name="target"]')->attr('value');
        self::assertStringStartsWith('/shop/products/'.$product->getId().'?intent=', $target);
        self::assertCount(0, $register->filterXPath('//a[contains(@href,"account=member")]'));
        sleep(1);
        $client->submit($register->filterXPath('//form[@method="post"]')->form([
            'email' => 'shop-onboarding@example.test', 'password' => 'P@ssw0rd!', 'password_confirm' => 'P@ssw0rd!',
            'firstname' => 'Ada', 'lastname' => 'Lovelace', 'address' => 'Musterstraße 1', 'postal' => '10115',
            'city' => 'Berlin', 'country' => 'DE', 'company' => 'Analytical Engine', 'vat_id' => 'DE123456789',
            'phone' => '+49 30 123456', 'consents' => '1',
        ]));
        self::assertResponseIsSuccessful();
        $envelopes = $transport->getSent();
        self::assertCount(1, $envelopes);
        $mail = $envelopes[0]->getMessage();
        self::assertInstanceOf(SendTemplateMailMessage::class, $mail);
        $verification = $mail->getContext()['verification_url'];
        $user = $em->getRepository(\App\Module\Core\Domain\Entity\User::class)->findOneBy(['email' => 'shop-onboarding@example.test']);
        self::assertTrue($user->isEmailVerificationPending());
        self::assertFalse($user->isCustomerAccessEnabled());
        self::assertSame('Ada Lovelace', $user->getName());
        $profile = $em->getRepository(CustomerProfile::class)->findOneBy(['customer' => $user]);
        self::assertSame('Musterstraße 1', $profile->getAddress());
        self::assertSame('DE123456789', $profile->getVatId());
        self::assertSame('de_DE', $em->getRepository(InvoicePreferences::class)->findOneBy(['customer' => $user])->getLocale());
        self::assertSame(0, $em->getRepository(ShopOrder::class)->count([]));

        $client->getCookieJar()->clear();
        $client->request('GET', $verification);
        self::assertResponseRedirects('/login?target='.rawurlencode($target));
        $client->followRedirect();
        self::assertStringContainsString('Deine E-Mail-Adresse ist bestätigt', $client->getResponse()->getContent());
        $client->request('POST', '/login', ['email' => $user->getEmail(), 'password' => 'P@ssw0rd!', 'target' => $target]);
        self::assertResponseRedirects($target);
        $final = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('wallet', $final->filterXPath('//form[input[@name="stage" and @value="order"]]//input[@name="billing_mode"]')->attr('value'));
        self::assertSame($alternativeId, $final->filterXPath('//form[input[@name="stage" and @value="order"]]//input[@name="game_template_id"]')->attr('value'));
        $verifiedUser = $em->getRepository(\App\Module\Core\Domain\Entity\User::class)->findOneBy(['email' => 'shop-onboarding@example.test']);
        self::assertTrue($verifiedUser->isCustomerAccessEnabled());
        self::assertSame(0, $em->getRepository(ShopOrder::class)->count([]));
    }

    public function testMonthlyPrepaidGameserverShowsOnlyFlatRateAndRejectsOtherBillingModes(): void
    {
        $client = self::createClient();
        $product = $this->seedMonthlyPrepaidGameserverOffer($this->loginAsRole($client, 'customer'));
        $url = '/marketplace/contracts/new/'.$product->getId();
        $checkout = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame(['monthly_prepaid'], $checkout->filterXPath('//select[@name="billing_mode"]/option')->extract(['value']));
        $summary = $checkout->filterXPath('//form[input[@name="stage" and @value="profile"]]/ancestor::section[1]')->text();
        self::assertStringContainsString('12,99 EUR für die ersten 30 Tage', $summary);
        self::assertStringNotContainsString('angefangene Minute', $summary);
        self::assertStringNotContainsString('Rechnung nach Nutzung', $summary);
        $previewToken = $checkout->filterXPath('//form[input[@name="stage" and @value="preview"]]//input[@name="_token"]')->attr('value');
        $client->request('POST', $url, ['_token' => $previewToken, 'stage' => 'preview', 'billing_mode' => 'postpaid']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Ungültige Zahlungsweise.', (string) $client->getResponse()->getContent());

        $legacyToken = self::getContainer()->get(CsrfTokenManagerInterface::class)->getToken('shop')->getValue();
        $client->request('POST', '/marketplace/order', ['_token' => $legacyToken, 'product_id' => $product->getId(), 'terms' => '1']);
        self::assertResponseRedirects($url, 303);
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ShopOrder::class)->count([]));
    }

    public function testVoucherCoversTheFirstAdvanceInvoiceAndReplayingTheOrderShowsTheSameContract(): void
    {
        $client = self::createClient();
        $product = $this->seedMonthlyPrepaidGameserverOffer($this->loginAsRole($client, 'customer'), withVoucher: true);
        $url = '/marketplace/contracts/new/'.$product->getId();
        $checkout = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame(['monthly_prepaid'], $checkout->filterXPath('//select[@name="billing_mode"]/option')->extract(['value']));
        $preview = $checkout->filterXPath('//form[input[@name="stage" and @value="preview"]]')->form(['coupon' => 'FIRST-PERIOD']);
        $checkout = $client->submit($preview);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('0,00 EUR für die ersten 30 Tage', $checkout->text());
        self::assertStringContainsString('Danach kosten 30 Tage 12,99 EUR.', $checkout->text());
        self::assertStringContainsString('Der Gutschein deckt die erste Rechnung vollständig ab.', $checkout->text());
        $profile = $checkout->filterXPath('//form[input[@name="stage" and @value="profile"]]')->form([
            'firstname' => 'Ada', 'lastname' => 'Lovelace', 'address' => 'Musterstraße 1',
            'postal' => '10115', 'city' => 'Berlin', 'country' => 'DE',
        ]);
        $client->submit($profile);
        self::assertResponseStatusCodeSame(303);
        $checkout = $client->followRedirect();
        $order = $checkout->selectButton('Mit Gutschein verbindlich bestellen')->form(['rental_terms' => true]);
        $client->submit($order);
        self::assertResponseStatusCodeSame(303);
        $contractUrl = $client->getResponse()->headers->get('Location');
        self::assertIsString($contractUrl);
        $contractId = (int) basename($contractUrl);

        try {
            $contract = $client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Die Rechnung ist vollständig durch den Gutschein gedeckt.', $contract->text());
            self::assertCount(1, $contract->selectButton('Bestellung aufheben'));
            self::assertCount(1, $contract->selectLink('Meine Rechnungen'));
            $client->submit($order);
            self::assertResponseRedirects($contractUrl, 303);
            self::assertSame(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ShopOrder::class)->count([]));
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $created = $em->find(ShopContract::class, $contractId);
            if ($created instanceof ShopContract && $created->getPrepaymentInvoice() !== null) {
                $invoice = $created->getPrepaymentInvoice();
                $archive = $em->getRepository(InvoiceArchive::class)->findOneBy(['invoice' => $invoice]);
                if ($archive !== null) {
                    $em->remove($archive);
                }
                $em->remove($created);
                $em->remove($invoice);
                $em->flush();
            }
        }
    }

    private function seedMonthlyPrepaidGameserverOffer(User $customer, bool $withVoucher = false): ShopProduct
    {
        $customer->setCustomerAccessEnabled(true);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $instance = $this->seedInstance();
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $em->persist(new \App\Module\Core\Domain\Entity\RentalCapacityPool('agent:'.$instance->getNode()->getId(), ['cpu' => 1000, 'ram_mib' => 10000000, 'disk_mib' => 10000000, 'ports' => 10000, 'ipv4' => 1000, 'slots' => 10000, 'systems' => 1000]));
        $category = new ShopCategory($site->getId(), 'Games', 'prepaid-games');
        $product = new ShopProduct($site->getId(), $category, 'Gameserver monthly', '', 1299, $instance->getTemplate(), $instance->getNode(), 1, 2, 20);
        $product->configureKind(ShopProductKind::Gameserver, ['billing_policy' => 'monthly_prepaid']);
        $em->persist($category);
        $em->persist($product);
        if ($withVoucher) {
            $em->persist(new ShopCoupon($site->getId(), 'FIRST-PERIOD', 'percent', 100, maximumUses: 1));
        }
        $em->flush();

        return $product;
    }

    public function testCustomerCanPayTheirAdvanceInvoiceFromTheContract(): void
    {
        $client = self::createClient();
        $customerId = $this->loginAsRole($client, 'customer')->getId();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $customer = $em->find(User::class, $customerId);
        $customer->setCustomerAccessEnabled(true);
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $instance = $this->seedInstance();
        $category = new ShopCategory($site->getId(), 'Games', 'prepaid-invoice');
        $product = new ShopProduct($site->getId(), $category, 'Gameserver monthly', '', 1299, $instance->getTemplate(), $instance->getNode(), 1, 2, 20);
        $account = new RentalAccount($customer, 'EUR');
        $order = new ShopOrder($customer, $product, ShopOrderType::New, ShopOrderStatus::Pending, 1, 1299, 1299);
        $contract = new ShopContract($order, $account, ShopProductKind::Gameserver, 'monthly_prepaid', ['name' => $product->getName()], 1299);
        $invoice = new Invoice($customer, 'RENT-TEST-ADVANCE', 1299, 'EUR', new \DateTimeImmutable('+7 days'));
        $contract->requestPrepayment($invoice);
        $order->setContract($contract);
        foreach ([$category, $product, $account, $order, $invoice, $contract] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        $contractId = $contract->getId();
        $invoiceId = $invoice->getId();
        $contractUrl = '/marketplace/contracts/'.$contractId;
        $invoiceUrl = '/customer/billing/invoices/'.$invoiceId;
        $invoiceLink = sprintf('//a[@href="%s"]', $invoiceUrl);
        try {
            $detail = $client->request('GET', $contractUrl);
            self::assertResponseIsSuccessful();
            self::assertSame('Rechnung RENT-TEST-ADVANCE bezahlen', $detail->filterXPath($invoiceLink)->text());
            self::assertStringContainsString('Die Einrichtung beginnt, sobald die vollständige Zahlung bestätigt ist.', $detail->text());
            self::assertStringNotContainsString('Erfasste Nutzung', $detail->text());

            $billingPage = $client->click($detail->filterXPath($invoiceLink)->link());
            self::assertResponseIsSuccessful();
            $paymentForm = sprintf('//form[@action="%s/pay"]', $invoiceUrl);
            $form = $billingPage->filterXPath($paymentForm)->form(['provider' => 'bank_transfer']);
            $paymentValues = $form->getPhpValues();
            $client->submit($form);
            self::assertResponseRedirects($invoiceUrl.'?payment=manual', 303);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $em->getConnection()->update('invoices', ['due_date' => new \DateTimeImmutable('-1 day')], ['id' => $invoiceId], ['due_date' => Types::DATETIME_IMMUTABLE]);
            $billingPage = $client->request('GET', $invoiceUrl.'?payment=manual');
            self::assertResponseIsSuccessful();
            self::assertCount(0, $billingPage->filterXPath($paymentForm));
            self::assertStringContainsString('Die Zahlungsfrist ist abgelaufen.', $billingPage->text());
            $client->request('POST', $invoiceUrl.'/pay', $paymentValues);
            self::assertResponseRedirects($invoiceUrl, 303);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $invoice = $em->find(Invoice::class, $invoiceId);
            self::assertNull(self::getContainer()->get(DunningWorkflow::class)->apply($invoice));
            self::assertSame(1299, $invoice->getAmountDueCents());
            self::getContainer()->get(PaymentRecorder::class)->record($invoice, 'manual', 'ADVANCE-HTTP-TEST', 1299, 'EUR', PaymentStatus::Succeeded);
            $detail = $client->request('GET', $contractUrl);
            self::assertResponseIsSuccessful();
            self::assertSame('Rechnung RENT-TEST-ADVANCE ansehen', $detail->filterXPath($invoiceLink)->text());
            self::assertStringContainsString('Zahlung bestätigt.', $detail->text());
            $billingPage = $client->click($detail->filterXPath($invoiceLink)->link());
            self::assertResponseIsSuccessful();
            self::assertCount(0, $billingPage->filterXPath($paymentForm));

            $other = $this->createUser('advance-other@example.test', UserType::Customer);
            $client->getCookieJar()->clear();
            $client->request('GET', '/');
            $client->request('POST', '/login', ['email' => $other->getEmail(), 'password' => 'P@ssw0rd!']);
            $client->request('GET', $contractUrl);
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', $invoiceUrl);
            self::assertResponseStatusCodeSame(404);
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $em->remove($em->getReference(ShopContract::class, $contractId));
            $em->remove($em->getReference(Invoice::class, $invoiceId));
            $em->flush();
        }
    }

    private function enableAlternativeCheckoutGame(ShopProduct $product): Template
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $default = $product->getTemplate();
        $default->setSupportedOs(['linux']);
        $alternative = new Template('checkout-alternative', 'Selected game', '', null, null, [], './server', [], [], [], [], 'true', 'true', [], [], [], [], ['linux']);
        $em->persist($alternative);
        $em->flush();
        $product->configureKind(ShopProductKind::Gameserver, array_replace($product->getProvisioningOptions(), [
            'game_template_ids' => $default->getId().','.$alternative->getId(),
        ]));
        $em->flush();

        return $alternative;
    }

    public function testWalletFundingIsOwnerScopedAndBankCreditRequiresAnAdminConfirmedAmount(): void
    {
        $client = self::createClient();
        $customer = $this->loginAsRole($client, 'customer');
        $crawler = $client->request('GET', '/marketplace/wallet');
        self::assertResponseIsSuccessful();
        $client->request('POST', '/marketplace/wallet', ['amount' => '5.00']);
        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('X-EasyWi-Problem', 'form_expired');
        $crawler = $client->request('GET', '/marketplace/wallet');
        $form = $crawler->filterXPath('//form[input[@name="nonce"]]')->form(['amount' => '5.00']);
        $client->submit($form);
        self::assertResponseStatusCodeSame(303);
        $location = $client->getResponse()->headers->get('Location');
        $id = basename($location);
        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        $client->request('POST', $location, ['provider' => 'bank_transfer']);
        self::assertResponseStatusCodeSame(403);
        $crawler = $client->request('GET', $location);
        $client->submit($crawler->filterXPath('//form')->form(['provider' => 'bank_transfer']));
        self::assertResponseStatusCodeSame(303);
        $client->getCookieJar()->clear();
        $this->loginAsRole($client, 'admin');
        $crawler = $client->request('GET', '/admin/shop/operations');
        self::assertResponseIsSuccessful();
        $selector = '//form[input[@name="action" and @value="bank-confirm"] and input[@name="topup_id" and @value="'.$id.'"]]';
        $form = $crawler->filterXPath($selector)->form(['amount' => '1.00', 'reference' => 'bank-http-test-001']);
        $client->submit($form);
        self::assertResponseStatusCodeSame(422);
        $crawler = $client->request('GET', '/admin/shop/operations');
        $form = $crawler->filterXPath($selector)->form(['amount' => '5.00', 'reference' => 'bank-http-test-001']);
        $values = $form->getPhpValues();
        $client->submit($form);
        self::assertResponseRedirects('/admin/shop/operations?saved=1', 303);
        $client->request('POST', '/admin/shop/operations', $values);
        self::assertResponseStatusCodeSame(303);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $topup = $em->find(\App\Module\Core\Domain\Entity\WalletTopup::class, $id);
        self::assertSame(500, $topup->getAccount()->getBalanceCents());
        self::assertSame(1, $em->getRepository(\App\Module\Core\Domain\Entity\WalletEntry::class)->count([]));
        self::assertSame(0, $em->getRepository(\App\Module\Core\Domain\Entity\Invoice::class)->count([]));
        $client->getCookieJar()->clear();
        $other = $this->createUser('wallet-other@example.test', \App\Module\Core\Domain\Enum\UserType::Customer);
        $otherEmail = $other->getEmail();
        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => $otherEmail, 'password' => 'P@ssw0rd!']);
        $client->request('GET', $location);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/marketplace/wallet');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('bank-http-test-001', $client->getResponse()->getContent());
    }

    public function testAdminCannotPromiseRetentionForAnAlreadyQueuedDeletion(): void
    {
        $client = self::createClient();
        $this->loginAsRole($client, 'customer');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $instance = $this->seedInstance();
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $em->persist(new \App\Module\Core\Domain\Entity\RentalCapacityPool('agent:'.$instance->getNode()->getId(), ['cpu' => 1000, 'ram_mib' => 10000000, 'disk_mib' => 10000000, 'ports' => 10000, 'ipv4' => 1000, 'slots' => 10000, 'systems' => 1000]));
        $category = new ShopCategory($site->getId(), 'Retention', 'retention');
        $em->persist($category);
        $product = new ShopProduct($site->getId(), $category, 'Retention HTTP fixture', '', 500, $instance->getTemplate(), $instance->getNode(), 1, 2, 20);
        $em->persist($product);
        $em->flush();
        $customer = $em->getRepository(\App\Module\Core\Domain\Entity\User::class)->findOneBy(['email' => 'customer+forum@example.test']);
        $quote = self::getContainer()->get(\App\Module\Core\Application\Contracts\ContractQuote::class)->build($product, ['billing_mode' => 'postpaid'], true);
        $contract = self::getContainer()->get(\App\Module\Core\Application\Contracts\RentalContracts::class)->order($customer, $product, ['billing_mode' => 'postpaid'], bin2hex(random_bytes(16)), \App\Module\Core\Application\Contracts\ContractQuote::digest($quote));
        $contract->cleanupJobs([['system' => 'core', 'id' => 'already-queued-delete']]);
        $em->flush();
        $id = $contract->getId();
        $client->getCookieJar()->clear();
        $this->loginAsRole($client, 'admin');
        $crawler = $client->request('GET', '/admin/shop/operations');
        self::assertResponseIsSuccessful();
        $values = $crawler->filterXPath('//form[label/input[@name="contract_id"]]')->form()->getPhpValues();
        $values['contract_id'] = (string) $id;
        $values['action'] = 'hold';
        $client->request('POST', '/admin/shop/operations', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Die Bereinigung wurde bereits beauftragt.', $client->getResponse()->getContent());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $contract = $em->find(\App\Module\Core\Domain\Entity\ShopContract::class, $id);
        self::assertFalse($contract->isRetentionHold());
        $client->request('GET', '/admin/shop/operations');
        self::assertResponseIsSuccessful();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $contract = $em->find(\App\Module\Core\Domain\Entity\ShopContract::class, $id);
        $contract->purged(new \DateTimeImmutable());
        $em->flush();
        $client->getCookieJar()->clear();
        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => 'customer+forum@example.test', 'password' => 'P@ssw0rd!']);
        $client->request('GET', '/marketplace/contracts/'.$id);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Die Systemdaten wurden am', $client->getResponse()->getContent());
        self::assertStringNotContainsString('Datenaufbewahrung bis mindestens', $client->getResponse()->getContent());
    }
}
