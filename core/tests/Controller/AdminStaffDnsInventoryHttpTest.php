<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\DnsRecord;
use App\Module\Core\Domain\Entity\Domain;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;

final class AdminStaffDnsInventoryHttpTest extends AbstractWebTestCase
{
    private const string PATH = '/admin/dns/records';
    private const string PRIVATE_TXT = 'staff-dns-hidden-verification-value';
    private const string PRIVATE_ADDRESS = '192.0.2.34';

    public function testDnsInventoryShowsOnlyRecordMetadataToStaff(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $setting = $em->find(ModuleSetting::class, 'dns');
        $previousState = $setting?->isEnabled();
        $setting ??= new ModuleSetting('dns', '1', true);
        $setting->setEnabled(true);
        $em->persist($setting);

        $owner = $this->createUser('staff-dns-hidden-zone-owner@example.test', UserType::Customer);
        $staff = $this->createUser('staff-dns-reader@example.test', UserType::AdminStaff);
        $zone = new Domain($owner, null, 'staff-dns.example.test', 'active');
        $older = new DnsRecord($zone, 'older.staff-dns.example.test', 'A', self::PRIVATE_ADDRESS, 900);
        $recent = new DnsRecord($zone, 'recent.staff-dns.example.test', 'TXT', self::PRIVATE_TXT, 1800);
        $group = new AccessRole(0, 'DNS inventory staff', [Permission::DnsInventoryRead]);
        $em->persist($zone);
        $em->persist($older);
        $em->persist($recent);
        $em->persist($group);
        $em->persist(new AccessRoleAssignment($group, $staff));
        $em->flush();
        $zoneId = EntityIdentifier::require($zone->getId());
        $olderId = EntityIdentifier::require($older->getId());
        $recentId = EntityIdentifier::require($recent->getId());
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);

        try {
            $client->request('GET', '/');
            $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertResponseRedirects('/admin/staff');
            $page = $client->request('GET', self::PATH.'?limit=1');
            self::assertResponseIsSuccessful();
            $rows = '//table[@data-staff-inventory="admin_dns_records"]/tbody/tr';
            $row = $page->filterXPath($rows);
            self::assertCount(1, $row);
            self::assertSame(
                [(string) $recentId, 'staff-dns.example.test', 'recent.staff-dns.example.test', 'TXT', '1800'],
                $row->filterXPath('//td')->each(static fn (Crawler $cell): string => $cell->text()),
            );
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            self::assertStringNotContainsString('staff-dns-hidden', (string) $client->getResponse()->getContent());
            self::assertCount(0, $page->filterXPath('//form[starts-with(@action, "/admin/dns/records")]'));

            $page = $client->click($page->filterXPath('//nav//a[@rel="next"]')->link());
            self::assertResponseIsSuccessful();
            $row = $page->filterXPath($rows);
            self::assertCount(1, $row);
            self::assertSame(
                [(string) $olderId, 'staff-dns.example.test', 'older.staff-dns.example.test', 'A', '900'],
                $row->filterXPath('//td')->each(static fn (Crawler $cell): string => $cell->text()),
            );
            self::assertStringNotContainsString(self::PRIVATE_ADDRESS, (string) $client->getResponse()->getContent());

            foreach ([['GET', self::PATH.'/table'], ['GET', self::PATH.'/'.$recentId.'/edit'], ['POST', self::PATH.'/'.$recentId.'/delete']] as [$method, $url]) {
                $client->request($method, $url);
                self::assertResponseStatusCodeSame(403);
            }

            $this->setModuleEnabled(false);
            $client->request('GET', self::PATH);
            self::assertResponseStatusCodeSame(404);
            $home = $client->request('GET', '/admin/staff');
            self::assertResponseIsSuccessful();
            self::assertCount(0, $home->filterXPath('//a[@href="/admin/dns/records"]'));

            $this->setModuleEnabled(true);
            $client->restart();
            $this->loginAsRole($client, 'admin');
            $page = $client->request('GET', self::PATH);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString(self::PRIVATE_TXT, (string) $client->getResponse()->getContent());
            self::assertCount(1, $page->filterXPath('//form[@hx-post="/admin/dns/records"]'));
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $em->getConnection()->delete('dns_records', ['id' => $recentId]);
            $em->getConnection()->delete('dns_records', ['id' => $olderId]);
            $em->getConnection()->delete('domains', ['id' => $zoneId]);
            $setting = $em->find(ModuleSetting::class, 'dns');
            if ($setting !== null) {
                if ($previousState === null) {
                    $em->remove($setting);
                } else {
                    $setting->setEnabled($previousState);
                }
                $em->flush();
            }
        }
    }

    private function setModuleEnabled(bool $enabled): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $setting = $em->find(ModuleSetting::class, 'dns');
        self::assertInstanceOf(ModuleSetting::class, $setting);
        $setting->setEnabled($enabled);
        $em->flush();
    }
}
