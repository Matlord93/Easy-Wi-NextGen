<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\Domain;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\MailAlias;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class ApiOperationalReadHttpTest extends AbstractWebTestCase
{
    /** @var list<string> */
    private array $jobIds = [];

    #[\Override]
    protected function tearDown(): void
    {
        try {
            if ($this->jobIds !== []) {
                self::getContainer()->get(EntityManagerInterface::class)
                    ->createQuery('DELETE FROM '.Job::class.' job WHERE job.id IN (:ids)')
                    ->setParameter('ids', $this->jobIds)
                    ->execute();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testAdminJobSummaryRequiresItsOwnScopeAndOmitsExecutionData(): void
    {
        $this->seedSite();
        $this->disableRequiredTwoFactor();
        $admin = $this->createUser('api-job-admin@example.test', UserType::Admin);
        $customer = $this->createUser('api-job-customer@example.test', UserType::Customer);
        $customer->setCustomerAccessEnabled(true);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $adminToken = $this->issueToken($em, $admin, 'admin.jobs.read');
        $metricsToken = $this->issueToken($em, $admin, 'metrics.read');
        $customerToken = $this->issueToken($em, $customer, 'admin.jobs.read');
        $job = new Job('instance.restart', ['password' => 'fixture-only-value', 'node_id' => 'private-agent']);
        $otherJob = new Job('instance.stop', []);
        $this->jobIds = [$job->getId(), $otherJob->getId()];
        $em->persist($job);
        $em->persist($otherJob);
        $em->flush();
        $path = '/api/v1/admin/jobs';
        static::ensureKernelShutdown();
        $client = static::createClient();

        $client->request('GET', $path.'?limit=1', server: $this->auth($adminToken));
        self::assertResponseIsSuccessful();
        $page = $this->decode($client);
        self::assertCount(1, $page['jobs']);
        self::assertSame(1, $page['next_offset']);
        $client->request('GET', $path.'/'.$job->getId(), server: $this->auth($adminToken));
        self::assertResponseIsSuccessful();
        $data = $this->decode($client);
        self::assertSame(['id', 'type', 'status', 'terminal', 'progress', 'created_at', 'updated_at'], array_keys($data['job']));
        self::assertSame($job->getId(), $data['job']['id']);
        self::assertFalse($data['job']['terminal']);
        self::assertStringNotContainsString('fixture-only-value', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('private-agent', (string) $client->getResponse()->getContent());
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));

        foreach ([$metricsToken, $customerToken] as $token) {
            $client->request('GET', $path.'/'.$job->getId(), server: $this->auth($token));
            self::assertResponseStatusCodeSame(403);
        }
        $client->request('GET', '/admin/jobs/'.$job->getId(), server: $this->auth($adminToken));
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', $path.'/'.str_repeat('0', 32), server: $this->auth($adminToken));
        self::assertResponseStatusCodeSame(404);
    }

    public function testMailAliasReadIsBoundedToItsAccountAndExplicitScope(): void
    {
        $this->seedSite();
        $this->disableRequiredTwoFactor();
        $owner = $this->createUser('api-alias-owner@example.test', UserType::Customer);
        $other = $this->createUser('api-alias-other@example.test', UserType::Customer);
        $owner->setCustomerAccessEnabled(true);
        $other->setCustomerAccessEnabled(true);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        // The shared fixture resets users, so discard earlier aliases before using recycled customer IDs.
        $em->getConnection()->executeStatement('DELETE FROM mail_aliases');
        $setting = $em->find(ModuleSetting::class, 'mail');
        $previouslyEnabled = $setting?->isEnabled();
        $setting ??= new ModuleSetting('mail', '1', true);
        $setting->setEnabled(true);
        $em->persist($setting);

        $domain = new Domain($owner, null, 'alias-read-'.bin2hex(random_bytes(5)).'.example.test');
        $foreign = new Domain($other, null, 'alias-other-'.bin2hex(random_bytes(5)).'.example.test');
        $em->persist($domain);
        $em->persist($foreign);
        $first = new MailAlias($domain, 'first', ['first@example.test']);
        $second = new MailAlias($domain, 'second', ['second@example.test']);
        $em->persist($first);
        $em->persist($second);
        $em->persist(new MailAlias($foreign, 'foreign', ['foreign@example.test']));
        $token = $this->issueToken($em, $owner, 'mail.aliases.read');
        $mailboxToken = $this->issueToken($em, $owner, 'mail.read');
        $em->flush();
        static::ensureKernelShutdown();
        $client = static::createClient();

        try {
            $path = '/api/v1/customer/mail-aliases';
            $client->request('GET', $path.'?limit=1', server: $this->auth($token));
            self::assertResponseIsSuccessful();
            $page = $this->decode($client);
            self::assertSame(1, $page['next_offset']);
            self::assertSame([$second->getId()], array_column($page['aliases'], 'id'));
            self::assertSame(['second@example.test'], $page['aliases'][0]['destinations']);
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            $client->request('GET', $path.'?limit=1&offset=1', server: $this->auth($token));
            self::assertResponseIsSuccessful();
            $page = $this->decode($client);
            self::assertSame([$first->getId()], array_column($page['aliases'], 'id'));
            self::assertNull($page['next_offset']);
            $client->request('GET', $path, server: $this->auth($mailboxToken));
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $path, server: $this->auth($token));
            self::assertResponseStatusCodeSame(403);
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $em->getConnection()->executeStatement('DELETE FROM mail_aliases');
            $setting = $em->find(ModuleSetting::class, 'mail');
            if ($setting !== null) {
                if ($previouslyEnabled === null) {
                    $em->remove($setting);
                } else {
                    $setting->setEnabled($previouslyEnabled);
                }
                $em->flush();
            }
        }
    }

    private function disableRequiredTwoFactor(): void
    {
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => false,
        ]);
    }

    private function issueToken(EntityManagerInterface $em, User $owner, string $scope): string
    {
        $raw = 'ewi_'.bin2hex(random_bytes(32));
        $em->persist(new ApiToken($owner, $scope, [$scope], substr($raw, 0, 12), hash('sha256', $raw)));

        return $raw;
    }

    /** @return array{HTTP_AUTHORIZATION: string} */
    private function auth(string $token): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
    }

    /** @return array<string, mixed> */
    private function decode(KernelBrowser $client): array
    {
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
