<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\UserType;
use App\Security\SessionAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;

final class CustomerSubaccountHttpTest extends AbstractWebTestCase
{
    private const string MANAGEMENT = '/customer/subaccounts';
    private const string EMAIL = 'delegate@example.test';
    private const string PASSWORD = 'Delegate-password-24!';

    public function testSessionUsesOnlyTheOwnerResourcesAndLiveGrants(): void
    {
        $this->seedSite();
        $client = self::createClient();
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => false,
            AppSettingsService::KEY_GAMESERVER_ALLOW_START_STOP => true,
        ]);
        $allowed = $this->seedInstance();
        $allowed->setQueryStatusCache(['status' => 'offline']);
        $allowed->setQueryCheckedAt(new \DateTimeImmutable());
        $ownerEmail = $allowed->getCustomer()->getEmail();
        $other = new Instance(
            $this->createUser('other-customer@example.test', UserType::Customer),
            $allowed->getTemplate(),
            $allowed->getNode(),
            1, 512, 10, null, InstanceStatus::Stopped, InstanceUpdatePolicy::Manual,
        );
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($other);
        $em->flush();
        $allowedPath = '/instances/'.$allowed->getId();
        $otherPath = '/instances/'.$other->getId();

        $client->request('POST', '/login', ['email' => $ownerEmail, 'password' => 'P@ssw0rd!']);
        self::assertResponseRedirects('/customer');
        $form = $client->request('GET', self::MANAGEMENT);
        self::assertResponseIsSuccessful();
        $data = ['email' => self::EMAIL, 'name' => 'Support', 'password' => self::PASSWORD];
        $client->request('POST', self::MANAGEMENT, $data);
        self::assertResponseStatusCodeSame(403);
        $data['_token'] = $this->csrf($form, self::MANAGEMENT);
        $client->request('POST', self::MANAGEMENT, $data + ['permissions' => ['contracts.cancel']]);
        self::assertResponseStatusCodeSame(422);
        $client->request('POST', self::MANAGEMENT, $data + ['permissions' => ['gameservers.view']]);
        $delegate = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
        self::assertInstanceOf(User::class, $delegate);
        $delegateId = $delegate->getId();
        self::assertResponseRedirects(self::MANAGEMENT.'#subaccount-'.$delegateId, 303);
        $updatePath = self::MANAGEMENT.'/'.$delegate->getId().'/update';
        $ownerCookies = $client->getCookieJar()->all();

        $client->restart();
        $client->jsonRequest('POST', '/api/v1/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('BROWSER_LOGIN_REQUIRED', (string) $client->getResponse()->getContent());
        $client->request('POST', '/login?target=/customer/billing', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertResponseRedirects('/customer');
        $client->followRedirect();
        self::assertResponseRedirects('/dashboard');
        $dashboard = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $dashboard->filterXPath('//a[@href="/instances"]')->count());
        self::assertCount(0, $dashboard->filterXPath('//a[@href="/customer/billing" or @href="/customer/subaccounts" or @href="/tickets"]'));
        $delegateCookies = $client->getCookieJar()->all();
        $bearer = $client->getCookieJar()->get(SessionAuthenticator::CUSTOMER_SESSION_COOKIE);
        self::assertNotNull($bearer);

        $client->request('GET', $allowedPath);
        self::assertResponseIsSuccessful();
        $client->request('GET', $otherPath);
        self::assertResponseStatusCodeSame(403);
        foreach (['/customer/billing', '/api/v1/customer/invoices', '/api/v1/customer/contracts', '/tickets', self::MANAGEMENT] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(403);
        }
        $client->request('POST', $allowedPath.'/power', ['action' => 'start']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/marketplace/contracts/1', ['action' => 'cancel']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/marketplace/rentals/1/cancel');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/api/v1/customer/invoices', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$bearer->getValue()]);
        self::assertResponseStatusCodeSame(403);

        $client->getCookieJar()->clear();
        foreach ($ownerCookies as $cookie) {
            $client->getCookieJar()->set($cookie);
        }
        $form = $client->request('GET', self::MANAGEMENT);
        $client->request('POST', $updatePath, [
            '_token' => $this->csrf($form, $updatePath),
            'enabled' => '1',
            'permissions' => ['gameservers.power'],
        ]);
        self::assertResponseStatusCodeSame(303);
        $client->getCookieJar()->clear();
        foreach ($delegateCookies as $cookie) {
            $client->getCookieJar()->set($cookie);
        }
        $client->request('POST', $allowedPath.'/power', ['action' => 'start']);
        self::assertResponseRedirects($allowedPath.'/overview', 303);
        $jobs = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Job::class)->findBy(['type' => 'instance.start']);
        $matching = array_filter($jobs, static fn (Job $job): bool => (string) $allowed->getId() === ($job->getPayload()['instance_id'] ?? null));
        self::assertCount(1, $matching);
        $auditActors = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchFirstColumn(
            "SELECT actor_id FROM audit_logs WHERE action = 'instance.power.queued'",
        );
        self::assertContains($delegateId, array_map(intval(...), $auditActors));

        $client->getCookieJar()->clear();
        foreach ($ownerCookies as $cookie) {
            $client->getCookieJar()->set($cookie);
        }
        $form = $client->request('GET', self::MANAGEMENT);
        $client->request('POST', $updatePath, ['_token' => $this->csrf($form, $updatePath), 'enabled' => '1']);
        self::assertResponseStatusCodeSame(303);
        $client->getCookieJar()->clear();
        foreach ($delegateCookies as $cookie) {
            $client->getCookieJar()->set($cookie);
        }
        $client->request('GET', '/instances');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();

        $client->getCookieJar()->clear();
        foreach ($ownerCookies as $cookie) {
            $client->getCookieJar()->set($cookie);
        }
        $form = $client->request('GET', self::MANAGEMENT);
        $client->request('POST', $updatePath, ['_token' => $this->csrf($form, $updatePath)]);
        self::assertResponseStatusCodeSame(303);
        $client->getCookieJar()->clear();
        foreach ($delegateCookies as $cookie) {
            $client->getCookieJar()->set($cookie);
        }
        $client->request('GET', '/dashboard');
        self::assertResponseRedirects();
        $client->request('POST', '/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(401);
    }

    private function csrf(Crawler $page, string $action): string
    {
        $token = $page->filterXPath('//form[@action="'.$action.'"]//input[@name="_token"]')->attr('value');
        self::assertNotNull($token);

        return $token;
    }
}
