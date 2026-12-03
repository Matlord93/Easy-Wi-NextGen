<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\Domain;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Mailbox;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;

final class ApiInventoryReadHttpTest extends AbstractWebTestCase
{
    /** @param list<string> $scopes */
    private function credential(User $owner, array $scopes, EntityManagerInterface $em): string
    {
        $raw = 'ewi_'.bin2hex(random_bytes(32));
        $em->persist(new ApiToken($owner, 'Inventory test', $scopes, substr($raw, 0, 12), hash('sha256', $raw)));

        return $raw;
    }

    /** @return array{games: string, mail: string, old: string, instance_ids: list<int>, mailbox_ids: list<int>} */
    private function fixture(): array
    {
        $this->seedSite();
        $base = $this->seedInstance();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        // seedSite leaves mail resources behind while recycling customer IDs.
        $em->getConnection()->executeStatement('DELETE FROM mailboxes');
        foreach (['game', 'mail'] as $module) {
            $setting = $em->find(ModuleSetting::class, $module) ?? new ModuleSetting($module, '1', true);
            $setting->setEnabled(true);
            $em->persist($setting);
        }
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => false,
        ]);
        $owner = $base->getCustomer();
        $foreign = $this->createUser('foreign-inventory@example.test', UserType::Customer);
        $foreign->setCustomerAccessEnabled(true);
        $base->setServerName('Owner server 1');
        $base->setInstallPath('/secret/internal/instance/path');
        $instances = [$base];
        for ($i = 2; $i <= 3; ++$i) {
            $instance = new Instance($owner, $base->getTemplate(), $base->getNode(), 2, 1024, 2048, null, InstanceStatus::Stopped);
            $instance->setServerName('Owner server '.$i);
            $em->persist($instance);
            $instances[] = $instance;
        }
        $foreignInstance = new Instance($foreign, $base->getTemplate(), $base->getNode(), 2, 1024, 2048, null, InstanceStatus::Stopped);
        $foreignInstance->setServerName('Foreign server must not leak');
        $em->persist($foreignInstance);
        $suffix = bin2hex(random_bytes(5));
        $domain = new Domain($owner, null, 'owner-'.$suffix.'.example.test');
        $foreignDomain = new Domain($foreign, null, 'foreign-'.$suffix.'.example.test');
        $em->persist($domain);
        $em->persist($foreignDomain);
        $mailboxes = [];
        for ($i = 1; $i <= 3; ++$i) {
            $mailbox = new Mailbox($domain, 'owner-'.$i, 'SECRET-PASSWORD-HASH', ['key_id' => 'v1', 'nonce' => 'SECRET-NONCE', 'ciphertext' => 'SECRET-CIPHERTEXT'], 1024);
            $em->persist($mailbox);
            $mailboxes[] = $mailbox;
        }
        $em->persist(new Mailbox($foreignDomain, 'FOREIGN-MAILBOX', 'FOREIGN-HASH', ['key_id' => 'v1', 'nonce' => 'foreign', 'ciphertext' => 'foreign-secret'], 1024));
        $games = $this->credential($owner, ['games.inventory.read'], $em);
        $mail = $this->credential($owner, ['mail.read'], $em);
        $old = $this->credential($owner, ['games.read'], $em);
        $em->flush();
        $instanceIds = array_map(static fn (Instance $instance): int => \App\Infrastructure\Doctrine\EntityIdentifier::require($instance->getId()), $instances);
        $mailboxIds = array_map(static fn (Mailbox $mailbox): int => \App\Infrastructure\Doctrine\EntityIdentifier::require($mailbox->getId()), $mailboxes);
        rsort($instanceIds);
        rsort($mailboxIds);
        static::ensureKernelShutdown();

        return ['games' => $games, 'mail' => $mail, 'old' => $old, 'instance_ids' => $instanceIds, 'mailbox_ids' => $mailboxIds];
    }

    public function testGameInventoryIsOwnerScopedProjectedAndPaged(): void
    {
        $fixture = $this->fixture();
        $client = static::createClient();
        $client->request('GET', '/api/v1/customer/instances?limit=2', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$fixture['games']]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(array_slice($fixture['instance_ids'], 0, 2), array_column($payload['instances'], 'id'));
        self::assertSame(2, $payload['next_offset']);
        self::assertSame(['id', 'name', 'game_key', 'status', 'cpu_limit', 'ram_limit', 'disk_limit'], array_keys($payload['instances'][0]));
        self::assertStringNotContainsString('secret/internal', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('Foreign server', (string) $client->getResponse()->getContent());
        $client->request('GET', '/api/v1/customer/instances?limit=2&offset=2', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$fixture['games']]);
        self::assertResponseIsSuccessful();
        $last = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(array_slice($fixture['instance_ids'], 2), array_column($last['instances'], 'id'));
        self::assertNull($last['next_offset']);
        $client->request('GET', '/api/v1/customer/instances', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$fixture['old']]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testMailboxInventoryIsOwnerScopedSecretFreeAndPaged(): void
    {
        $fixture = $this->fixture();
        $client = static::createClient();
        $client->request('GET', '/api/v1/customer/mailboxes?limit=2', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$fixture['mail']]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(array_slice($fixture['mailbox_ids'], 0, 2), array_column($payload['mailboxes'], 'id'));
        self::assertSame(2, $payload['next_offset']);
        self::assertSame(['id', 'address', 'domain', 'quota', 'enabled', 'updated_at'], array_keys($payload['mailboxes'][0]));
        self::assertSame(['id', 'name'], array_keys($payload['mailboxes'][0]['domain']));
        self::assertStringNotContainsString('SECRET-', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('FOREIGN-', (string) $client->getResponse()->getContent());
        $client->request('GET', '/api/v1/customer/mailboxes?limit=2&offset=2', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$fixture['mail']]);
        self::assertResponseIsSuccessful();
        $last = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(array_slice($fixture['mailbox_ids'], 2), array_column($last['mailboxes'], 'id'));
        self::assertNull($last['next_offset']);
    }

    public function testDisabledMailModuleRejectsExistingCredential(): void
    {
        $fixture = $this->fixture();
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $setting = $em->find(ModuleSetting::class, 'mail');
        self::assertInstanceOf(ModuleSetting::class, $setting);
        $setting->setEnabled(false);
        $em->flush();
        static::ensureKernelShutdown();
        try {
            $client = static::createClient();
            $client->request('GET', '/api/v1/customer/mailboxes', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$fixture['mail']]);
            self::assertResponseStatusCodeSame(403);
            $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('MODULE_DISABLED', $payload['error_code']);
            $client->request('GET', '/');
            $client->request('POST', '/login', ['email' => 'instance-customer@example.test', 'password' => 'P@ssw0rd!']);
            $crawler = $client->request('GET', '/customer/api-access');
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filterXPath('//input[@name="scopes[]"][@value="mail.read"]'));
        } finally {
            static::ensureKernelShutdown();
            self::bootKernel();
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $setting = $em->find(ModuleSetting::class, 'mail');
            if ($setting instanceof ModuleSetting) {
                $setting->setEnabled(true);
                $em->flush();
            }
        }
    }
}
