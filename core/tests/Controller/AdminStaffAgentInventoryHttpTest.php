<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\AgentOrchestrator\Domain\Entity\AgentJob;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;

final class AdminStaffAgentInventoryHttpTest extends AbstractWebTestCase
{
    public function testStaffCanViewStoredAgentHeartbeatsWithAnInventoryGrant(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $staff = $this->createUser('staff-agent-inventory@example.test', UserType::AdminStaff);
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $group = new AccessRole(0, 'Agent inventory', [Permission::AgentInventoryRead]);
        $em->persist($group);
        $em->persist(new AccessRoleAssignment($group, $staff));

        $secret = ['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'private-agent-ciphertext'];
        $uncontacted = new Agent('a-private-agent-id', $secret, 'Uncontacted agent');
        $em->persist($uncontacted);
        $agent = new Agent('b-private-agent-id', $secret, 'Recorded agent');
        $agent->setServiceBaseUrl('https://private-agent.example.test:7456');
        $agent->recordHeartbeat(['custom' => 'private-heartbeat-stats'], '1.2.3', '192.0.2.27', [], [
            'hostname' => 'private-agent-reported-hostname',
            'ipv6_address' => '2001:db8::27',
        ]);
        $em->persist($agent);
        $em->flush();
        $groupId = EntityIdentifier::require($group->getId());
        $heartbeat = $agent->getLastHeartbeatAt();
        self::assertNotNull($heartbeat);
        $jobCount = $em->getRepository(AgentJob::class)->count([]);

        $settings = self::getContainer()->get(AppSettingsService::class);
        $twoFactorPolicy = [
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
        ];
        $previousPolicy = array_intersect_key($settings->getSettings(), $twoFactorPolicy);
        $settings->updateSettings($twoFactorPolicy);

        try {
            $client->request('GET', '/');
            $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertResponseRedirects('/admin/staff');

            $inventory = $client->request('GET', '/admin/nodes?limit=1&lang=en');
            self::assertResponseIsSuccessful();
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            $table = $inventory->filterXPath('//table[@data-staff-inventory="admin_nodes"]');
            self::assertSame('Agent inventory', $table->attr('aria-label'));
            self::assertSame(
                ['Name', 'Stored version', 'Last heartbeat'],
                $table->filterXPath('//thead/tr/th')->each(static fn (Crawler $cell): string => $cell->text()),
            );
            self::assertSame(
                ['Recorded agent', '1.2.3', $heartbeat->format('Y-m-d H:i:s')],
                $table->filterXPath('//tbody/tr/td')->each(static fn (Crawler $cell): string => $cell->text()),
            );
            $html = (string) $client->getResponse()->getContent();
            foreach ([
                $agent->getId(), $uncontacted->getId(), 'private-agent-ciphertext', 'private-heartbeat-stats',
                'private-agent.example.test', 'private-agent-reported-hostname', '192.0.2.27', '2001:db8::27',
            ] as $hidden) {
                self::assertStringNotContainsString($hidden, $html);
            }
            self::assertCount(0, $inventory->filterXPath('//form[starts-with(@action, "/admin/nodes")]'));
            self::assertGreaterThan(0, $inventory->filterXPath('//a[@href="/admin/nodes"]')->count());

            $inventory = $client->click($inventory->filterXPath('//a[@rel="next"]')->link());
            self::assertResponseIsSuccessful();
            $table = $inventory->filterXPath('//table[@data-staff-inventory="admin_nodes"]');
            self::assertSame(
                ['Uncontacted agent', '—', '—'],
                $table->filterXPath('//tbody/tr/td')->each(static fn (Crawler $cell): string => $cell->text()),
            );
            self::assertCount(1, $inventory->filterXPath('//a[@rel="prev"]'));
            self::assertCount(0, $inventory->filterXPath('//a[@rel="next"]'));

            $client->request('HEAD', '/admin/nodes');
            self::assertResponseIsSuccessful();
            $client->request('GET', '/admin/nodes/table');
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/admin/nodes/register');
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/admin/nodes/'.$agent->getId().'/roles');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/admin/nodes/'.$agent->getId().'/rotate-secret');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/admin/nodes/'.$agent->getId().'/reboot');
            self::assertResponseStatusCodeSame(403);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            self::assertSame($jobCount, $em->getRepository(AgentJob::class)->count([]));
            $storedAgent = $em->find(Agent::class, $agent->getId());
            self::assertInstanceOf(Agent::class, $storedAgent);
            self::assertSame($secret, $storedAgent->getSecretPayload());
            $storedGroup = $em->find(AccessRole::class, $groupId);
            self::assertInstanceOf(AccessRole::class, $storedGroup);
            $storedGroup->setPermissions([]);
            $em->flush();

            $client->request('GET', '/admin/nodes');
            self::assertResponseStatusCodeSame(403);
            $workspace = $client->request('GET', '/admin/staff');
            self::assertResponseIsSuccessful();
            self::assertCount(0, $workspace->filterXPath('//a[@href="/admin/nodes"]'));
        } finally {
            self::getContainer()->get(AppSettingsService::class)->updateSettings($previousPolicy);
        }
    }
}
