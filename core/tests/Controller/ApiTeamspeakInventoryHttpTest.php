<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\Ts3Node;
use App\Module\Core\Domain\Entity\Ts3VirtualServer;
use App\Module\Core\Domain\Entity\Ts6Node;
use App\Module\Core\Domain\Entity\Ts6VirtualServer;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\VoiceInstance;
use App\Module\Core\Domain\Entity\VoiceNode;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class ApiTeamspeakInventoryHttpTest extends AbstractWebTestCase
{
    private const string TS3 = '/api/v1/customer/teamspeak/servers';
    private const string TS6 = '/api/v1/customer/teamspeak6/servers';

    /** @var list<Agent|ApiToken|Ts3Node|Ts3VirtualServer|Ts6Node|Ts6VirtualServer|User|VoiceInstance|VoiceNode> */
    private array $fixtures = [];

    /** @var array<string, bool|null> */
    private array $previousModuleState = [];

    #[\Override]
    protected function tearDown(): void
    {
        try {
            if ($this->fixtures !== [] || $this->previousModuleState !== []) {
                $em = self::getContainer()->get(EntityManagerInterface::class);
                foreach (array_reverse($this->fixtures) as $fixture) {
                    if ($fixture->getId() !== null && ($entity = $em->find($fixture::class, $fixture->getId())) !== null) {
                        $em->remove($entity);
                    }
                }
                foreach ($this->previousModuleState as $module => $enabled) {
                    $setting = $em->find(ModuleSetting::class, $module);
                    if ($setting !== null) {
                        if ($enabled === null) {
                            $em->remove($setting);
                        } else {
                            $setting->setEnabled($enabled);
                        }
                    }
                }
                $em->flush();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testListsOnlyOwnedCanonicalServersWithoutDuplicateAliases(): void
    {
        $this->seedSite();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->enableModule($em, 'ts');
        $this->enableModule($em, 'ts6');

        $customer = $this->customer('voice-inventory-api@example.test');
        $foreign = $this->customer('foreign-voice-inventory-api@example.test');
        $admin = $this->customer('admin-voice-inventory-api@example.test', UserType::Admin);
        $disabled = $this->customer('disabled-voice-inventory-api@example.test');
        $disabled->setCustomerAccessEnabled(false);
        $ts3Token = $this->token($em, $customer, 'teamspeak.read');
        $ts6Token = $this->token($em, $customer, 'teamspeak6.read');
        $adminToken = $this->token($em, $admin, 'teamspeak.read');
        $disabledToken = $this->token($em, $disabled, 'teamspeak.read');

        $agent = new Agent('voice-api-inventory-node', ['key_id' => 'v1', 'nonce' => 'fixture', 'ciphertext' => 'fixture']);
        $ts3Node = new Ts3Node('Private TS3 node', $agent, 'https://private-ts3.example.test', 'private-ts3-key', '', '/private/ts3', 'ts3', 'ts3');
        $ts6Node = new Ts6Node('Private TS6 node', $agent, 'https://private-ts6.example.test', 'private-ts6-key', '', '/private/ts6', 'ts6', 'ts6');
        $voiceNode = new VoiceNode('Voice alias node', 'ts3', 'private-alias.example.test', 10011);
        $customerId = EntityIdentifier::require($customer->getId());
        $foreignId = EntityIdentifier::require($foreign->getId());
        $oldTs3 = new Ts3VirtualServer($ts3Node, $customerId, 10, 'TS3 online');
        $oldTs3->setStatus('RUNNING');
        $oldTs3->setPublicHost('private-server.example.test');
        $newTs3 = new Ts3VirtualServer($ts3Node, $customerId, 0, 'TS3 new');
        $newTs3->setStatus('provisioning');
        $archived = new Ts3VirtualServer($ts3Node, $customerId, 11, 'TS3 archived');
        $archived->archive();
        $foreignTs3 = new Ts3VirtualServer($ts3Node, $foreignId, 12, 'TS3 foreign');
        $ownedTs6 = new Ts6VirtualServer($ts6Node, $customerId, 10, 'TS6 offline', 32);
        $ownedTs6->setStatus('stopped');
        $foreignTs6 = new Ts6VirtualServer($ts6Node, $foreignId, 11, 'TS6 foreign', 128);
        foreach ([$agent, $ts3Node, $ts6Node, $voiceNode, $oldTs3, $newTs3, $archived, $foreignTs3, $ownedTs6, $foreignTs6] as $entity) {
            $em->persist($entity);
            $this->fixtures[] = $entity;
        }
        $em->flush();
        $oldId = EntityIdentifier::require($oldTs3->getId());
        $newId = EntityIdentifier::require($newTs3->getId());
        $ts6Id = EntityIdentifier::require($ownedTs6->getId());
        $alias = new VoiceInstance($customer, $voiceNode, (string) $oldId, 'Duplicate alias');
        $badAlias = new VoiceInstance($customer, $voiceNode, (string) $foreignTs3->getId(), 'Mismatched alias');
        foreach ([$alias, $badAlias] as $entity) {
            $em->persist($entity);
            $this->fixtures[] = $entity;
        }
        $em->flush();
        $jobsBefore = $em->getConnection()->fetchOne('SELECT COUNT(*) FROM agent_jobs');

        self::ensureKernelShutdown();
        $client = self::createClient();
        $this->readInventory($client, self::TS3.'?limit=1', $ts3Token, [
            'servers' => [['id' => $newId, 'name' => 'TS3 new', 'version' => 3, 'status' => 'provisioning', 'slots' => null]],
            'next_offset' => 1,
        ]);
        $this->readInventory($client, self::TS3.'?limit=1&offset=1', $ts3Token, [
            'servers' => [['id' => $oldId, 'name' => 'TS3 online', 'version' => 3, 'status' => 'online', 'slots' => null]],
            'next_offset' => null,
        ]);
        $this->readInventory($client, self::TS6, $ts6Token, [
            'servers' => [['id' => $ts6Id, 'name' => 'TS6 offline', 'version' => 6, 'status' => 'offline', 'slots' => 32]],
            'next_offset' => null,
        ]);
        $this->assertDenied($client, self::TS3, $ts6Token, 'API_TOKEN_SCOPE_DENIED');
        $this->assertDenied($client, self::TS6, $ts3Token, 'API_TOKEN_SCOPE_DENIED');
        $this->assertDenied($client, self::TS3, $adminToken, 'API_TOKEN_SCOPE_DENIED');
        $this->assertDenied($client, self::TS3, $disabledToken, 'FORBIDDEN');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame($jobsBefore, $em->getConnection()->fetchOne('SELECT COUNT(*) FROM agent_jobs'));
        $ts6 = $em->find(ModuleSetting::class, 'ts6');
        self::assertNotNull($ts6);
        $ts6->setEnabled(false);
        $em->flush();
        $this->assertDenied($client, self::TS6, $ts6Token, 'MODULE_DISABLED');
        $this->readInventory($client, self::TS3.'?limit=1', $ts3Token, [
            'servers' => [['id' => $newId, 'name' => 'TS3 new', 'version' => 3, 'status' => 'provisioning', 'slots' => null]],
            'next_offset' => 1,
        ]);
    }

    private function enableModule(EntityManagerInterface $em, string $module): void
    {
        $setting = $em->find(ModuleSetting::class, $module);
        $this->previousModuleState[$module] = $setting?->isEnabled();
        $setting ??= new ModuleSetting($module, '1', true);
        $setting->setEnabled(true);
        $em->persist($setting);
    }

    private function customer(string $email, UserType $type = UserType::Customer): User
    {
        $customer = $this->createUser($email, $type);
        $customer->setCustomerAccessEnabled(true);
        $customer->setTotpEnabled(true);
        $this->fixtures[] = $customer;

        return $customer;
    }

    private function token(EntityManagerInterface $em, User $customer, string $scope): string
    {
        $credential = 'ewi_'.bin2hex(random_bytes(32));
        $token = new ApiToken($customer, 'TeamSpeak inventory API test', [$scope], substr($credential, 0, 12), hash('sha256', $credential));
        $em->persist($token);
        $this->fixtures[] = $token;

        return $credential;
    }

    /** @param array<string, mixed> $expected */
    private function readInventory(KernelBrowser $client, string $path, string $token, array $expected): void
    {
        $client->request('GET', $path, server: self::headers($token));
        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame($expected, JsonMap::decode((string) $client->getResponse()->getContent()));
    }

    private function assertDenied(KernelBrowser $client, string $path, string $token, string $code): void
    {
        $client->request('GET', $path, server: self::headers($token));
        self::assertResponseStatusCodeSame(403);
        self::assertSame($code, JsonMap::decode((string) $client->getResponse()->getContent())['error_code'] ?? null);
    }

    /** @return array{HTTP_AUTHORIZATION: string} */
    private static function headers(string $token): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
    }
}
