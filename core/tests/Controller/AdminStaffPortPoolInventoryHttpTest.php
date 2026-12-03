<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;

final class AdminStaffPortPoolInventoryHttpTest extends AbstractWebTestCase
{
    private const string PATH = '/admin/port-pools';
    private const string ROWS = '//table[@data-staff-inventory="admin_port_pools"]/tbody/tr';

    public function testPortPoolInventoryShowsOnlyAllowedFieldsToStaff(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $owner = $this->createUser('staff-private-port-customer@example.test', UserType::Customer);
        $staff = $this->createUser('staff-port-pool-reader@example.test', UserType::AdminStaff);
        $secret = ['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'staff-private-port-key'];
        $node = new Agent('staff-private-port-node', $secret, 'Port pool host');
        $node->recordHeartbeat([], '1.0.0', '192.0.2.34');
        $unnamedNode = new Agent('staff-private-unnamed-node', $secret);
        $older = new PortPool($unnamedNode, 'Older pool', 'staff-private-older-tag', 33000, 33100);
        $recent = new PortPool($node, 'Operations pool', 'staff-private-recent-tag', 34000, 34200, false);
        $block = new PortBlock($recent, $owner, 34010, 34020);
        $group = new AccessRole(0, 'Port pool inventory staff');
        $em->persist($node);
        $em->persist($unnamedNode);
        $em->persist($older);
        $em->persist($recent);
        $em->persist($block);
        $em->persist($group);
        $em->persist(new AccessRoleAssignment($group, $staff));
        $em->flush();
        $olderId = EntityIdentifier::require($older->getId());
        $recentId = EntityIdentifier::require($recent->getId());
        $groupId = EntityIdentifier::require($group->getId());

        $settings = self::getContainer()->get(AppSettingsService::class);
        $previousSettings = array_intersect_key($settings->getSettings(), [
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => true,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => true,
        ]);
        $settings->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);

        try {
            $client->request('GET', '/');
            $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertResponseRedirects('/admin/staff');
            $client->request('GET', self::PATH);
            self::assertResponseStatusCodeSame(403);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $group = $em->find(AccessRole::class, $groupId);
            self::assertInstanceOf(AccessRole::class, $group);
            $group->setPermissions([Permission::PortPoolInventoryRead]);
            $em->flush();

            $page = $client->request('GET', self::PATH.'?limit=1&lang=en');
            self::assertResponseIsSuccessful();
            $row = $page->filterXPath(self::ROWS);
            self::assertCount(1, $row);
            self::assertSame(
                [(string) $recentId, 'Operations pool', 'Port pool host', '34000', '34200', 'Disabled'],
                $row->filterXPath('//td')->each(static fn (Crawler $cell): string => $cell->text()),
            );
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            self::assertStringNotContainsString('staff-private-', (string) $client->getResponse()->getContent());
            self::assertStringNotContainsString('192.0.2.34', (string) $client->getResponse()->getContent());
            self::assertCount(0, $page->filterXPath('//form[starts-with(@action, "/admin/port-pools")]'));

            $page = $client->click($page->filterXPath('//nav//a[@rel="next"]')->link());
            self::assertResponseIsSuccessful();
            self::assertCount(1, $page->filterXPath(self::ROWS));
            self::assertSame(
                [(string) $olderId, 'Older pool', '—', '33000', '33100', 'Enabled'],
                $page->filterXPath(self::ROWS)->filterXPath('//td')->each(static fn (Crawler $cell): string => $cell->text()),
            );
            self::assertStringNotContainsString('staff-private-', (string) $client->getResponse()->getContent());

            foreach ([
                ['GET', '/admin/port-blocks'],
                ['GET', '/api/v1/admin/port-pools'],
                ['POST', self::PATH],
                ['POST', self::PATH.'/blocks'],
                ['POST', self::PATH.'/'.$recentId.'/scope'],
            ] as [$method, $url]) {
                $client->request($method, $url);
                self::assertResponseStatusCodeSame(403);
            }

            $client->restart();
            $this->loginAsRole($client, 'admin');
            $page = $client->request('GET', self::PATH);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $page->filterXPath('//form[@action="/admin/port-pools"]'));
            self::assertCount(0, $page->filterXPath(self::ROWS));
            self::assertStringContainsString($owner->getEmail(), (string) $client->getResponse()->getContent());
        } finally {
            $db = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
            $db->delete('port_blocks', ['id' => $block->getId()]);
            $db->delete('port_pools', ['id' => $olderId]);
            $db->delete('port_pools', ['id' => $recentId]);
            self::getContainer()->get(AppSettingsService::class)->updateSettings($previousSettings);
        }
    }
}
