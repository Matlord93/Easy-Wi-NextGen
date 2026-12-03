<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\SecretsCryptoInterface;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Nodes\Domain\Entity\ProxmoxCluster;
use App\Module\Nodes\Domain\Entity\ProxmoxGuestAssignment;
use App\Module\Nodes\Domain\Proxmox\ProxmoxConnection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class ApiProxmoxReadHttpTest extends AbstractWebTestCase
{
    private const string PATH = '/api/v1/customer/proxmox/guests';
    private const string SCOPE = 'proxmox.read';

    /** @var list<User|ApiToken|ProxmoxCluster|ProxmoxGuestAssignment> */
    private array $fixtures = [];
    private ?bool $previousModuleState = null;

    #[\Override]
    protected function tearDown(): void
    {
        try {
            if ($this->fixtures !== []) {
                $em = self::getContainer()->get(EntityManagerInterface::class);
                foreach (array_reverse($this->fixtures) as $fixture) {
                    if ($fixture->getId() !== null && ($entity = $em->find($fixture::class, $fixture->getId())) !== null) {
                        $em->remove($entity);
                    }
                }

                $setting = $em->find(ModuleSetting::class, 'proxmox');
                if ($setting !== null) {
                    if ($this->previousModuleState === null) {
                        $em->remove($setting);
                    } else {
                        $setting->setEnabled($this->previousModuleState);
                    }
                }
                $em->flush();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testReadTokenCanPageAndInspectOnlyItsOwnPersistedAssignments(): void
    {
        $this->seedSite();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $setting = $em->find(ModuleSetting::class, 'proxmox');
        $this->previousModuleState = $setting?->isEnabled();
        $setting ??= new ModuleSetting('proxmox', '1', true);
        $setting->setEnabled(true);
        $em->persist($setting);

        $owner = $this->user('owner-proxmox@example.test', UserType::Customer);
        $foreign = $this->user('foreign-proxmox@example.test', UserType::Customer);
        $admin = $this->user('admin-proxmox@example.test', UserType::Admin);
        $disabled = $this->user('disabled-proxmox@example.test', UserType::Customer, enabled: false);
        $token = $this->token($em, $owner, self::SCOPE);
        $otherScope = $this->token($em, $owner, 'kvm.read');
        $adminToken = $this->token($em, $admin, self::SCOPE);
        $disabledToken = $this->token($em, $disabled, self::SCOPE);

        $crypto = $this->createStub(SecretsCryptoInterface::class);
        $crypto->method('encrypt')->willReturn('private-encrypted-cluster-token');
        $cluster = new ProxmoxCluster(
            'Private cluster',
            new ProxmoxConnection('https://private-proxmox.example.test', 'api@pve!testing', 'private-cluster-token'),
            $crypto,
        );
        $cluster->setEnabled(false);
        $em->persist($cluster);
        $this->fixtures[] = $cluster;

        $vm = new ProxmoxGuestAssignment($cluster, 100, 'qemu', $owner, 'easywi-owned-1111111111111111', 'private-backup-storage');
        $vm->setRootPasswordHandoff(['operation' => 'install', 'expires_at' => time() + 300, 'ciphertext' => 'private-password-handoff']);
        $container = new ProxmoxGuestAssignment($cluster, 101, 'lxc', $owner, 'easywi-owned-2222222222222222');
        $other = new ProxmoxGuestAssignment($cluster, 102, 'qemu', $foreign, 'easywi-owned-3333333333333333');
        foreach ([$vm, $container, $other] as $assignment) {
            $em->persist($assignment);
            $this->fixtures[] = $assignment;
        }
        $em->flush();

        $vmId = EntityIdentifier::require($vm->getId());
        $containerId = EntityIdentifier::require($container->getId());
        $foreignId = EntityIdentifier::require($other->getId());
        $vmData = ['id' => $vmId, 'vm_id' => 100, 'type' => 'qemu', 'assigned_at' => $vm->getAssignedAt()?->format(DATE_ATOM)];
        $containerData = ['id' => $containerId, 'vm_id' => 101, 'type' => 'lxc', 'assigned_at' => null];
        $em->getConnection()->executeStatement('UPDATE proxmox_guest_assignments SET assigned_at = NULL WHERE id = ?', [$containerId]);

        self::ensureKernelShutdown();
        $client = self::createClient();
        $this->read($client, self::PATH.'?limit=1', $token, ['guests' => [$containerData], 'next_offset' => 1]);
        $this->read($client, self::PATH.'?limit=1&offset=1', $token, ['guests' => [$vmData], 'next_offset' => null]);
        $this->read($client, self::PATH.'/'.$vmId, $token, ['guest' => $vmData]);
        $this->read($client, self::PATH.'/'.$containerId, $token, ['guest' => $containerData]);

        $client->request('GET', self::PATH.'/'.$foreignId, server: self::headers($token));
        $notFound = $this->notFound($client);
        $client->request('GET', self::PATH.'/'.($foreignId + 1), server: self::headers($token));
        self::assertSame($notFound, $this->notFound($client));

        foreach ([[$otherScope, 'API_TOKEN_SCOPE_DENIED'], [$adminToken, 'API_TOKEN_SCOPE_DENIED'], [$disabledToken, 'FORBIDDEN']] as [$credential, $code]) {
            $client->request('GET', self::PATH, server: self::headers($credential));
            self::assertResponseStatusCodeSame(403);
            self::assertSame($code, JsonMap::decode((string) $client->getResponse()->getContent())['error_code'] ?? null);
        }

        foreach (['0', '10000000000'] as $invalidId) {
            $client->request('GET', self::PATH.'/'.$invalidId, server: self::headers($token));
            self::assertResponseStatusCodeSame(404);
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $setting = $em->find(ModuleSetting::class, 'proxmox');
        self::assertNotNull($setting);
        $setting->setEnabled(false);
        $em->flush();

        $client->request('GET', self::PATH.'/'.$vmId, server: self::headers($token));
        self::assertResponseStatusCodeSame(403);
        self::assertSame('MODULE_DISABLED', JsonMap::decode((string) $client->getResponse()->getContent())['error_code'] ?? null);
    }

    private function user(string $email, UserType $type, bool $enabled = true): User
    {
        $user = $this->createUser($email, $type);
        $user->setCustomerAccessEnabled($enabled);
        $user->setTotpEnabled(true);
        $this->fixtures[] = $user;

        return $user;
    }

    private function token(EntityManagerInterface $em, User $owner, string $scope): string
    {
        $credential = 'ewi_'.bin2hex(random_bytes(32));
        $token = new ApiToken($owner, 'Proxmox API test', [$scope], substr($credential, 0, 12), hash('sha256', $credential));
        $em->persist($token);
        $this->fixtures[] = $token;

        return $credential;
    }

    /** @return array<string, string> */
    private static function headers(string $credential): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.$credential, 'HTTP_ACCEPT' => 'application/json'];
    }

    /** @param array<string, mixed> $expected */
    private function read(KernelBrowser $client, string $path, string $credential, array $expected): void
    {
        $client->request('GET', $path, server: self::headers($credential));
        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame($expected, JsonMap::decode((string) $client->getResponse()->getContent()));
    }

    /** @return array<string, mixed> */
    private function notFound(KernelBrowser $client): array
    {
        self::assertResponseStatusCodeSame(404);
        $payload = JsonMap::decode((string) $client->getResponse()->getContent());
        $error = JsonMap::fromValue($payload['error'] ?? null);
        self::assertNotNull($error);
        self::assertSame('NOT_FOUND', $error['code']);
        unset($error['request_id'], $error['correlation_id']);

        return $error;
    }
}
