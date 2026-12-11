<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\AuditLog;
use App\Module\Core\Domain\Entity\CustomerProfile;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\PanelCustomer\Application\CustomerSubaccountPermission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AdminUserEmailVerificationHttpTest extends AbstractWebTestCase
{
    private const string REQUIRED = AppSettingsService::KEY_REGISTRATION_EMAIL_VERIFICATION_REQUIRED;
    private const string MANUAL = AppSettingsService::KEY_ADMIN_MANUAL_EMAIL_CONFIRMATION_ENABLED;
    private const string SETTINGS = '/admin/settings?tab=security';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSite();
    }

    public function testVerificationStatusIsVisibleButOnlySuperadminsCanConfirmAnAccount(): void
    {
        $client = self::createClient([], ['REMOTE_ADDR' => '192.0.2.61']);
        $this->loginAsRole($client, 'admin');
        $pending = $this->pendingUser('ada-inbox@example.test');
        $confirmed = $this->createUser('grace-inbox@example.test', UserType::Customer);
        $confirmed->setEmailVerifiedAt(new \DateTimeImmutable());
        $this->manager()->flush();
        $id = $pending->getId();
        $path = '/admin/users/'.$id.'/email/confirm';

        $view = $client->request('GET', '/admin/users?lang=en');
        self::assertResponseIsSuccessful();
        $this->assertStatus($view, $pending, 'pending');
        $this->assertStatus($view, $confirmed, 'confirmed');
        self::assertCount(0, $view->filterXPath('//form[@action="'.$path.'"]'));
        self::assertStringNotContainsString((string) $pending->getEmailVerificationTokenHash(), $view->html());

        $client->request('POST', $path);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->user($id)->isEmailVerificationPending());
    }

    public function testManualConfirmationChecksCsrfAndActivatesTheMatchingRegistration(): void
    {
        $client = self::createClient([], ['REMOTE_ADDR' => '192.0.2.62']);
        $actor = $this->loginAsRole($client, 'superadmin');
        $pending = $this->pendingUser('lina-inbox@example.test');
        $other = $this->pendingUser('sam-inbox@example.test');
        $em = $this->manager();
        $em->persist(new CustomerProfile($pending, 'Lina', 'Example', 'Testweg 4', '10115', 'Berlin', 'DE'));
        $em->flush();
        $id = $pending->getId();
        $otherId = $other->getId();
        $path = '/admin/users/'.$id.'/email/confirm';

        $view = $client->request('GET', '/admin/users?lang=en');
        self::assertResponseIsSuccessful();
        $staleForm = $view->filterXPath('//form[@action="'.$path.'"]')->form();
        $client->request('POST', $path, ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('X-EasyWi-Problem', 'form_expired');
        self::assertTrue($this->user($id)->isEmailVerificationPending());

        $client->request('POST', '/admin/users/'.$otherId.'/email/confirm', $staleForm->getPhpValues());
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->user($otherId)->isEmailVerificationPending());

        $oldLink = self::getContainer()->get(UriSigner::class)->sign('http://localhost/register/verify?'.http_build_query([
            'token' => 'fixture-verification-token-'.$pending->getEmail(),
            'expires' => time() + 3600,
        ]));
        $edited = $this->user($id);
        $edited->setEmail('changed-inbox@example.test');
        $this->manager()->flush();
        $client->submit($staleForm);
        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('X-EasyWi-Problem', 'form_expired');
        $client->request('GET', $oldLink);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertTrue($this->user($id)->isEmailVerificationPending());

        $view = $client->request('GET', '/admin/users?lang=en');
        $confirmationForm = $view->filterXPath('//form[@action="'.$path.'"]')->form();
        $client->submit($confirmationForm);
        self::assertResponseRedirects('/admin/users?email_confirmed='.$id);
        $activated = $this->user($id);
        self::assertNotNull($activated->getEmailVerifiedAt());
        self::assertNull($activated->getEmailVerificationTokenHash());
        self::assertNull($activated->getEmailVerificationExpiresAt());
        self::assertTrue($activated->isMemberAccessEnabled());
        self::assertTrue($activated->isCustomerAccessEnabled());
        self::assertTrue($this->user($otherId)->isEmailVerificationPending());
        $auditFilter = ['action' => 'admin.user.email_confirmed', 'actor' => $actor->getId()];
        $entry = $this->manager()->getRepository(AuditLog::class)->findOneBy($auditFilter);
        self::assertInstanceOf(AuditLog::class, $entry);
        self::assertSame($id, $entry->getPayload()['user_id']);
        $this->manager()->clear();
        $confirmedAt = $this->user($id)->getEmailVerifiedAt();

        $client->submit($confirmationForm);
        self::assertResponseRedirects('/admin/users?email_confirmed='.$id);
        self::assertEquals($confirmedAt, $this->user($id)->getEmailVerifiedAt());
        self::assertSame(1, $this->manager()->getRepository(AuditLog::class)->count($auditFilter));

        $view = $client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->assertStatus($view, $activated, 'confirmed');
        self::assertCount(0, $view->filterXPath('//form[@action="'.$path.'"]'));
    }

    public function testManualConfirmationDoesNotChangeTheAccessOfASubaccount(): void
    {
        $client = self::createClient([], ['REMOTE_ADDR' => '192.0.2.64']);
        $this->loginAsRole($client, 'superadmin');
        $owner = $this->createUser('owner-inbox@example.test', UserType::Customer);
        $member = User::createCustomerSubaccount('delegated-inbox@example.test', $owner);
        $member->setPasswordHash(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($member, 'P@ssw0rd!'));
        $member->setCustomerSubaccountPermissions([CustomerSubaccountPermission::TicketCreate->value]);
        $member->setCustomerSubaccountEnabled(false);
        $em = $this->manager();
        $em->persist($member);
        $em->flush();
        $version = $member->getCredentialsVersion();
        $id = $member->getId();
        $path = '/admin/users/'.$id.'/email/confirm';

        $view = $client->request('GET', '/admin/users?lang=en');
        self::assertResponseIsSuccessful();
        $this->assertStatus($view, $member, 'unconfirmed');
        $client->submit($view->filterXPath('//form[@action="'.$path.'"]')->form());
        self::assertResponseRedirects('/admin/users?email_confirmed='.$id);

        $confirmed = $this->user($id);
        self::assertNotNull($confirmed->getEmailVerifiedAt());
        self::assertSame(UserType::CustomerSubaccount, $confirmed->getType());
        self::assertSame($owner->getId(), $confirmed->getCustomerOwner()?->getId());
        self::assertSame([CustomerSubaccountPermission::TicketCreate->value], $confirmed->getCustomerSubaccountPermissions());
        self::assertFalse($confirmed->isCustomerSubaccountEnabled());
        self::assertSame($version, $confirmed->getCredentialsVersion());
    }

    public function testSecuritySettingsOnlyChangeFutureRegistrationsAndCanDisableTheManualAction(): void
    {
        $client = self::createClient([], ['REMOTE_ADDR' => '192.0.2.63']);
        $this->loginAsRole($client, 'admin');
        $pending = $this->pendingUser('existing-inbox@example.test');
        $pendingId = $pending->getId();
        $keys = [
            self::REQUIRED => true,
            self::MANUAL => true,
            AppSettingsService::KEY_REGISTRATION_ENABLED => true,
            AppSettingsService::KEY_ANTI_ABUSE_ENABLE_POW_REGISTRATION => false,
            AppSettingsService::KEY_ANTI_ABUSE_ENABLE_CAPTCHA_REGISTRATION => false,
            AppSettingsService::KEY_ANTI_ABUSE_MIN_SUBMIT_SECONDS => 1,
        ];
        $settings = self::getContainer()->get(AppSettingsService::class);
        $original = array_intersect_key($settings->getSettings(), $keys);
        $settings->updateSettings($keys);

        try {
            $client->request('POST', '/admin/settings', ['tab' => 'security', 'email_verification_settings' => '1']);
            self::assertResponseStatusCodeSame(403);
            self::assertTrue(self::getContainer()->get(AppSettingsService::class)->getSettings()[self::REQUIRED]);

            $client->restart();
            $superadmin = $this->loginAsRole($client, 'superadmin');
            $path = '/admin/users/'.$pendingId.'/email/confirm';
            $view = $client->request('GET', '/admin/users?lang=en');
            $manualForm = $view->filterXPath('//form[@action="'.$path.'"]')->form();
            $view = $client->request('GET', self::SETTINGS);
            self::assertResponseIsSuccessful();
            $settingsForm = $view->filterXPath('//form[input[@name="email_verification_settings" and @value="1"]]')->form();
            $values = $settingsForm->getPhpValues();
            self::assertSame('1', $values[self::REQUIRED]);
            self::assertSame('1', $values[self::MANUAL]);
            unset($values[self::REQUIRED], $values[self::MANUAL]);

            $client->request('POST', $settingsForm->getUri(), array_replace($values, ['_token' => 'invalid']));
            self::assertResponseStatusCodeSame(403);
            self::assertTrue(self::getContainer()->get(AppSettingsService::class)->getSettings()[self::MANUAL]);
            $client->request('POST', $settingsForm->getUri(), $values);
            self::assertResponseRedirects('/admin/settings?saved=1&tab=security');
            $settings = self::getContainer()->get(AppSettingsService::class)->getSettings();
            self::assertFalse($settings[self::REQUIRED]);
            self::assertFalse($settings[self::MANUAL]);
            self::assertTrue($settings[AppSettingsService::KEY_REGISTRATION_ENABLED]);

            $view = $client->request('GET', '/admin/users?lang=en');
            self::assertResponseIsSuccessful();
            self::assertCount(0, $view->filterXPath('//form[@action="'.$path.'"]'));
            $client->submit($manualForm);
            self::assertResponseStatusCodeSame(403);
            self::assertTrue($this->user($pendingId)->isEmailVerificationPending());

            $client->restart();
            $client->disableReboot();
            $transport = new InMemoryTransport();
            self::getContainer()->set('messenger.transport.async', $transport);
            $page = $client->request('GET', '/register?account=member&lang=en');
            self::assertResponseIsSuccessful();
            $form = $page->filterXPath('//form[.//input[@name="_token"] and .//input[@name="password_confirm"]]')->form([
                'email' => 'new-inbox@example.test',
                'password' => 'P@ssw0rd!',
                'password_confirm' => 'P@ssw0rd!',
                'consents' => '1',
            ]);
            sleep(1);
            $page = $client->submit($form);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Your account has been created. You can now sign in.', $page->text());
            self::assertCount(0, $transport->getSent());
            $registered = $this->manager()->getRepository(User::class)->findOneBy(['email' => 'new-inbox@example.test']);
            self::assertInstanceOf(User::class, $registered);
            self::assertFalse($registered->isEmailVerificationPending());
            self::assertNull($registered->getEmailVerifiedAt());
            self::assertNull($registered->getEmailVerificationTokenHash());
            self::assertNull($registered->getEmailVerificationExpiresAt());
            self::assertTrue($registered->isMemberAccessEnabled());
            self::assertInstanceOf(AuditLog::class, $this->manager()->getRepository(AuditLog::class)->findOneBy([
                'action' => 'customer.registered', 'actor' => $registered->getId(),
            ]));
            self::assertTrue($this->user($pendingId)->isEmailVerificationPending());

            $client->request('POST', '/login?lang=en', ['email' => $registered->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertTrue($client->getResponse()->isRedirect());
            self::assertNotNull($client->getCookieJar()->get('easywi_customer_session'));

            $client->restart();
            $client->request('POST', '/login', ['email' => $superadmin->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertResponseRedirects('/admin');
            $view = $client->request('GET', self::SETTINGS);
            $settingsForm = $view->filterXPath('//form[input[@name="email_verification_settings" and @value="1"]]')->form();
            $client->request('POST', $settingsForm->getUri(), $settingsForm->getPhpValues() + [self::REQUIRED => '1', self::MANUAL => '1']);
            self::assertResponseRedirects('/admin/settings?saved=1&tab=security');
            $settings = self::getContainer()->get(AppSettingsService::class)->getSettings();
            self::assertTrue($settings[self::REQUIRED]);
            self::assertTrue($settings[self::MANUAL]);
        } finally {
            self::getContainer()->get(AppSettingsService::class)->updateSettings($original);
        }
    }

    private function pendingUser(string $email): User
    {
        $user = $this->createUser($email, UserType::Customer);
        $user->setEmailVerificationTokenHash(hash('sha256', 'fixture-verification-token-'.$email));
        $user->setEmailVerificationExpiresAt(new \DateTimeImmutable('+1 day'));
        $this->manager()->flush();

        return $user;
    }

    private function user(?int $id): User
    {
        self::assertNotNull($id);
        $user = $this->manager()->find(User::class, $id);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function assertStatus(Crawler $view, User $user, string $key): void
    {
        $label = self::getContainer()->get(TranslatorInterface::class)->trans($key, domain: 'admin_user_email', locale: 'en');
        self::assertNotSame($key, $label);
        self::assertStringContainsString($label, $view->filterXPath('//tr[@data-email="'.$user->getEmail().'"]')->text());
    }
}
