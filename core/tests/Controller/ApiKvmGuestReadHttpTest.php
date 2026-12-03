<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\AgentOrchestrator\Domain\Entity\AgentJob;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Nodes\Domain\Entity\KvmGuestAssignment;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;

final class ApiKvmGuestReadHttpTest extends AbstractWebTestCase
{
    private const string PATH = '/api/v1/customer/kvm/guests';
    private const string SHARED_UUID = 'a56c9936-1060-44bb-89e7-b4b9daef2470';
    private const string ERROR_UUID = 'a56c9936-1060-44bb-89e7-b4b9daef2471';
    private const string FOREIGN_UUID = 'a56c9936-1060-44bb-89e7-b4b9daef2472';

    public function testListsOnlyOwnedAssignmentsAndProjectsTheMatchingNodesStoredInventory(): void
    {
        $fixture = $this->fixture();
        try {
            $client = self::createClient();
            $page = $this->read($client, self::PATH.'?limit=2', $fixture['tokens']['owner']);
            self::assertSame(['guests', 'next_offset'], array_keys($page));
            self::assertSame([$fixture['error_id'], $fixture['second_id']], array_column($page['guests'], 'id'));
            self::assertSame(2, $page['next_offset']);
            self::assertNull($page['guests'][0]['inventory']);
            self::assertSame([
                'name' => 'Second host guest',
                'status' => 'shut off',
                'vcpus' => null,
                'memory_mib' => null,
                'disk_gib' => 20,
            ], $page['guests'][1]['inventory']);

            $last = $this->read($client, self::PATH.'?limit=2&offset=2', $fixture['tokens']['owner']);
            self::assertSame([$fixture['first_id']], array_column($last['guests'], 'id'));
            self::assertNull($last['next_offset']);
            $detail = $this->read($client, self::PATH.'/'.$fixture['first_id'], $fixture['tokens']['owner']);
            self::assertSame(['guest'], array_keys($detail));
            self::assertSame($last['guests'][0], $detail['guest']);
            self::assertSame(['id', 'vm_uuid', 'assigned_at', 'inventory'], array_keys($detail['guest']));
            self::assertSame(self::SHARED_UUID, $detail['guest']['vm_uuid']);
            self::assertSame([
                'name' => 'First host guest',
                'status' => 'running',
                'vcpus' => 2,
                'memory_mib' => 4096,
                'disk_gib' => 80,
            ], $detail['guest']['inventory']);
            self::assertStringNotContainsString('SYNTHETIC-PRIVATE-INVENTORY', (string) $client->getResponse()->getContent());
            self::assertSame($fixture['job_count'], self::getContainer()->get(EntityManagerInterface::class)->getRepository(AgentJob::class)->count());
        } finally {
            $this->restoreFixture($fixture);
        }
    }

    public function testDeniesForeignAssignmentsWrongScopesRolesAndDisabledModules(): void
    {
        $fixture = $this->fixture();
        try {
            $client = self::createClient();
            foreach (['wrong_scope', 'admin', 'disabled_customer'] as $token) {
                $client->request('GET', self::PATH, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$fixture['tokens'][$token]]);
                self::assertResponseStatusCodeSame(403);
            }

            $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$fixture['tokens']['owner']];
            $client->request('GET', self::PATH.'/'.$fixture['foreign_id'], server: $server);
            self::assertResponseStatusCodeSame(404);
            $foreign = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $client->request('GET', self::PATH.'/'.($fixture['foreign_id'] + 100), server: $server);
            self::assertResponseStatusCodeSame(404);
            $missing = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($missing['error']['code'], $foreign['error']['code']);
            self::assertSame($missing['error']['message'], $foreign['error']['message']);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $setting = $em->find(ModuleSetting::class, 'kvm');
            self::assertInstanceOf(ModuleSetting::class, $setting);
            $setting->setEnabled(false);
            $em->flush();
            $client->request('GET', self::PATH, server: $server);
            self::assertResponseStatusCodeSame(403);
            $denied = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('MODULE_DISABLED', $denied['error_code']);
        } finally {
            $this->restoreFixture($fixture);
        }
    }

    /**
     * @return array{
     *     tokens: array{owner: string, wrong_scope: string, admin: string, disabled_customer: string},
     *     first_id: int, second_id: int, error_id: int, foreign_id: int,
     *     previous_module: ?bool, previous_two_factor: array<string, mixed>,
     *     job_ids: list<string>, job_count: int
     * }
     */
    private function fixture(): array
    {
        $this->seedSite();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $previousSetting = $em->find(ModuleSetting::class, 'kvm');
        $previousEnabled = $previousSetting?->isEnabled();
        $setting = $previousSetting ?? new ModuleSetting('kvm', '1', true);
        $setting->setEnabled(true);
        $em->persist($setting);
        $settings = self::getContainer()->get(AppSettingsService::class);
        $twoFactorPolicy = [
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => false,
        ];
        $previousTwoFactor = array_intersect_key($settings->getSettings(), $twoFactorPolicy);
        $settings->updateSettings($twoFactorPolicy);
        $owner = $this->createUser('kvm-read-owner@example.test', UserType::Customer);
        $owner->setCustomerAccessEnabled(true);
        $foreign = $this->createUser('kvm-read-foreign@example.test', UserType::Customer);
        $foreign->setCustomerAccessEnabled(true);
        $admin = $this->createUser('kvm-read-admin@example.test', UserType::Admin);
        $disabled = $this->createUser('kvm-read-disabled@example.test', UserType::Customer);
        $disabled->setCustomerAccessEnabled(false);

        $firstNode = new Agent(Uuid::v4()->toRfc4122(), ['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'c']);
        $secondNode = new Agent(Uuid::v4()->toRfc4122(), ['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'c']);
        $em->persist($firstNode);
        $em->persist($secondNode);

        $first = new KvmGuestAssignment($firstNode, self::SHARED_UUID, $owner);
        $second = new KvmGuestAssignment($secondNode, self::SHARED_UUID, $owner);
        $error = new KvmGuestAssignment($firstNode, self::ERROR_UUID, $owner);
        $foreignAssignment = new KvmGuestAssignment($firstNode, self::FOREIGN_UUID, $foreign);
        foreach ([$first, $second, $error, $foreignAssignment] as $assignment) {
            $em->persist($assignment);
        }

        $firstInventory = $this->inventory($em, $firstNode, [
            [
                'id' => self::SHARED_UUID, 'managed' => true, 'label' => 'First host guest', 'state' => 'running',
                'vcpus' => 2, 'memory_mib' => 4096, 'disk_gib' => 80,
                'cloud_init' => ['username' => 'SYNTHETIC-PRIVATE-INVENTORY'],
                'static_addresses' => [['address' => '192.0.2.10/24']],
                'console_enabled' => true,
                'path' => '/SYNTHETIC-PRIVATE-INVENTORY/disk',
            ],
            ['id' => self::ERROR_UUID, 'managed' => true, 'label' => 'Broken row', 'error' => 'SYNTHETIC-PRIVATE-INVENTORY'],
            ['id' => self::ERROR_UUID, 'managed' => false, 'label' => 'Unmanaged row'],
            ['id' => self::FOREIGN_UUID, 'managed' => true, 'label' => 'Foreign host guest'],
        ]);
        $secondInventory = $this->inventory($em, $secondNode, [
            ['id' => self::SHARED_UUID, 'managed' => true, 'label' => 'Second host guest', 'state' => 'shut off', 'vcpus' => -5, 'memory_mib' => true, 'disk_gib' => '20'],
        ]);
        $tokens = [
            'owner' => $this->token($em, $owner, 'kvm.read'),
            'wrong_scope' => $this->token($em, $owner, 'games.inventory.read'),
            'admin' => $this->token($em, $admin, 'kvm.read'),
            'disabled_customer' => $this->token($em, $disabled, 'kvm.read'),
        ];
        $em->flush();
        $jobCount = $em->getRepository(AgentJob::class)->count();
        self::ensureKernelShutdown();

        return [
            'tokens' => $tokens,
            'first_id' => EntityIdentifier::require($first->getId()),
            'second_id' => EntityIdentifier::require($second->getId()),
            'error_id' => EntityIdentifier::require($error->getId()),
            'foreign_id' => EntityIdentifier::require($foreignAssignment->getId()),
            'previous_module' => $previousEnabled,
            'previous_two_factor' => $previousTwoFactor,
            'job_ids' => [$firstInventory, $secondInventory],
            'job_count' => $jobCount,
        ];
    }

    /**
     * @param array{
     *     previous_module: ?bool, previous_two_factor: array<string, mixed>,
     *     job_ids: list<string>, tokens: array<string, string>
     * } $fixture
     */
    private function restoreFixture(array $fixture): void
    {
        self::ensureKernelShutdown();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $setting = $em->find(ModuleSetting::class, 'kvm');
        if ($setting instanceof ModuleSetting) {
            if ($fixture['previous_module'] === null) {
                $em->remove($setting);
            } else {
                $setting->setEnabled($fixture['previous_module']);
            }
        }
        foreach ($fixture['job_ids'] as $jobId) {
            $job = $em->find(AgentJob::class, $jobId);
            if ($job instanceof AgentJob) {
                $em->remove($job);
            }
        }
        $tokens = $em->getRepository(ApiToken::class);
        foreach ($fixture['tokens'] as $token) {
            $record = $tokens->findOneBy(['tokenHash' => hash('sha256', $token)]);
            if ($record instanceof ApiToken) {
                $em->remove($record);
            }
        }
        $em->flush();
        self::getContainer()->get(AppSettingsService::class)->updateSettings($fixture['previous_two_factor']);
    }

    /** @param list<array<string, mixed>> $guests */
    private function inventory(EntityManagerInterface $em, Agent $node, array $guests): string
    {
        $id = Uuid::v4()->toRfc4122();
        $job = new AgentJob($id, $node, 'kvm.managed', ['action' => 'inspect']);
        $job->setResultPayload(['inventory' => ['guests' => $guests]]);
        $em->persist($job);

        return $id;
    }

    private function token(EntityManagerInterface $em, User $owner, string $scope): string
    {
        $raw = 'ewi_'.bin2hex(random_bytes(32));
        $em->persist(new ApiToken($owner, $scope, [$scope], substr($raw, 0, 12), hash('sha256', $raw)));

        return $raw;
    }

    private function read(KernelBrowser $client, string $path, string $token): array
    {
        $client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control', ''));

        return json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
