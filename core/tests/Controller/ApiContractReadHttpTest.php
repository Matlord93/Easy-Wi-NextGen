<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\RentalAccount;
use App\Module\Core\Domain\Entity\ShopCategory;
use App\Module\Core\Domain\Entity\ShopContract;
use App\Module\Core\Domain\Entity\ShopOrder;
use App\Module\Core\Domain\Entity\ShopProduct;
use App\Module\Core\Domain\Entity\Site;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\ShopOrderStatus;
use App\Module\Core\Domain\Enum\ShopOrderType;
use App\Module\Core\Domain\Enum\ShopProductKind;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class ApiContractReadHttpTest extends AbstractWebTestCase
{
    private const string PATH = '/api/v1/customer/contracts';

    /** @var list<User|ApiToken|RentalAccount|ShopCategory|ShopProduct|ShopOrder|ShopContract> */
    private array $fixtures = [];
    private ?bool $previousShopState = null;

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

                $setting = $em->find(ModuleSetting::class, 'shop');
                if ($setting !== null) {
                    if ($this->previousShopState === null) {
                        $em->remove($setting);
                    } else {
                        $setting->setEnabled($this->previousShopState);
                    }
                }
                $em->flush();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testReadTokenCanPageAndInspectOnlyItsOwnContractsWhileTheShopIsDisabled(): void
    {
        $this->seedSite();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $owner = $this->user('owner-contract-api@example.test', UserType::Customer);
        $foreign = $this->user('foreign-contract-api@example.test', UserType::Customer);
        $disabled = $this->user('disabled-contract-api@example.test', UserType::Customer, enabled: false);
        $admin = $this->user('admin-contract-api@example.test', UserType::Admin);
        $token = $this->token($em, $owner, 'contracts.read');
        $wrongScope = $this->token($em, $owner, 'kvm.read');
        $disabledToken = $this->token($em, $disabled, 'contracts.read');
        $adminToken = $this->token($em, $admin, 'contracts.read');

        $setting = $em->find(ModuleSetting::class, 'shop');
        $this->previousShopState = $setting?->isEnabled();
        $setting ??= new ModuleSetting('shop', '1', false);
        $setting->setEnabled(false);
        $em->persist($setting);

        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        self::assertNotNull($site);
        $siteId = EntityIdentifier::require($site->getId());
        $category = new ShopCategory($siteId, 'Test contracts', 'api-contracts-'.bin2hex(random_bytes(6)));
        $product = new ShopProduct($siteId, $category, 'Current product name', '', 2799, null, null, 2, 4, 20);
        $ownAccount = new RentalAccount($owner, 'EUR');
        $foreignAccount = new RentalAccount($foreign, 'EUR');
        foreach ([$category, $product, $ownAccount, $foreignAccount] as $entity) {
            $em->persist($entity);
            $this->fixtures[] = $entity;
        }

        $ended = $this->contract($em, $owner, $ownAccount, $product, ['name' => 'Original contract name', 'ssh_key' => 'private-config-field']);
        $startedAt = new \DateTimeImmutable('2026-03-01T10:00:00+00:00');
        $endedAt = new \DateTimeImmutable('2026-03-02T10:00:00+00:00');
        $ended->activate($startedAt);
        $ended->end($endedAt, 'private-billing-note');
        $ended->stopped();
        $pending = $this->contract($em, $owner, $ownAccount, $product, []);
        $foreignContract = $this->contract($em, $foreign, $foreignAccount, $product, []);
        $foreignOrder = $this->contract($em, $foreign, $ownAccount, $product, []);
        $foreignAccountContract = $this->contract($em, $owner, $foreignAccount, $product, []);
        $em->flush();

        $endedId = EntityIdentifier::require($ended->getId());
        $pendingId = EntityIdentifier::require($pending->getId());
        $first = [
            'id' => $pendingId,
            'name' => 'Current product name',
            'kind' => 'gameserver',
            'status' => 'pending',
            'billing_mode' => 'postpaid',
            'unit_price_cents' => 1299,
            'currency' => 'EUR',
            'started_at' => null,
            'ended_at' => null,
        ];
        $second = array_replace($first, [
            'id' => $endedId,
            'name' => 'Original contract name',
            'status' => 'ended',
            'started_at' => $startedAt->format(DATE_ATOM),
            'ended_at' => $endedAt->format(DATE_ATOM),
        ]);
        $foreignIds = [
            EntityIdentifier::require($foreignContract->getId()),
            EntityIdentifier::require($foreignOrder->getId()),
            EntityIdentifier::require($foreignAccountContract->getId()),
        ];

        self::ensureKernelShutdown();
        $client = self::createClient();
        $this->read($client, self::PATH.'?limit=1', $token, ['contracts' => [$first], 'next_offset' => 1]);
        $this->read($client, self::PATH.'?limit=1&offset=1', $token, ['contracts' => [$second], 'next_offset' => null]);
        $this->read($client, self::PATH.'/'.$endedId, $token, ['contract' => $second]);

        $client->request('GET', self::PATH.'/'.(max($foreignIds) + 1), server: self::headers($token));
        $missing = $this->notFound($client);
        foreach ($foreignIds as $id) {
            $client->request('GET', self::PATH.'/'.$id, server: self::headers($token));
            self::assertSame($missing, $this->notFound($client));
        }

        foreach ([[$wrongScope, 'API_TOKEN_SCOPE_DENIED'], [$adminToken, 'API_TOKEN_SCOPE_DENIED'], [$disabledToken, 'FORBIDDEN']] as [$credential, $code]) {
            $client->request('GET', self::PATH, server: self::headers($credential));
            self::assertResponseStatusCodeSame(403);
            self::assertSame($code, JsonMap::decode((string) $client->getResponse()->getContent())['error_code'] ?? null);
        }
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
        $token = new ApiToken($owner, 'Contracts API test', [$scope], substr($credential, 0, 12), hash('sha256', $credential));
        $em->persist($token);
        $this->fixtures[] = $token;

        return $credential;
    }

    /** @param array<string,int|string|bool> $configuration */
    private function contract(EntityManagerInterface $em, User $customer, RentalAccount $account, ShopProduct $product, array $configuration): ShopContract
    {
        $order = new ShopOrder($customer, $product, ShopOrderType::New, ShopOrderStatus::Pending, 1, 1299, 0);
        $contract = new ShopContract($order, $account, ShopProductKind::Gameserver, 'postpaid', $configuration, 1299);
        $order->setContract($contract);
        foreach ([$order, $contract] as $entity) {
            $em->persist($entity);
            $this->fixtures[] = $entity;
        }

        return $contract;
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
