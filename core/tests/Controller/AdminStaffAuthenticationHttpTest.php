<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\UserSession;
use App\Module\Core\Domain\Enum\UserType;
use App\Security\SessionAuthenticator;
use Doctrine\ORM\EntityManagerInterface;

final class AdminStaffAuthenticationHttpTest extends AbstractWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSite();
    }

    public function testApiLoginAliasesNeverIssueStaffSessions(): void
    {
        $client = self::createClient([], ['REMOTE_ADDR' => '192.0.2.31']);
        $staff = $this->createUser('staff-api-denied@example.test', UserType::AdminStaff);

        foreach (['/api/auth/login', '/api/v1/auth/login'] as $url) {
            $client->jsonRequest('POST', $url, ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertResponseStatusCodeSame(403);
            self::assertStringContainsString('BROWSER_LOGIN_REQUIRED', (string) $client->getResponse()->getContent());
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame(0, $em->getRepository(UserSession::class)->count(['user' => $staff->getId()]));
    }

    public function testStaffLoginUsesTheAdminCookieAndOpensItsOwnTwoFactorEnrollment(): void
    {
        $client = self::createClient([], ['REMOTE_ADDR' => '192.0.2.32']);
        $customer = $this->createUser('staff-previous-customer@example.test', UserType::Customer);
        $staff = $this->createUser('staff-enrollment@example.test', UserType::AdminStaff);
        $settings = self::getContainer()->get(AppSettingsService::class);
        $overrides = [
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => true,
        ];
        $previous = array_replace(array_fill_keys(array_keys($overrides), false), array_intersect_key($settings->getSettings(), $overrides));
        $settings->updateSettings($overrides);

        try {
            $client->request('POST', '/login', ['email' => $customer->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertResponseRedirects('/');
            self::assertNotNull($client->getCookieJar()->get(SessionAuthenticator::CUSTOMER_SESSION_COOKIE));

            $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertResponseRedirects('/account/security');
            self::assertNotNull($client->getCookieJar()->get(SessionAuthenticator::ADMIN_SESSION_COOKIE));
            self::assertNull($client->getCookieJar()->get(SessionAuthenticator::CUSTOMER_SESSION_COOKIE));

            $profile = $client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            self::assertCount(1, $profile->filterXPath('//a[@href="/admin/staff"]'));
            self::assertCount(0, $profile->filterXPath('//a[starts-with(@href, "/customer")]'));
            self::assertCount(1, $profile->filterXPath('//img[starts-with(@src, "/2fa/qr")]'));

            $client->request('GET', '/2fa/qr');
            self::assertResponseIsSuccessful();
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $enrolled = $em->find(User::class, $staff->getId());
            self::assertNotNull($enrolled);
            $enrolled->setTotpEnabled(true);
            $em->flush();

            $client->request('GET', '/2fa/qr');
            self::assertResponseStatusCodeSame(404);
        } finally {
            self::getContainer()->get(AppSettingsService::class)->updateSettings($previous);
        }
    }
}
