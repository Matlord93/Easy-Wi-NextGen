<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\InstanceMetricSample;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;

final class AdminStaffMetricsPrivacyHttpTest extends AbstractWebTestCase
{
    public function testMetricsStaffCanSeeUsageWithoutCustomerContextOrRawAgentPayloads(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $staff = $this->createUser('staff-metrics-reader@example.test', UserType::AdminStaff);
        $instance = $this->seedInstance();
        $agent = $instance->getNode();
        $agent->recordHeartbeat(['metrics' => [
            'cpu' => ['percent' => 28.5, 'raw' => 'private-agent-cpu-context'],
            'disk' => ['percent' => 40.1, 'mount' => '/srv/private-agent-disk'],
            'unknown' => 'private-agent-context',
        ]], 'test', null);
        $sample = new InstanceMetricSample($instance, 47.25, 16777216, 3, new \DateTimeImmutable('-1 minute'), 'private-metrics-error-context');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $group = new AccessRole(0, 'Metrics staff privacy', [Permission::MetricsRead]);
        $em->persist($group);
        $em->persist(new AccessRoleAssignment($group, $staff));
        $em->persist($sample);
        $em->flush();
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);

        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
        self::assertResponseRedirects('/admin/staff');

        $page = $client->request('GET', '/admin/metrics?tab=instances&instance='.$instance->getId().'&customer=unavailable-matching-address');
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('47.25%', $html);
        self::assertStringNotContainsString($instance->getCustomer()->getEmail(), $html);
        self::assertStringNotContainsString('private-metrics-error-context', $html);
        self::assertCount(0, $page->filterXPath('//input[@name="customer"] | //a[contains(@href, "&customer=")]'));

        $client->jsonRequest('GET', '/admin/metrics/live?agent='.$agent->getId());
        self::assertResponseIsSuccessful();
        $live = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('"cpu":{"percent":28.5}', $live);
        self::assertStringNotContainsString('private-agent', $live);
    }
}
