<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\Invoice;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\Payment;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\PaymentStatus;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class ApiInvoiceReadHttpTest extends AbstractWebTestCase
{
    private const string PATH = '/api/v1/customer/invoices';
    private const string SCOPE = 'invoices.read';

    /** @var list<User|ApiToken|Invoice> */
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

                $setting = $em->find(ModuleSetting::class, 'billing');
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

    public function testReadTokenPagesOnlyItsOwnInvoiceSummaries(): void
    {
        $this->seedSite();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $setting = $em->find(ModuleSetting::class, 'billing');
        $this->previousModuleState = $setting?->isEnabled();
        $setting ??= new ModuleSetting('billing', '1', true);
        $setting->setEnabled(true);
        $em->persist($setting);

        $owner = $this->user('owner-invoices@example.test', UserType::Customer);
        $foreign = $this->user('foreign-invoices@example.test', UserType::Customer);
        $admin = $this->user('admin-invoices@example.test', UserType::Admin);
        $disabled = $this->user('disabled-invoices@example.test', UserType::Customer, enabled: false);
        $token = $this->token($em, $owner, self::SCOPE);
        $wrongScope = $this->token($em, $owner, 'support.read');
        $adminToken = $this->token($em, $admin, self::SCOPE);
        $disabledToken = $this->token($em, $disabled, self::SCOPE);

        $suffix = bin2hex(random_bytes(5));
        $due = new \DateTimeImmutable('2026-12-15 00:00:00');
        $paidAt = new \DateTimeImmutable('2026-12-01 09:00:00');
        $open = new Invoice($owner, 'OWN-OPEN-'.$suffix, 1200, 'EUR', $due);
        $open->addFee(200);
        $open->applyCredit(100);
        $open->setBillingDetails(['email' => 'private-billing-address@example.test', 'street' => 'Private invoicing address']);
        $open->addPayment(new Payment($open, 'private-provider', 'private-provider-reference', 400, 'EUR', PaymentStatus::Succeeded));
        $paid = new Invoice($owner, 'OWN-PAID-'.$suffix, 2400, 'USD', $due);
        $paid->markPaid($paidAt);
        $other = new Invoice($foreign, 'FOREIGN-'.$suffix, 1200, 'EUR', $due);
        foreach ([$open, $paid, $other] as $invoice) {
            $em->persist($invoice);
            $this->fixtures[] = $invoice;
        }
        $em->flush();

        $openId = EntityIdentifier::require($open->getId());
        $paidId = EntityIdentifier::require($paid->getId());
        $foreignId = EntityIdentifier::require($other->getId());
        $openData = [
            'id' => $openId,
            'number' => 'OWN-OPEN-'.$suffix,
            'status' => 'open',
            'currency' => 'EUR',
            'amount_total_cents' => 1200,
            'amount_adjusted_cents' => 1300,
            'due_date' => $due->format(DATE_ATOM),
            'paid_at' => null,
            'created_at' => $open->getCreatedAt()->format(DATE_ATOM),
            'cancelled_at' => null,
        ];
        $paidData = [
            'id' => $paidId,
            'number' => 'OWN-PAID-'.$suffix,
            'status' => 'paid',
            'currency' => 'USD',
            'amount_total_cents' => 2400,
            'amount_adjusted_cents' => 2400,
            'due_date' => $due->format(DATE_ATOM),
            'paid_at' => $paidAt->format(DATE_ATOM),
            'created_at' => $paid->getCreatedAt()->format(DATE_ATOM),
            'cancelled_at' => null,
        ];

        self::ensureKernelShutdown();
        $client = self::createClient();
        $this->read($client, self::PATH.'?limit=1', $token, ['invoices' => [$paidData], 'next_offset' => 1]);
        $this->read($client, self::PATH.'?limit=1&offset=1', $token, ['invoices' => [$openData], 'next_offset' => null]);
        $this->read($client, self::PATH.'/'.$openId, $token, ['invoice' => $openData]);
        $this->read($client, self::PATH.'/'.$paidId, $token, ['invoice' => $paidData]);

        $client->request('GET', self::PATH.'/'.$foreignId, server: self::headers($token));
        $notFound = $this->notFound($client);
        $client->request('GET', self::PATH.'/'.($foreignId + 1), server: self::headers($token));
        self::assertSame($notFound, $this->notFound($client));

        foreach ([[$wrongScope, 'API_TOKEN_SCOPE_DENIED'], [$adminToken, 'API_TOKEN_SCOPE_DENIED'], [$disabledToken, 'FORBIDDEN']] as [$credential, $code]) {
            $client->request('GET', self::PATH, server: self::headers($credential));
            self::assertResponseStatusCodeSame(403);
            self::assertSame($code, JsonMap::decode((string) $client->getResponse()->getContent())['error_code'] ?? null);
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $setting = $em->find(ModuleSetting::class, 'billing');
        self::assertNotNull($setting);
        $setting->setEnabled(false);
        $em->flush();

        $client->request('GET', self::PATH.'/'.$openId, server: self::headers($token));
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
        $token = new ApiToken($owner, 'Invoice API test', [$scope], substr($credential, 0, 12), hash('sha256', $credential));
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
