<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\Invoice;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\Payment;
use App\Module\Core\Domain\Enum\PaymentStatus;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\DomCrawler\Crawler;

final class AdminStaffBillingInventoryHttpTest extends AbstractWebTestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testListsOnlyPagedInvoiceMetadataAndKeepsBillingAdministrationProtected(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $staff = $this->createUser('staff-invoice-inventory@example.test', UserType::AdminStaff);
        $customer = $this->createUser('private-invoice-customer@example.test', UserType::Customer);
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $group = new AccessRole(0, 'Staff invoices inventory', [Permission::MetricsRead]);
        $em->persist($group);
        $em->persist(new AccessRoleAssignment($group, $staff));
        $em->persist(new ModuleSetting('billing', '1.0.0', true));
        $due = new \DateTimeImmutable('2026-12-15 18:30:00');
        $overpaid = new Invoice($customer, 'STAFF-OVERPAID', 1000, 'EUR', $due);
        $overpaid->addPayment(new Payment($overpaid, 'private-provider', 'private-overpaid-reference', 1201, 'EUR', PaymentStatus::Succeeded));
        $open = new Invoice($customer, 'STAFF-OPEN', 1200, 'USD', $due);
        $open->addFee(125);
        $open->applyCredit(25);
        $open->setBillingDetails(['email' => 'private-billing-address@example.test', 'street' => 'Private invoicing address']);
        $open->addPayment(new Payment($open, 'private-provider', 'private-partial-reference', 400, 'USD', PaymentStatus::Succeeded));
        $open->addPayment(new Payment($open, 'private-provider', 'private-other-currency-reference', 700, 'EUR', PaymentStatus::Succeeded));
        $open->addPayment(new Payment($open, 'private-provider', 'private-lowercase-reference', 300, 'usd', PaymentStatus::Succeeded));
        $open->addPayment(new Payment($open, 'private-provider', 'private-pending-reference', 1200, 'USD', PaymentStatus::Pending));
        $cancelled = new Invoice($customer, 'STAFF-CANCELLED', 2400, 'EUR', $due);
        $cancelled->cancel('Private cancellation reason');
        foreach ([$overpaid, $open, $cancelled] as $invoice) {
            $em->persist($invoice);
        }
        $em->flush();
        $groupId = EntityIdentifier::require($group->getId());
        $invoiceUrl = '/admin/billing/invoices/'.EntityIdentifier::require($open->getId());
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
        ]);

        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
        self::assertResponseRedirects('/admin/staff');
        $client->request('GET', '/admin/billing');
        self::assertResponseStatusCodeSame(403);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $storedGroup = $em->find(AccessRole::class, $groupId);
        self::assertInstanceOf(AccessRole::class, $storedGroup);
        $storedGroup->setPermissions([Permission::BillingInvoiceInventoryRead]);
        $em->flush();

        $page = $client->request('GET', '/admin/billing?limit=1&lang=en');
        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        $cells = '//table[@data-staff-inventory="admin_billing"]/tbody/tr/td';
        $text = static fn (Crawler $cell): string => $cell->text();
        self::assertSame(['STAFF-CANCELLED', 'Cancelled', '2026-12-15', '24.00', '0.00', 'EUR'], $page->filterXPath($cells)->each($text));
        self::assertStringNotContainsString('Private cancellation reason', (string) $client->getResponse()->getContent());

        $page = $client->click($page->filterXPath('//a[@rel="next"]')->link());
        self::assertResponseIsSuccessful();
        self::assertSame(['STAFF-OPEN', 'Open', '2026-12-15', '12.00', '9.00', 'USD'], $page->filterXPath($cells)->each($text));
        $html = (string) $client->getResponse()->getContent();
        foreach ([$customer->getEmail(), 'private-billing-address', 'Private invoicing address', 'private-provider', 'private-partial-reference', 'private-other-currency-reference', 'private-lowercase-reference', 'private-pending-reference', $invoiceUrl, '/admin/billing/settings'] as $hidden) {
            self::assertStringNotContainsString($hidden, $html);
        }

        $page = $client->click($page->filterXPath('//a[@rel="next"]')->link());
        self::assertResponseIsSuccessful();
        self::assertSame(['STAFF-OVERPAID', 'Open', '2026-12-15', '10.00', '0.00', 'EUR'], $page->filterXPath($cells)->each($text));
        self::assertCount(0, $page->filterXPath('//a[@rel="next"]'));
        self::assertCount(1, $page->filterXPath('//a[@rel="prev"]'));

        foreach ([$invoiceUrl, $invoiceUrl.'/pdf', $invoiceUrl.'/archive/download', $invoiceUrl.'/electronic', '/admin/billing/export?type=payments', '/admin/billing/settings', '/admin/billing/invoices/new'] as $protected) {
            $client->request('GET', $protected);
            self::assertResponseStatusCodeSame(403);
        }
        $client->request('POST', $invoiceUrl.'/mark-paid');
        self::assertResponseStatusCodeSame(403);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $billing = $em->find(ModuleSetting::class, 'billing');
        self::assertInstanceOf(ModuleSetting::class, $billing);
        $billing->setEnabled(false);
        $em->flush();
        $client->request('GET', '/admin/billing');
        self::assertResponseStatusCodeSame(404);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $billing = $em->find(ModuleSetting::class, 'billing');
        self::assertInstanceOf(ModuleSetting::class, $billing);
        $billing->setEnabled(true);
        $em->flush();
        $client->restart();
        $this->loginAsRole($client, 'admin');
        $adminPage = $client->request('GET', '/admin/billing');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($customer->getEmail(), $adminPage->filterXPath('//*[@id="invoices-tbody"]')->text());
        self::assertCount(1, $adminPage->filterXPath('//a[@href="'.$invoiceUrl.'"]'));
        self::assertCount(1, $adminPage->filterXPath('//*[@data-panel-tabs="admin-billing"]//a[@href="/admin/billing/invoices/new"]'));
    }
}
