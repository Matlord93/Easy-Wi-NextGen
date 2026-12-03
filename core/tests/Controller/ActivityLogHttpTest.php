<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

final class ActivityLogHttpTest extends AbstractWebTestCase
{
    /** @var list<int> */
    private array $entries = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSite();
    }

    protected function tearDown(): void
    {
        if (self::$kernel !== null && $this->entries !== []) {
            $db = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
            $db->executeStatement('DELETE FROM audit_logs WHERE id IN (?)', [$this->entries], [ArrayParameterType::INTEGER]);
        }
        parent::tearDown();
    }

    public function testAuditMetricsHaveGermanAndEnglishLabelsAndRespectDateFilters(): void
    {
        $client = self::createClient();
        $admin = $this->loginAsRole($client, 'admin');
        $this->entry(null, 'agent.metrics.batch_recorded', ['agent_id' => 'metric-agent-in-range']);
        $this->entry(null, 'agent.metrics.batchXrecorded', ['agent_id' => 'different-event']);
        $this->entry(null, 'agent.metrics.batch_recorded', ['agent_id' => 'agent-outside-range'], '2026-03-09 00:00:00');
        $query = http_build_query(['action' => 'agent.metrics.batch_', 'since' => '2026-03-08', 'until' => '2026-03-08']);
        foreach ([
            '/admin/activity' => '//*[@data-activity-entry]',
            '/admin/audit-logs' => '//*[@id="audit-logs-table"]//*[@data-activity-entry]',
            '/admin/audit-logs/table' => '//*[@id="audit-logs-table"]//*[@data-activity-entry]',
        ] as $route => $selector) {
            foreach (['de' => 'Agent: Metrikpaket gespeichert', 'en' => 'Agent: Metrics batch recorded'] as $locale => $label) {
                $page = $client->request('GET', $route.'?'.$query.'&lang='.$locale);
                self::assertResponseIsSuccessful();
                $rows = $page->filterXPath($selector);
                self::assertCount(1, $rows);
                self::assertStringContainsString($label, $rows->text());
                self::assertStringNotContainsString('agent.metrics.batch_recorded', $rows->text());
                self::assertSame('Agent metric-agent-in-range', $page->filterXPath($selector.'//*[@data-activity-source]')->text());
            }
        }

        $client->request('GET', '/admin/audit-logs/export.csv?'.$query.'&before=1');
        self::assertResponseIsSuccessful();
        $csv = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('metric-agent-in-range', $csv);
        self::assertStringNotContainsString('different-event', $csv);
        self::assertStringNotContainsString('agent-outside-range', $csv);

        $this->entry(null, 'agent.metrics.batch_recorded', ['ingested' => 1], '2026-03-10 13:00:00');
        $this->entry($admin->getId(), 'agent.metrics.batch_recorded', ['agent_id' => 'another-agent'], '2026-03-10 14:00:00');
        $this->entry(null, 'agent.metrics.batchXrecorded', ['agent_id' => 'unrelated-agent'], '2026-03-10 15:00:00');
        $page = $client->request('GET', '/admin/activity?action=agent.metrics.&since=2026-03-10&until=2026-03-10&lang=en');
        self::assertResponseIsSuccessful();
        self::assertSame(['system', $admin->getEmail(), 'Agent'], $page->filterXPath('//*[@data-activity-source]')->extract(['_text']));
    }

    public function testStaffAndWebhookActionsShowLocalizedLabels(): void
    {
        $client = self::createClient();
        $admin = $this->loginAsRole($client, 'admin');
        $actions = [
            'shop.staff_access.changed' => ['de' => 'Katalogberechtigungen für Shop-Mitarbeiter geändert', 'en' => 'Catalog permissions for shop staff changed'],
            'shop.staff_product.updated' => ['de' => 'Shop-Mitarbeiter hat ein Produkt aktualisiert', 'en' => 'Shop staff updated a product'],
            'admin.webhook.settings_updated' => ['de' => 'Webhook-Einstellungen aktualisiert', 'en' => 'Webhook settings updated'],
        ];
        foreach (array_keys($actions) as $action) {
            $this->entry($admin->getId(), $action, [], '2026-03-11 13:47:00');
        }

        foreach (['/admin/activity', '/admin/audit-logs'] as $route) {
            foreach (['de', 'en'] as $locale) {
                $page = $client->request('GET', $route.'?since=2026-03-11&until=2026-03-11&lang='.$locale);
                self::assertResponseIsSuccessful();
                $rows = implode(' ', $page->filterXPath('//*[@data-activity-entry]')->extract(['_text']));
                foreach ($actions as $action => $labels) {
                    self::assertStringContainsString($labels[$locale], $rows);
                    self::assertStringNotContainsString($action, $rows);
                }
            }
        }
    }

    public function testAdminAuditPaginatesResultsAndPreservesActorFilter(): void
    {
        $client = self::createClient();
        $admin = $this->loginAsRole($client, 'admin');
        $other = $this->createUser('other-audit-actor@example.test', UserType::Customer);
        for ($entry = 1; $entry <= 53; ++$entry) {
            $this->entry($admin->getId(), 'fixture.admin.activity', ['sequence' => $entry]);
        }
        $this->entry($other->getId(), 'fixture.admin.activity', ['sequence' => 'foreign']);
        $query = http_build_query(['action' => 'fixture.admin.', 'actor' => strtoupper($admin->getEmail())]);
        $page = $client->request('GET', '/admin/audit-logs?'.$query);
        self::assertResponseIsSuccessful();
        self::assertCount(50, $page->filterXPath('//*[@data-activity-entry]'));
        self::assertCount(1, $page->filterXPath('//*[@id="audit-logs-table" and @hx-trigger]'));
        $older = $page->filterXPath('//a[@rel="next"]')->attr('href');
        self::assertStringContainsString('actor=', $older);
        $page = $client->request('GET', $older);
        self::assertResponseIsSuccessful();
        self::assertCount(3, $page->filterXPath('//*[@data-activity-entry]'));
        self::assertCount(0, $page->filterXPath('//*[@id="audit-logs-table" and @hx-trigger]'));
        self::assertStringNotContainsString('foreign', $page->filterXPath('//*[@id="audit-logs-table"]')->text());
        $page = $client->request('GET', $page->filterXPath('//a[@rel="prev"]')->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertCount(50, $page->filterXPath('//*[@data-activity-entry]'));
    }

    public function testCustomerActivityRetainsOwnerScopingAcrossPagesAndMasksStoredSecrets(): void
    {
        $client = self::createClient();
        $actor = $this->loginAsRole($client, 'customer');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $customer = $em->find(User::class, $actor->getId());
        self::assertNotNull($customer);
        $customer->setCustomerAccessEnabled(true);
        $em->flush();
        $other = $this->createUser('other-activity-customer@example.test', UserType::Customer);

        for ($entry = 1; $entry <= 42; ++$entry) {
            $this->entry($customer->getId(), 'fixture.customer.activity', ['sequence' => $entry]);
        }
        $this->entry($customer->getId(), 'fixture.customer.activity', ['nested' => ['new_password' => 'fixture-legacy-secret']]);
        $this->entry($customer->getId(), 'fixture.customer.activity', ['token' => str_repeat('fixture-long-value', 300)]);
        $this->entry($customer->getId(), 'fixture.customer.activity', ['_truncated' => true, 'preview' => 'fixture-written-truncated-secret']);
        $this->entry($other->getId(), 'fixture.customer.activity', ['info' => 'fixture-other-customer']);
        $this->entry(null, 'fixture.customer.activity', ['info' => 'fixture-global-event']);

        $page = $client->request('GET', '/activity?'.http_build_query(['action' => 'fixture.customer.', 'actor' => $other->getEmail(), 'lang' => 'en']));
        self::assertResponseIsSuccessful();
        $rows = $page->filterXPath('//*[@data-activity-entry]');
        self::assertCount(40, $rows);
        $body = implode(' ', $rows->extract(['_text']));
        self::assertStringContainsString('[redacted]', $body);
        self::assertStringContainsString('A complete preview is unavailable', $body);
        foreach (['fixture-legacy-secret', 'fixture-long-value', 'fixture-written-truncated-secret', 'fixture-other-customer', 'fixture-global-event'] as $hidden) {
            self::assertStringNotContainsString($hidden, $body);
        }
        $older = $page->filterXPath('//a[@rel="next"]')->attr('href');
        self::assertStringNotContainsString('actor=', $older);
        $page = $client->request('GET', $older);
        self::assertResponseIsSuccessful();
        self::assertCount(5, $page->filterXPath('//*[@data-activity-entry]'));
        $page = $client->request('GET', $page->filterXPath('//a[@rel="prev"]')->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertCount(40, $page->filterXPath('//*[@data-activity-entry]'));

        $this->entry($customer->getId(), 'agent.metrics.batch_recorded', ['agent_id' => 'fixture-customer-hidden-agent', 'ingested' => 2]);
        $page = $client->request('GET', '/activity?action=agent.metrics.batch_recorded');
        self::assertResponseIsSuccessful();
        $rows = $page->filterXPath('//*[@data-activity-entry]');
        self::assertCount(1, $rows);
        self::assertStringContainsString('Metrics batch recorded', $rows->text());
        self::assertStringNotContainsString('fixture-customer-hidden-agent', $rows->text());

        $client->request('GET', '/admin/audit-logs/export.csv');
        self::assertResponseStatusCodeSame(401);
    }

    private function entry(?int $actorId, string $action, array $payload, string $createdAt = '2026-03-08 13:47:00'): void
    {
        $db = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $db->insert('audit_logs', [
            'actor_id' => $actorId,
            'action' => $action,
            'created_at' => $createdAt,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'hash_current' => str_repeat('0', 64),
        ]);
        $this->entries[] = (int) $db->lastInsertId();
    }
}
