<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Security\PostLoginRedirectResolver;
use App\Security\TwoFactorPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class AdminStaffIdentityTest extends TestCase
{
    public function testChangingToAdminStaffIsolatesRoleAndInvalidatesPreviousCredentials(): void
    {
        $user = new User('staff@example.test', UserType::Admin);
        $user->setMemberAccessEnabled(true);
        $user->setCustomerAccessEnabled(true);
        $token = new ApiToken($user, 'Metrics', ['metrics.read'], 'ewi_fixture', hash('sha256', 'fixture'));
        $originalVersion = $user->getCredentialsVersion();
        self::assertTrue($token->hasCurrentCredentials());

        $user->setType(UserType::AdminStaff);
        self::assertSame('admin_staff', $user->getType()->value);
        self::assertSame(['ROLE_ADMIN_STAFF'], $user->getRoles());
        self::assertFalse($user->isAdmin());
        self::assertFalse($user->isCustomer());
        self::assertFalse($user->isCustomerAccessEnabled());
        self::assertFalse($user->isMemberAccessEnabled());
        self::assertSame($originalVersion + 1, $user->getCredentialsVersion());
        self::assertFalse($token->hasCurrentCredentials());

        $user->setType(UserType::AdminStaff);
        self::assertSame($originalVersion + 1, $user->getCredentialsVersion());
    }

    public function testAdminStaffRedirectsToItsWorkspaceAndAccountSecurity(): void
    {
        $resolver = new PostLoginRedirectResolver();
        $staff = new User('staff@example.test', UserType::AdminStaff);
        $request = Request::create('/login');
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);
        self::assertSame('/admin/staff', $resolver->resolve($staff, $request));
        self::assertTrue($resolver->isSafeTarget($staff, '/admin/staff'));

        $session->set(PostLoginRedirectResolver::SESSION_TARGET_KEY, '/account/security');
        self::assertSame('/account/security', $resolver->resolve($staff, $request));
        self::assertFalse($session->has(PostLoginRedirectResolver::SESSION_TARGET_KEY));

        foreach (['/admin', '/admin/staff/other', '/account/security/other', '/customer', '/staff/shop', '//example.test'] as $target) {
            self::assertFalse($resolver->isSafeTarget($staff, $target), $target);
        }
        $session->set(PostLoginRedirectResolver::SESSION_TARGET_KEY, '/admin');
        self::assertSame('/admin/staff', $resolver->resolve($staff, $request));
    }

    public function testOtherRolesCannotTargetTheAdminStaffWorkspace(): void
    {
        $resolver = new PostLoginRedirectResolver();
        foreach ([UserType::Admin, UserType::Superadmin, UserType::Reseller, UserType::Customer, UserType::ShopStaff] as $type) {
            $user = new User('other@example.test', $type);
            self::assertFalse($resolver->isSafeTarget($user, '/admin/staff'), $type->value);
        }

        $admin = new User('admin@example.test', UserType::Admin);
        self::assertTrue($resolver->isSafeTarget($admin, '/admin'));
        self::assertTrue($resolver->isSafeTarget($admin, '/account/security'));
    }

    #[DataProvider('adminTwoFactorSettings')]
    public function testAdminStaffUsesAdminTwoFactorPolicy(bool $adminRequired): void
    {
        $settings = $this->createStub(AppSettingsServiceInterface::class);
        $settings->method('getSettings')->willReturn([
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => $adminRequired,
            AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => !$adminRequired,
        ]);

        $staff = new User('staff@example.test', UserType::AdminStaff);
        self::assertSame($adminRequired, (new TwoFactorPolicy($settings))->isRequired($staff));
    }

    /** @return iterable<string, array{bool}> */
    public static function adminTwoFactorSettings(): iterable
    {
        yield 'admin requirement enabled' => [true];
        yield 'admin requirement disabled' => [false];
    }
}
