<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\ModuleRegistry;
use App\Module\Core\Application\TraceContext;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Repository\ApiTokenRepository;
use App\Repository\ModuleSettingRepository;
use App\Repository\UserSessionRepository;
use App\Security\ApiTokenIdentity;
use App\Security\ApiTokenScopes;
use App\Security\ApiTokenSubscriber;
use App\Security\PortalAccessPolicy;
use App\Security\SessionAuthenticator;
use App\Security\TwoFactorPolicy;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Translation\IdentityTranslator;

final class ApiTokenSubscriberTest extends TestCase
{
    private const RAW = 'ewi_'.'0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const ROTATED = 'ewi_'.'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

    /** @return array{ApiTokenSubscriber, AppSettingsServiceInterface, ApiTokenScopes} */
    private function subscriber(?ApiToken $token, bool $enabled = true, bool $require2fa = false, int $limit = 120): array
    {
        $inner = $this->createStub(EntityRepository::class);
        $inner->method('findOneBy')->willReturn($token);
        $registry = $this->createStub(ManagerRegistry::class);
        $tokens = new ApiTokenRepository($registry);
        (new \ReflectionProperty(ServiceEntityRepository::class, 'repository'))->setValue($tokens, $inner);
        $moduleInner = $this->createStub(EntityRepository::class);
        $moduleInner->method('find')->willReturn(new ModuleSetting('game', '1', $enabled));
        $moduleRepo = new ModuleSettingRepository($registry);
        (new \ReflectionProperty(ServiceEntityRepository::class, 'repository'))->setValue($moduleRepo, $moduleInner);
        $modules = new ModuleRegistry($moduleRepo, $this->createStub(EntityManagerInterface::class), $this->createStub(AuditLoggerInterface::class));
        $settings = $this->createStub(AppSettingsServiceInterface::class);
        $settings->method('getSettings')->willReturn(['security_2fa_required_global' => $require2fa]);
        $limiter = new RateLimiterFactory(['id' => 'api-test', 'policy' => 'fixed_window', 'limit' => $limit, 'interval' => '1 minute'], new InMemoryStorage());

        $scopes = new ApiTokenScopes($modules);

        return [
            new ApiTokenSubscriber($tokens, $scopes, new PortalAccessPolicy(), new TwoFactorPolicy($settings), $limiter, new TraceContext(), new IdentityTranslator(), new NullLogger()),
            $settings,
            $scopes,
        ];
    }

    private function token(?User $owner = null, array $scopes = ['games.read']): ApiToken
    {
        $owner ??= new User('owner@example.test', UserType::Customer);
        $owner->setCustomerAccessEnabled(true);
        $token = new ApiToken($owner, 'Integration', $scopes, substr(self::RAW, 0, 12), hash('sha256', self::RAW));
        (new \ReflectionProperty(ApiToken::class, 'id'))->setValue($token, 42);

        return $token;
    }

    private function event(string $route = 'customer_instance_query_api_v2', string $method = 'GET', string $header = 'Bearer '.self::RAW): RequestEvent
    {
        $request = Request::create('/api/instances/42/query', $method);
        $request->attributes->set('_route', $route);
        $request->headers->set('Authorization', $header);
        $request->cookies->set(SessionAuthenticator::CUSTOMER_SESSION_COOKIE, 'a-valid-browser-session');

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }

    public function testValidCredentialIsScopedAndUsesOwnerWithoutSessionReads(): void
    {
        $token = $this->token();
        [$subscriber, $settings] = $this->subscriber($token);
        $event = $this->event();
        $subscriber->authenticate($event);
        self::assertNull($event->getResponse());
        self::assertSame($token, $event->getRequest()->attributes->get(ApiTokenIdentity::ATTRIBUTE)->token);
        $sessions = new UserSessionRepository($this->createStub(ManagerRegistry::class));
        $auth = new SessionAuthenticator($sessions, $this->createStub(AuditLoggerInterface::class), $this->createStub(EntityManagerInterface::class), $settings);
        self::assertSame($token->getCustomer(), $auth->authenticate($event->getRequest()));
        self::assertNull($token->getEncryptedToken());
        self::assertNotSame(self::RAW, $token->getTokenHash());
    }

    /** @return iterable<string, array{string, string, string, int}> */
    public static function deniedRoutes(): iterable
    {
        yield 'browser' => ['customer_dashboard', 'GET', 'Bearer '.self::RAW, 403];
        yield 'credential manager' => ['customer_api_access_create', 'POST', 'Bearer '.self::RAW, 403];
        yield 'method' => ['customer_instance_query_api_v2', 'POST', 'Bearer '.self::RAW, 403];
        yield 'mutation outside scope' => ['customer_instance_power_api', 'POST', 'Bearer '.self::RAW, 403];
        yield 'new right must be selected' => ['customer_instances_api_v1', 'GET', 'Bearer '.self::RAW, 403];
        yield 'unapproved alias' => ['integration_gameserver_power_api_v1', 'POST', 'Bearer '.self::RAW, 403];
        yield 'malformed tagged' => ['customer_instance_query_api_v2', 'GET', 'Bearer ewi_short', 401];
    }

    #[DataProvider('deniedRoutes')]
    public function testDeniedCredentialNeverFallsBackToBrowserCookie(string $route, string $method, string $header, int $status): void
    {
        [$subscriber, $settings] = $this->subscriber($this->token());
        $event = $this->event($route, $method, $header);
        $subscriber->authenticate($event);
        self::assertSame($status, $event->getResponse()?->getStatusCode());
        self::assertStringContainsString('no-store', $event->getResponse()->headers->get('Cache-Control'));
        if ($status === 401) self::assertSame('Bearer', $event->getResponse()->headers->get('WWW-Authenticate'));
        $auth = new SessionAuthenticator(new UserSessionRepository($this->createStub(ManagerRegistry::class)), $this->createStub(AuditLoggerInterface::class), $this->createStub(EntityManagerInterface::class), $settings);
        self::assertNull($auth->authenticate($event->getRequest()));
    }

    public function testRevokedAndExpiredAndPasswordChangedTokensFailImmediately(): void
    {
        $revoked = $this->token();
        $revoked->revoke();
        $expired = $this->token();
        $expired->setExpiresAt(new \DateTimeImmutable('-1 second'));
        $changed = $this->token();
        $changed->getCustomer()->bumpCredentialsVersion();
        foreach ([$revoked, $expired, $changed, null] as $token) {
            [$subscriber] = $this->subscriber($token);
            $event = $this->event();
            $subscriber->authenticate($event);
            self::assertSame(401, $event->getResponse()?->getStatusCode());
        }
    }

    public function testDisabledModuleAndRequiredTwoFactorRemainEnforced(): void
    {
        foreach ([[false, false], [true, true]] as [$enabled, $require2fa]) {
            [$subscriber] = $this->subscriber($this->token(), $enabled, $require2fa);
            $event = $this->event();
            $subscriber->authenticate($event);
            self::assertSame(403, $event->getResponse()?->getStatusCode());
        }
    }

    public function testAdminCannotAcquireCustomerGamePermissions(): void
    {
        $admin = new User('admin@example.test', UserType::Admin);
        [$subscriber, , $scopes] = $this->subscriber($this->token($admin, ['games.read', 'games.power']));
        $event = $this->event();
        $subscriber->authenticate($event);
        self::assertSame(403, $event->getResponse()?->getStatusCode());
        self::assertSame(['metrics.read', 'admin.ports.read', 'admin.jobs.read'], array_keys($scopes->available($admin)));
        self::assertSame([], $scopes->available(new User('staff@example.test', UserType::ShopStaff)));
    }

    public function testModuleControlsApplicableScopesAndTheCredentialResponse(): void
    {
        $token = $this->token(scopes: ['mail.read']);
        [$subscriber, , $scopes] = $this->subscriber($token, enabled: false);
        $event = $this->event('mailboxes_list_v1');
        $subscriber->authenticate($event);
        self::assertSame(403, $event->getResponse()?->getStatusCode());
        self::assertStringContainsString('MODULE_DISABLED', (string) $event->getResponse()?->getContent());
        self::assertSame(['support.read', 'database.read', 'contracts.read', 'customer.ports.read'], array_keys($scopes->available($token->getCustomer())));
    }

    public function testRateLimitIsAppliedToTheSameCredentialAfterRotation(): void
    {
        $token = $this->token();
        [$subscriber] = $this->subscriber($token, limit: 1);
        $first = $this->event();
        $subscriber->authenticate($first);
        self::assertNull($first->getResponse());

        (new \ReflectionProperty(ApiToken::class, 'tokenHash'))->setValue($token, hash('sha256', self::ROTATED));
        self::assertSame(hash('sha256', self::RAW), ApiTokenIdentity::fromRequest($first->getRequest())?->authenticatedHash);
        $second = $this->event(header: 'Bearer '.self::ROTATED);
        $subscriber->authenticate($second);
        self::assertSame(429, $second->getResponse()?->getStatusCode());
        self::assertNotNull($second->getResponse()->headers->get('Retry-After'));
    }
}
