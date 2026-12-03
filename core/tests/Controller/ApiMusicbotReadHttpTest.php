<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Musicbot\Domain\Entity\MusicbotCustomerLimits;
use App\Module\Musicbot\Domain\Entity\MusicbotInstance;
use App\Module\Musicbot\Domain\Enum\MusicbotInstanceStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;

final class ApiMusicbotReadHttpTest extends AbstractWebTestCase
{
    private const string PATH = '/api/v1/customer/musicbots';
    private const string OWNER = 'musicbot-api-owner@example.test';

    public function testTokenListsAndReadsOnlyOwnedProjectedInventory(): void
    {
        $fixture = $this->fixture();
        try {
            $client = self::createClient();
            $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$fixture['token']];
            $client->request('GET', self::PATH.'?limit=2', server: $headers);
            self::assertResponseIsSuccessful();
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            $firstPage = $this->json($client);
            self::assertSame(['data', 'next_offset'], array_keys($firstPage));
            self::assertSame(array_slice($fixture['owned_ids'], 0, 2), array_column($firstPage['data'], 'id'));
            self::assertSame(2, $firstPage['next_offset']);
            self::assertSame(['id', 'name', 'status', 'created_at', 'updated_at'], array_keys($firstPage['data'][0]));
            self::assertSame('Musicbot 3', $firstPage['data'][0]['name']);
            self::assertSame('running', $firstPage['data'][0]['status']);
            self::assertStringNotContainsString('SYNTHETIC-PRIVATE', (string) $client->getResponse()->getContent());

            $client->request('GET', self::PATH.'?limit=2&offset=2', server: $headers);
            self::assertResponseIsSuccessful();
            $lastPage = $this->json($client);
            self::assertSame(array_slice($fixture['owned_ids'], 2), array_column($lastPage['data'], 'id'));
            self::assertNull($lastPage['next_offset']);

            $client->request('GET', self::PATH.'/'.$fixture['owned_ids'][2], server: $headers);
            self::assertResponseIsSuccessful();
            self::assertSame(['data' => $lastPage['data'][0]], $this->json($client));

            foreach ([$fixture['foreign_id'], $fixture['foreign_id'] + 100] as $id) {
                $client->request('GET', self::PATH.'/'.$id, server: $headers);
                self::assertResponseStatusCodeSame(404);
                $error = $this->json($client)['error'];
                self::assertSame('NOT_FOUND', $error['code']);
                self::assertSame('Musicbot not found.', $error['message']);
            }

            $client->request('GET', self::PATH.'/'.$fixture['owned_ids'][0].'/queue', server: $headers);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', self::PATH, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$fixture['other_token']]);
            self::assertResponseStatusCodeSame(403);

            $client->request('GET', '/');
            $client->request('POST', '/login', ['email' => self::OWNER, 'password' => 'P@ssw0rd!']);
            $client->request('GET', self::PATH.'?limit=1');
            self::assertResponseIsSuccessful();
            $browserResult = $this->json($client);
            self::assertSame(['data'], array_keys($browserResult));
            self::assertCount(3, $browserResult['data']);
            self::assertArrayHasKey('install_path', $browserResult['data'][0]);
            self::assertArrayHasKey('connections', $browserResult['data'][0]);
        } finally {
            $this->restoreFixture($fixture);
        }
    }

    public function testTokenRequiresTheMusicbotModuleAndPlanPermissions(): void
    {
        $fixture = $this->fixture();
        try {
            $client = self::createClient();
            $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$fixture['token']];
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $limits = $em->find(MusicbotCustomerLimits::class, $fixture['limits_id']);
            self::assertInstanceOf(MusicbotCustomerLimits::class, $limits);
            $limits->setAllowApi(false);
            $em->flush();

            $client->request('GET', self::PATH, server: $headers);
            self::assertResponseStatusCodeSame(403);
            self::assertSame('FORBIDDEN', $this->json($client)['error']['code']);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $limits = $em->find(MusicbotCustomerLimits::class, $fixture['limits_id']);
            self::assertInstanceOf(MusicbotCustomerLimits::class, $limits);
            $limits->setAllowApi(true);
            $limits->setGrantedPermissions([]);
            $em->flush();

            $client->request('GET', self::PATH.'/'.$fixture['owned_ids'][0], server: $headers);
            self::assertResponseStatusCodeSame(403);
            self::assertSame('FORBIDDEN', $this->json($client)['error']['code']);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $setting = $em->find(ModuleSetting::class, 'musicbot');
            self::assertInstanceOf(ModuleSetting::class, $setting);
            $setting->setEnabled(false);
            $em->flush();

            $client->request('GET', self::PATH, server: $headers);
            self::assertResponseStatusCodeSame(403);
            self::assertSame('MODULE_DISABLED', $this->json($client)['error_code']);
        } finally {
            $this->restoreFixture($fixture);
        }
    }

    /**
     * @return array{
     *     token: string, other_token: string, owned_ids: list<int>, foreign_id: int,
     *     limits_id: int, previous_module: ?bool, previous_settings: array<string, mixed>
     * }
     */
    private function fixture(): array
    {
        $this->seedSite();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $setting = $em->find(ModuleSetting::class, 'musicbot');
        $previousModule = $setting?->isEnabled();
        $setting ??= new ModuleSetting('musicbot', '1', true);
        $setting->setEnabled(true);
        $em->persist($setting);

        $settings = self::getContainer()->get(AppSettingsService::class);
        $testSettings = [
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => false,
        ];
        $previousSettings = array_intersect_key($settings->getSettings(), $testSettings);
        $settings->updateSettings($testSettings);

        $owner = $this->createUser(self::OWNER, UserType::Customer);
        $owner->setCustomerAccessEnabled(true);
        $foreign = $this->createUser('musicbot-api-foreign@example.test', UserType::Customer);
        $foreign->setCustomerAccessEnabled(true);
        // seedSite resets customer IDs. Clear prior Musicbot rows linked to these test IDs.
        foreach ([MusicbotInstance::class, MusicbotCustomerLimits::class] as $entity) {
            foreach ($em->getRepository($entity)->findBy(['customer' => [$owner, $foreign]]) as $old) {
                $em->remove($old);
            }
        }
        $em->flush();

        $node = new Agent(Uuid::v4()->toRfc4122(), ['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'c']);
        $em->persist($node);
        $owned = [];
        for ($i = 1; $i <= 3; ++$i) {
            $bot = new MusicbotInstance($owner, $node, 'Musicbot '.$i, 'fixture-musicbot-'.$i, '/srv/SYNTHETIC-PRIVATE/'.$i);
            $bot->setStatus(MusicbotInstanceStatus::Running);
            $bot->setInstanceConfig(['secret' => 'SYNTHETIC-PRIVATE-CONFIG']);
            $bot->setRuntimePayload(['private' => 'SYNTHETIC-PRIVATE-RUNTIME']);
            $em->persist($bot);
            $owned[] = $bot;
        }
        $foreignBot = new MusicbotInstance($foreign, $node, 'Foreign bot', 'fixture-foreign-bot', '/srv/foreign');
        $limits = new MusicbotCustomerLimits($owner);
        $em->persist($foreignBot);
        $em->persist($limits);
        $token = $this->credential($em, $owner, 'musicbot.read');
        $otherToken = $this->credential($em, $owner, 'games.read');
        $em->flush();
        self::ensureKernelShutdown();

        return [
            'token' => $token,
            'other_token' => $otherToken,
            'owned_ids' => array_map(static fn (MusicbotInstance $bot): int => EntityIdentifier::require($bot->getId()), array_reverse($owned)),
            'foreign_id' => EntityIdentifier::require($foreignBot->getId()),
            'limits_id' => EntityIdentifier::require($limits->getId()),
            'previous_module' => $previousModule,
            'previous_settings' => $previousSettings,
        ];
    }

    /**
     * @param array{
     *     token: string, other_token: string, owned_ids: list<int>, foreign_id: int,
     *     limits_id: int, previous_module: ?bool, previous_settings: array<string, mixed>
     * } $fixture
     */
    private function restoreFixture(array $fixture): void
    {
        self::ensureKernelShutdown();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $setting = $em->find(ModuleSetting::class, 'musicbot');
        if ($setting instanceof ModuleSetting) {
            if ($fixture['previous_module'] === null) {
                $em->remove($setting);
            } else {
                $setting->setEnabled($fixture['previous_module']);
            }
        }
        foreach ($em->getRepository(MusicbotInstance::class)->findBy(['id' => [...$fixture['owned_ids'], $fixture['foreign_id']]]) as $bot) {
            $em->remove($bot);
        }
        $limits = $em->find(MusicbotCustomerLimits::class, $fixture['limits_id']);
        if ($limits instanceof MusicbotCustomerLimits) {
            $em->remove($limits);
        }
        $hashes = [hash('sha256', $fixture['token']), hash('sha256', $fixture['other_token'])];
        foreach ($em->getRepository(ApiToken::class)->findBy(['tokenHash' => $hashes]) as $token) {
            $em->remove($token);
        }
        $em->flush();
        self::getContainer()->get(AppSettingsService::class)->updateSettings($fixture['previous_settings']);
    }

    private function credential(EntityManagerInterface $em, User $owner, string $scope): string
    {
        $raw = 'ewi_'.bin2hex(random_bytes(32));
        $em->persist(new ApiToken($owner, $scope, [$scope], substr($raw, 0, 12), hash('sha256', $raw)));

        return $raw;
    }

    /** @return array<string, mixed> */
    private function json(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
