<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Application\ModuleRegistry;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\Job;
use Doctrine\ORM\EntityManagerInterface;

final class ApiAccessHttpTest extends AbstractWebTestCase
{
    public function testCustomerCanCreateUseAndRevokeOwnerScopedSecretOnlyOnce(): void
    {
        $this->seedSite();
        $instance = $this->seedInstance();
        $id = $instance->getId();
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => false,
        ]);
        $modules = self::getContainer()->get(ModuleRegistry::class);
        $virtualizationModules = [
            'kvm' => $modules->isEnabled('kvm'),
            'proxmox' => $modules->isEnabled('proxmox'),
        ];
        static::ensureKernelShutdown();
        $client = static::createClient();
        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => 'instance-customer@example.test', 'password' => 'P@ssw0rd!']);
        $crawler = $client->request('GET', '/customer/api-access');
        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('GET /api/v1/customer/instances/{id}/query', $content);
        self::assertStringContainsString('POST /api/v1/customer/instances/{id}/power', $content);
        self::assertStringContainsString('GET /api/v1/customer/instances/{id}/power-jobs/{job_id}', $content);
        foreach ($virtualizationModules as $module => $enabled) {
            $endpoint = 'GET /api/v1/customer/'.$module.'/guests/{id}';
            if ($enabled) {
                self::assertStringContainsString($endpoint, $content);
            } else {
                self::assertStringNotContainsString($endpoint, $content);
            }
        }
        $csrf = $crawler->filterXPath('//form[@action="/customer/api-access"]//input[@name="_token"]')->attr('value');
        $crawler = $client->request('POST', '/customer/api-access', ['_token' => $csrf, 'name' => 'Monitor', 'scopes' => ['games.read'], 'expires_days' => '30']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
        $raw = $crawler->filterXPath('//input[@id="api-access-new-token"]')->attr('value');
        self::assertMatchesRegularExpression('/^ewi_[a-f0-9]{64}$/D', $raw);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $token = $em->getRepository(ApiToken::class)->findOneBy(['name' => 'Monitor']);
        self::assertInstanceOf(ApiToken::class, $token);
        self::assertSame(hash('sha256', $raw), $token->getTokenHash());
        self::assertNull($token->getEncryptedToken());
        $tokenId = $token->getId();
        $ownerId = $token->getCustomer()->getId();
        $languageBefore = $em->getRepository(\App\Module\Core\Domain\Entity\InvoicePreferences::class)->findOneBy(['customer' => $ownerId])?->getPortalLanguage();
        $jobCount = $em->getRepository(Job::class)->count([]);
        $client->request('GET', '/customer/api-access');
        self::assertStringNotContainsString($raw, (string) $client->getResponse()->getContent());
        $client->request('GET', '/api/instances/'.$id.'/query?lang=en', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw]);
        self::assertNotContains($client->getResponse()->getStatusCode(), [401, 403]);
        self::assertSame([], $client->getResponse()->headers->getCookies());
        self::assertSame($languageBefore, self::getContainer()->get(EntityManagerInterface::class)->getRepository(\App\Module\Core\Domain\Entity\InvoicePreferences::class)->findOneBy(['customer' => $ownerId])?->getPortalLanguage());
        self::assertSame($jobCount, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Job::class)->count([]));
        $client->request('POST', '/api/instances/'.$id.'/power', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw, 'CONTENT_TYPE' => 'application/json'], content: '{"action":"start"}');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/customer/api-access', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw]);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/customer/api-access/'.$tokenId.'/revoke', ['_token' => $csrf]);
        self::assertResponseRedirects('/customer/api-access');
        $client->request('GET', '/api/instances/'.$id.'/query', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw]);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Bearer', $client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testOwnerCannotReadAnotherTenantsInstanceAndInvalidTokenNeverUsesCookie(): void
    {
        $this->seedSite();
        $instance = $this->seedInstance();
        $id = $instance->getId();
        $other = $this->createUser('other-api@example.test', \App\Module\Core\Domain\Enum\UserType::Customer);
        $other->setCustomerAccessEnabled(true);
        $raw = 'ewi_'.bin2hex(random_bytes(32));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $token = new ApiToken($other, 'Other tenant', ['games.read'], substr($raw, 0, 12), hash('sha256', $raw));
        $em->persist($token);
        $em->flush();
        $tokenId = $token->getId();
        static::ensureKernelShutdown();
        $client = static::createClient();
        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => 'instance-customer@example.test', 'password' => 'P@ssw0rd!']);
        $crawler = $client->request('GET', '/customer/api-access');
        $csrf = $crawler->filterXPath('//form[@action="/customer/api-access"]//input[@name="_token"]')->attr('value');
        $client->request('POST', '/customer/api-access/'.$tokenId.'/revoke', ['_token' => $csrf]);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/api/instances/'.$id.'/query', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw]);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/api/instances/'.$id.'/query', server: ['HTTP_AUTHORIZATION' => 'Bearer ewi_invalid']);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Bearer', $client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testCustomerPowerCredentialCanQueueOnlyItsOwnersMutation(): void
    {
        $this->seedSite();
        $instance = $this->seedInstance();
        $id = $instance->getId();
        $raw = 'ewi_'.bin2hex(random_bytes(32));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        // seedSite resets instance IDs but leaves job history from other tests.
        // This scenario needs a running server without an outstanding lifecycle job.
        $em->createQuery('DELETE FROM '.Job::class.' job')->execute();
        $instance->setStatus(\App\Module\Core\Domain\Enum\InstanceStatus::Running);
        $em->persist(new ApiToken($instance->getCustomer(), 'Power automation', ['games.power'], substr($raw, 0, 12), hash('sha256', $raw)));
        $other = $this->createUser('foreign-power@example.test', \App\Module\Core\Domain\Enum\UserType::Customer);
        $other->setCustomerAccessEnabled(true);
        $foreignRaw = 'ewi_'.bin2hex(random_bytes(32));
        $em->persist(new ApiToken($other, 'Foreign power', ['games.power'], substr($foreignRaw, 0, 12), hash('sha256', $foreignRaw)));
        $em->flush();
        static::ensureKernelShutdown();
        $client = static::createClient();
        $client->request('POST', '/api/instances/'.$id.'/power', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw, 'CONTENT_TYPE' => 'application/json'], content: '{"action":"stop"}');
        self::assertResponseStatusCodeSame(202);
        $payload = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertNotEmpty($payload['data']['job_id']);
        $job = self::getContainer()->get(EntityManagerInterface::class)->find(Job::class, $payload['data']['job_id']);
        self::assertSame('instance.stop', $job->getType());
        $client->request('POST', '/api/instances/'.$id.'/power', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$foreignRaw, 'CONTENT_TYPE' => 'application/json'], content: '{"action":"stop"}');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/api/instances/'.$id.'/power', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw, 'CONTENT_TYPE' => 'application/json'], content: '{"action":[]}');
        self::assertResponseStatusCodeSame(422);
    }

    public function testAdminManagementOffersOnlyAdminScopesAndRequiresCsrf(): void
    {
        $this->seedSite();
        $instance = $this->seedInstance();
        $nodeId = $instance->getNode()->getId();
        static::ensureKernelShutdown();
        $client = static::createClient();
        $this->loginAsRole($client, 'admin');
        $crawler = $client->request('GET', '/admin/api-access');
        self::assertResponseIsSuccessful();
        $scopeInputs = $crawler->filterXPath('//input[@name="scopes[]"]');
        self::assertCount(3, $scopeInputs);
        self::assertSame('metrics.read', $scopeInputs->eq(0)->attr('value'));
        self::assertSame('admin.ports.read', $scopeInputs->eq(1)->attr('value'));
        self::assertSame('admin.jobs.read', $scopeInputs->eq(2)->attr('value'));
        self::assertStringContainsString('GET /admin/metrics/live?agent={agent_id}', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('GET /api/v1/admin/port-pools', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('GET /api/v1/admin/jobs/{job_id}', (string) $client->getResponse()->getContent());
        $csrf = $crawler->filterXPath('//form[@action="/admin/api-access"]//input[@name="_token"]')->attr('value');
        $client->request('POST', '/admin/api-access', ['name' => 'No CSRF', 'scopes' => ['metrics.read']]);
        self::assertResponseStatusCodeSame(403);
        $crawler = $client->request('POST', '/admin/api-access', ['_token' => $csrf, 'name' => 'Metrics', 'scopes' => ['metrics.read']]);
        self::assertResponseIsSuccessful();
        $raw = $crawler->filterXPath('//input[@id="api-access-new-token"]')->attr('value');
        $client->request('GET', '/admin/metrics/live?agent='.$nodeId, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw]);
        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));

        foreach ([
            ['/admin/metrics/live?lang=de', 400, 'VALIDATION_FAILED', 'Gib für die Live-Metriken den Parameter „agent“ an.'],
            ['/admin/metrics/live?agent%5B%5D=invalid&lang=en', 400, 'VALIDATION_FAILED', 'Specify the “agent” parameter to retrieve live metrics.'],
            ['/admin/metrics/live?agent=unknown-fixture-agent&lang=en', 404, 'NOT_FOUND', 'Selected agent was not found.'],
        ] as [$path, $status, $code, $message]) {
            $client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw]);
            self::assertResponseStatusCodeSame($status);
            $response = $client->getResponse();
            $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($code, $data['error']['code']);
            self::assertSame($message, $data['error']['message']);
            self::assertSame($response->headers->get('X-Request-ID'), $data['error']['request_id']);
            self::assertSame($response->headers->get('X-Correlation-ID'), $data['error']['correlation_id']);
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }

        $client->request('GET', '/admin/api-access', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$raw]);
        self::assertResponseStatusCodeSame(403);
    }
}
