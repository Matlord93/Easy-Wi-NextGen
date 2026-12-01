<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\CmsPage;
use App\Module\Core\Domain\Entity\Site;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\UserSession;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class LoginFlowRegressionTest extends WebTestCase
{
    private static bool $schemaBootstrapped = false;

    public function testAdminRedirectsToAdminPanel(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->seedSite();
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);
        $this->createUser('admin@example.test', UserType::Admin);

        $client->request('POST', '/login', ['email' => 'admin@example.test', 'password' => 'P@ssw0rd!'], [], ['REMOTE_ADDR' => '127.0.0.11']);

        self::assertResponseRedirects('/admin');
    }

    public function testExpiredAdminSessionExplainsTheFailureAndReturnsToItsPage(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->seedSite();
        $client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('easywi_session', 'expired-test-session'));
        $target = '/admin/cms/pages?search=test';
        $client->request('GET', $target);
        self::assertResponseRedirects('/session-expired?target='.rawurlencode($target), 303);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/login?target='.rawurlencode($target), $client->getResponse()->getContent());

        $client->xmlHttpRequest('GET', '/admin/cms/pages/table?lang=en', [], [], ['HTTP_REFERER' => 'http://localhost'.$target]);
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('X-EasyWi-Problem', 'session_expired');
        $state = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('SESSION_EXPIRED', $state['code']);
        self::assertStringContainsString('signed out automatically', $state['error']);
        self::assertSame('/login?target='.rawurlencode($target), $state['action_url']);
    }

    public function testCustomerRedirectsToCustomerPanel(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->seedSite();
        $customer = $this->createUser('customer@example.test', UserType::Customer);
        $customer->setCustomerAccessEnabled(true);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $client->request('POST', '/login', ['email' => 'customer@example.test', 'password' => 'P@ssw0rd!'], [], ['REMOTE_ADDR' => '127.0.0.12']);

        self::assertResponseRedirects('/customer');
    }

    public static function browserSessionEndings(): iterable
    {
        yield 'manual logout' => ['logout'];
        yield 'idle timeout' => ['idle'];
        yield 'absolute timeout' => ['absolute'];
        yield 'revocation' => ['revoked'];
    }

    #[DataProvider('browserSessionEndings')]
    public function testEndingTheLoginRemovesTheStoredBrowserSession(string $ending): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->seedSite();
        $customer = $this->createUser('session-files@example.test', UserType::Customer);
        $customer->setCustomerAccessEnabled(true);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->request('POST', '/login', ['email' => $customer->getEmail(), 'password' => 'P@ssw0rd!'], [], ['REMOTE_ADDR' => '127.0.0.121']);
        self::assertResponseRedirects('/customer');

        $cookie = $client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($cookie);
        $sessionFile = self::getContainer()->getParameter('kernel.cache_dir').'/sessions/'.$cookie->getValue().'.mocksess';
        self::assertFileExists($sessionFile);

        if ($ending === 'logout') {
            $client->request('POST', '/logout');
            self::assertResponseRedirects('/login');
            self::assertNull($client->getCookieJar()->get('easywi_customer_session'));
        } else {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $session = $em->getRepository(UserSession::class)->findOneBy(['user' => $customer]);
            self::assertInstanceOf(UserSession::class, $session);
            match ($ending) {
                'idle' => $session->setLastUsedAt(new \DateTimeImmutable('-2 days')),
                'absolute' => $session->setExpiresAt(new \DateTimeImmutable('-1 minute')),
                'revoked' => $session->revoke(),
            };
            $em->flush();

            $client->request('GET', '/customer');
            self::assertResponseRedirects('/session-expired?target=%2Fcustomer', 303);
        }

        self::assertFileDoesNotExist($sessionFile);
        self::assertNull($client->getCookieJar()->get('MOCKSESSID'));
    }

    public function testARestrictedRouteKeepsTheBrowserSessionForAnotherValidLogin(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->seedSite();
        $customer = $this->createUser('session-files-customer@example.test', UserType::Customer);
        $customer->setCustomerAccessEnabled(true);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->request('POST', '/login', ['email' => $customer->getEmail(), 'password' => 'P@ssw0rd!'], [], ['REMOTE_ADDR' => '127.0.0.122']);
        self::assertResponseRedirects('/customer');

        $cookie = $client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($cookie);
        $sessionFile = self::getContainer()->getParameter('kernel.cache_dir').'/sessions/'.$cookie->getValue().'.mocksess';
        self::assertFileExists($sessionFile);

        $client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('easywi_session', 'expired-admin-token'));
        $client->request('GET', '/admin/cms/pages');
        self::assertResponseRedirects('/session-expired?target=%2Fadmin%2Fcms%2Fpages', 303);
        self::assertFileExists($sessionFile);
        self::assertSame($cookie->getValue(), $client->getCookieJar()->get('MOCKSESSID')?->getValue());
    }

    public function testResellerRedirectsToResellerPanel(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->seedSite();
        $this->createUser('reseller@example.test', UserType::Reseller);

        $client->request('POST', '/login', ['email' => 'reseller@example.test', 'password' => 'P@ssw0rd!'], [], ['REMOTE_ADDR' => '127.0.0.13']);

        self::assertResponseRedirects('/reseller');
    }

    public function testMemberStaysOnHomepageOrTarget(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->seedSite();
        $member = $this->createUser('member@example.test', UserType::Customer);
        $member->setMemberAccessEnabled(true);
        $member->setCustomerAccessEnabled(false);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $client->request('POST', '/login', [
            'email' => 'member@example.test',
            'password' => 'P@ssw0rd!',
            'target' => '/pages/impressum',
        ], [], ['REMOTE_ADDR' => '127.0.0.14']);

        self::assertResponseRedirects('/pages/impressum');
    }


    public function testLoginSetsSessionCookieAndHomepageShowsLoggedInHeader(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->seedSite();
        $member = $this->createUser('member-header@example.test', UserType::Customer);
        $member->setMemberAccessEnabled(true);
        $member->setCustomerAccessEnabled(false);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $client->request('POST', '/login', [
            'email' => 'member-header@example.test',
            'password' => 'P@ssw0rd!',
        ], [], ['REMOTE_ADDR' => '127.0.0.15']);

        self::assertResponseRedirects('/');
        self::assertTrue($client->getResponse()->headers->has('set-cookie'));

        $sessionCookie = $client->getCookieJar()->get('easywi_customer_session') ?? $client->getCookieJar()->get('easywi_session');
        self::assertNotNull($sessionCookie);
        self::assertNotSame('', (string) $sessionCookie?->getValue());

        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('member-header@example.test', $client->getResponse()->getContent() ?? '');
    }

    public function testNonAdminCannotAccessAdminCmsEvenWithValidSession(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->seedSite();
        $customer = $this->createUser('customer-admin-gate@example.test', UserType::Customer);

        $rawToken = 'plain-test-session-token';
        $this->persistSession($customer, $rawToken);
        $client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('easywi_session', $rawToken));

        $client->request('GET', '/admin/cms/pages');

        self::assertResponseStatusCodeSame(403);
    }


    public function testLoginUsesSameErrorForUnknownAndWrongPassword(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->seedSite();
        $this->createUser('known@example.test', UserType::Customer);

        $client->request('POST', '/login', ['email' => 'missing@example.test', 'password' => 'bad-pass'], [], ['REMOTE_ADDR' => '127.0.0.31']);
        self::assertResponseStatusCodeSame(401);
        $unknownBody = (string) $client->getResponse()->getContent();

        $client->request('POST', '/login', ['email' => 'known@example.test', 'password' => 'bad-pass'], [], ['REMOTE_ADDR' => '127.0.0.32']);
        self::assertResponseStatusCodeSame(401);
        $knownBody = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('Invalid credentials.', $unknownBody);
        self::assertStringContainsString('Invalid credentials.', $knownBody);
    }


    public function testSpoofedForwardedForCannotBypassIpRateLimitWithoutTrustedProxy(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->seedSite();

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $client->request('POST', '/login', ['email' => 'spoof@example.test', 'password' => 'bad-pass'], [], [
                'REMOTE_ADDR' => '127.0.0.77',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.' . $attempt,
            ]);
        }

        $client->request('POST', '/login', ['email' => 'spoof@example.test', 'password' => 'bad-pass'], [], [
            'REMOTE_ADDR' => '127.0.0.77',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.123',
        ]);

        self::assertResponseStatusCodeSame(429);
    }

    public function testLoginLockoutActivatesAfterRepeatedFailures(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->seedSite();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $client->request('POST', '/login', ['email' => 'lockout@example.test', 'password' => 'bad-pass'], [], ['REMOTE_ADDR' => '127.0.0.41']);
        }

        $client->request('POST', '/login', ['email' => 'lockout@example.test', 'password' => 'bad-pass'], [], ['REMOTE_ADDR' => '127.0.0.41']);

        self::assertResponseStatusCodeSame(429);
        self::assertStringContainsString('Unable to sign in. Please try again later.', (string) $client->getResponse()->getContent());
    }

    private function seedSite(): void
    {
        self::bootKernel();

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->ensureSchema($em);
        $this->ensureInstallLock();

        $conn = $em->getConnection();
        $conn->executeStatement('DELETE FROM user_sessions');
        $conn->executeStatement('DELETE FROM users');
        $conn->executeStatement('DELETE FROM cms_pages');
        $conn->executeStatement('DELETE FROM sites');

        $site = new Site('Demo', 'localhost');
        $em->persist($site);
        $em->persist(new CmsPage($site, 'Startseite', 'startseite', true));
        $em->flush();
    }

    private function createUser(string $email, UserType $type): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = new User($email, $type);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPasswordHash($hasher->hashPassword($user, 'P@ssw0rd!'));
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function persistSession(User $user, string $rawToken): void
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $session = new UserSession($user, hash('sha256', $rawToken));
        $session->setLastUsedAt(new \DateTimeImmutable());
        $session->setExpiresAt((new \DateTimeImmutable())->modify('+30 days'));

        $em->persist($session);
        $em->flush();
    }

    private function ensureSchema(EntityManagerInterface $em): void
    {
        if (self::$schemaBootstrapped) {
            return;
        }

        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        if ($metadata !== []) {
            $tool->dropSchema($metadata);
            $tool->createSchema($metadata);
        }

        self::$schemaBootstrapped = true;
    }

    private function ensureInstallLock(): void
    {
        $path = dirname(__DIR__, 2) . '/srv/setup/state/install.lock';
        $directory = dirname($path);

        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        if (!file_exists($path)) {
            file_put_contents($path, (new \DateTimeImmutable())->format(DATE_ATOM));
        }
    }
}
