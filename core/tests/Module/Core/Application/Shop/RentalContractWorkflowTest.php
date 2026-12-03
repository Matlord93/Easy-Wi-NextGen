<?php

declare(strict_types=1);

namespace App\Tests\Module\Core\Application\Shop;

use App\Module\AgentOrchestrator\Domain\Entity\AgentJob;
use App\Module\AgentOrchestrator\Domain\Enum\AgentJobStatus;
use App\Module\Core\Application\Contracts\ContractQuote;
use App\Module\Core\Application\Contracts\RentalAccounts;
use App\Module\Core\Application\Contracts\RentalCapacity;
use App\Module\Core\Application\Contracts\RentalContracts;
use App\Module\Core\Application\Billing\InvoiceAdjustmentService;
use App\Module\Core\Application\Billing\PaymentRecorder;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\AuditLog;
use App\Module\Core\Domain\Entity\InstanceSchedule;
use App\Module\Core\Domain\Entity\Invoice;
use App\Module\Core\Domain\Entity\InvoiceArchive;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\Payment;
use App\Module\Core\Domain\Entity\PaymentCheckout;
use App\Module\Core\Domain\Entity\RentalCapacityLease;
use App\Module\Core\Domain\Entity\RentalCredit;
use App\Module\Core\Domain\Entity\ShopCategory;
use App\Module\Core\Domain\Entity\ShopContract;
use App\Module\Core\Domain\Entity\ShopCoupon;
use App\Module\Core\Domain\Entity\ShopProduct;
use App\Module\Core\Domain\Entity\Site;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\WalletEntry;
use App\Module\Core\Domain\Enum\InvoiceStatus;
use App\Module\Core\Domain\Enum\InstanceScheduleAction;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Module\Core\Domain\Enum\PaymentStatus;
use App\Module\Core\Domain\Enum\ShopProductKind;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Core\Domain\ValueObject\MinuteTariff;
use App\Module\Gameserver\Infrastructure\Client\AgentGameServerClientInterface;
use App\Module\PanelCustomer\UI\Controller\Api\AgentApiController;
use App\Module\Ports\Application\NodePortAvailability;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

final class RentalContractWorkflowTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private User $customer;
    private User $admin;
    private ShopProduct $product;
    private RentalContracts $service;
    private ContractQuote $quotes;
    private RentalAccounts $accounts;
    private \App\Tests\Support\ProxmoxFixture $proxmoxFixture;
    private array $environment = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        foreach (['DATABASE_URL' => 'sqlite:///:memory:', 'EASYWI_DB_CONFIG_PATH' => '/tmp/easywi-rental-no-config.json'] as $key => $value) {
            $this->environment[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null];
            $_SERVER[$key] = $_ENV[$key] = $value;
        }
        self::bootKernel();
        $this->proxmoxFixture = new \App\Tests\Support\ProxmoxFixture();
        self::getContainer()->set(\App\Module\Nodes\Application\Proxmox\ProxmoxApiClient::class, $this->proxmoxFixture->client());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->customer = new User('rental@example.test', UserType::Customer);
        $this->customer->setPasswordHash('unused');
        $this->admin = new User('rental-admin@example.test', UserType::Admin);
        $this->admin->setPasswordHash('unused');
        $site = new Site('Rental', 'localhost');
        $node = new Agent('rental-node', ['key_id' => 'fixture', 'nonce' => 'fixture', 'ciphertext' => 'fixture']);
        $node->recordHeartbeat(['os' => 'linux'], 'fixture', null);
        $template = new Template('rental-fixture', 'Fixture', '', null, null, [], './server', [], [], [], [], 'true', 'true', [], [], [], [], ['linux']);
        foreach ([$this->customer, $this->admin, $site, $node, $template] as $e) {
            $this->em->persist($e);
        } $this->em->flush();
        $this->em->persist(new \App\Module\Core\Domain\Entity\RentalCapacityPool('agent:'.$node->getId(), ['cpu' => 1000, 'ram_mib' => 10000000, 'disk_mib' => 10000000, 'ports' => 10000, 'ipv4' => 1000, 'slots' => 10000, 'systems' => 1000]));
        $category = new ShopCategory($site->getId(), 'Rental', 'rental');
        $this->em->persist($category);
        $this->product = new ShopProduct($site->getId(), $category, 'Rental server', '', 43200, $template, $node, 1, 2, 20);
        $this->em->persist($this->product);
        $this->em->flush();
        $this->service = self::getContainer()->get(RentalContracts::class);
        $this->quotes = self::getContainer()->get(ContractQuote::class);
        $this->accounts = self::getContainer()->get(RentalAccounts::class);
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        foreach ($this->environment as $key => [$server,$env]) {
            if (null === $server) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $server;
            }if (null === $env) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $env;
            }
        }parent::tearDown();
    }

    private function order(string $mode = 'postpaid', array $extra = [], ?string $nonce = null): ShopContract
    {
        $input = array_replace(['billing_mode' => $mode], $extra);
        $quote = $this->quotes->build($this->product, $input, true);

        return $this->service->order($this->customer, $this->product, $input, $nonce ?? bin2hex(random_bytes(16)), ContractQuote::digest($quote));
    }

    private function activate(ShopContract $contract, \DateTimeImmutable $at): void
    {
        $this->service->run($at, Request::create('https://localhost/shop'));
        $job = $this->em->find(Job::class, $contract->getJobId());
        self::assertNotNull($job);
        $job->transitionTo(JobStatus::Running);
        $job->transitionTo(JobStatus::Succeeded);
        (new \ReflectionProperty($job, 'updatedAt'))->setValue($job, $at);
        $this->em->flush();
        $this->service->run($at->modify('+1 minute'), Request::create('https://localhost/shop'));
        self::assertSame('active', $contract->getStatus());
    }

    public function testMonthlyPrepaymentWaitsForFullPaymentAndStartsThePaidTermOnlyAfterProvisioning(): void
    {
        $this->product->configureKind(ShopProductKind::Gameserver, ['billing_policy' => 'monthly_prepaid']);
        $this->em->flush();
        $account = $this->accounts->forCustomer($this->customer, 'EUR');
        $availableCredit = $this->accounts->availableCreditUnits($account);
        self::assertGreaterThan(0, $availableCredit);
        $nonce = str_repeat('b', 32);
        $contract = $this->order('monthly_prepaid', nonce: $nonce);
        $invoice = $contract->getPrepaymentInvoice();
        self::assertNotNull($invoice);
        self::assertSame($invoice->getId(), $this->order('monthly_prepaid', nonce: $nonce)->getPrepaymentInvoice()?->getId());
        self::assertSame(43200, $invoice->getAmountTotalCents());
        self::assertSame(InvoiceStatus::Open, $invoice->getStatus());
        self::assertNull($contract->getOrder()->getInstance());
        self::assertSame($availableCredit, $this->accounts->availableCreditUnits($account));

        $request = Request::create('https://localhost/shop');
        $now = new \DateTimeImmutable();
        $this->service->run($now, $request);
        self::assertSame('pending', $contract->getStatus());
        self::assertNull($contract->getJobId());
        self::assertNull($contract->getOrder()->getInstance());

        $payments = self::getContainer()->get(PaymentRecorder::class);
        $payments->record($invoice, 'bank_transfer', 'prepaid-test-partial', 100, 'EUR', PaymentStatus::Succeeded);
        $this->service->run($now->modify('+1 minute'), $request);
        self::assertNull($contract->getJobId());

        $payments->record($invoice, 'bank_transfer', 'prepaid-test-full', 43100, 'EUR', PaymentStatus::Succeeded);
        $provided = $now->modify('+2 minutes');
        $this->activate($contract, $provided);
        self::assertTrue($contract->hasAppliedPrepayment());
        self::assertSame($provided->modify('+30 days')->format(DATE_ATOM), $contract->getTermEndsAt()?->format(DATE_ATOM));
        self::assertSame(0, $contract->getChargedMinutes());

        $end = $contract->getTermEndsAt() ?? throw new \LogicException('Expected paid period.');
        $this->service->run($end->modify('-7 days'), $request);
        $renewal = $contract->getPrepaymentInvoice();
        self::assertNotNull($renewal);
        self::assertNotSame($invoice->getId(), $renewal->getId());
        self::assertSame(43200, $renewal->getAmountTotalCents());
        $this->service->run($end->modify('-6 days'), $request);
        self::assertSame($renewal->getId(), $contract->getPrepaymentInvoice()?->getId());
        $payments->record($renewal, 'bank_transfer', 'prepaid-test-renewal', 43200, 'EUR', PaymentStatus::Succeeded);
        $this->service->cancel($contract, $this->customer, $request, $end->modify('-5 days'));
        self::assertSame('active', $contract->getStatus());

        $this->service->run($end, $request);
        self::assertSame($end->modify('+30 days')->format(DATE_ATOM), $contract->getTermEndsAt()?->format(DATE_ATOM));
        self::assertSame(0, $contract->getChargedMinutes());
        $this->service->run($end->modify('+24 days'), $request);
        self::assertSame($renewal->getId(), $contract->getPrepaymentInvoice()?->getId());
        $this->service->run($end->modify('+30 days'), $request);
        self::assertSame('stopping', $contract->getStatus());
        self::assertNotNull($contract->getStopJobId());
    }

    public function testUnpaidMonthlyOrderExpiresAndReturnsCapacityWithoutCreatingAResource(): void
    {
        $this->product->configureKind(ShopProductKind::Gameserver, ['billing_policy' => 'monthly_prepaid']);
        $coupon = new ShopCoupon($this->product->getSiteId(), 'EXPIRY10', 'percent', 10, maximumUses: 1);
        $this->em->persist($coupon);
        $this->em->flush();
        $contract = $this->order('monthly_prepaid', ['coupon' => 'EXPIRY10']);
        $invoice = $contract->getPrepaymentInvoice();
        self::assertNotNull($invoice);
        $leases = $this->em->getRepository(RentalCapacityLease::class);
        self::assertNotNull($leases->findOneBy(['contract' => $contract, 'releasedAt' => null]));
        self::assertSame(1, $coupon->getUsedCount());
        $payments = self::getContainer()->get(PaymentRecorder::class);
        $payments->record($invoice, 'bank_transfer', 'prepaid-expiry-partial', 100, 'EUR', PaymentStatus::Succeeded);

        $this->service->run($invoice->getDueDate()->modify('+1 minute'), Request::create('https://localhost/shop'));
        self::assertSame('ended', $contract->getStatus());
        self::assertSame(InvoiceStatus::Cancelled, $invoice->getStatus());
        self::assertNull($contract->getOrder()->getInstance());
        self::assertNull($leases->findOneBy(['contract' => $contract, 'releasedAt' => null]));
        self::assertSame(0, $coupon->getUsedCount());
        $review = $this->em->getRepository(AuditLog::class)->findOneBy(['action' => 'rental.prepayment.settlement_review']);
        self::assertSame(['invoice_id' => $invoice->getId(), 'received_cents' => 100], $review?->getPayload());
    }

    public function testMonthlyPrepaymentSuspendsWhileRenewalSettlesAndRestoresTheSameServer(): void
    {
        $this->product->configureKind(ShopProductKind::Gameserver, ['billing_policy' => 'monthly_prepaid']);
        $this->em->flush();
        $contract = $this->order('monthly_prepaid');
        $invoice = $contract->getPrepaymentInvoice();
        self::assertNotNull($invoice);
        $payments = self::getContainer()->get(PaymentRecorder::class);
        $payments->record($invoice, 'bank_transfer', 'prepaid-hold-initial', $invoice->getAmountTotalCents(), 'EUR', PaymentStatus::Succeeded);
        $this->activate($contract, new \DateTimeImmutable());
        $instance = $contract->getOrder()->getInstance();
        self::assertNotNull($instance);
        $schedule = new InstanceSchedule($instance, $this->customer, InstanceScheduleAction::Restart, '0 4 * * *', 'UTC', true);
        $this->em->persist($schedule);
        $this->em->flush();

        $request = Request::create('https://localhost/shop');
        $end = $contract->getTermEndsAt() ?? throw new \LogicException('Expected paid period.');
        $this->service->run($end->modify('-7 days'), $request);
        $renewal = $contract->getPrepaymentInvoice();
        self::assertNotNull($renewal);
        $checkout = new PaymentCheckout($renewal, 'stripe', 'prepaid-hold-renewal', $renewal->getAmountTotalCents(), 'EUR');
        (new \ReflectionProperty($checkout, 'createdAt'))->setValue($checkout, $end->modify('-1 minute'));
        $this->em->persist($checkout);
        $this->em->flush();

        $this->service->run($end, $request);
        self::assertTrue($contract->isPrepaymentOnHold());
        self::assertSame('active', $contract->getStatus());
        self::assertSame(InstanceStatus::Suspended, $instance->getStatus());
        self::assertTrue($schedule->isEnabled());
        $stop = $this->em->find(Job::class, $contract->getStopJobId());
        self::assertNotNull($stop);

        $queuedStart = new Job('instance.start', ['agent_id' => $instance->getNode()->getId(), 'instance_id' => (string) $instance->getId()]);
        $this->em->persist($queuedStart);
        $this->em->flush();
        $agentApi = self::getContainer()->get(AgentApiController::class);
        $this->em->getConnection()->transactional(static function () use ($agentApi, $instance): void {
            (new \ReflectionMethod($agentApi, 'buildJobsResponse'))->invoke($agentApi, $instance->getNode());
        });
        self::assertSame(JobStatus::Cancelled, $queuedStart->getStatus());
        self::assertSame(JobStatus::Claimed, $stop->getStatus());

        $payments->record($renewal, 'stripe', 'prepaid-hold-renewal', $renewal->getAmountTotalCents(), 'EUR', PaymentStatus::Succeeded);
        $this->service->run($end->modify('+1 minute'), $request);
        self::assertTrue($contract->isPrepaymentOnHold());
        self::assertSame($stop->getId(), $contract->getStopJobId());

        $stop->transitionTo(JobStatus::Running);
        $stop->transitionTo(JobStatus::Succeeded);
        $this->em->flush();
        $resumedAt = $end->modify('+2 minutes');
        $this->service->run($resumedAt, $request);
        self::assertFalse($contract->isPrepaymentOnHold());
        self::assertSame($instance, $contract->getOrder()->getInstance());
        self::assertSame(InstanceStatus::Stopped, $instance->getStatus());
        self::assertSame($resumedAt->modify('+30 days')->format(DATE_ATOM), $contract->getTermEndsAt()?->format(DATE_ATOM));
        self::assertTrue($schedule->isEnabled());
    }

    public function testMonthlyPrepaymentCanExpireAfterThePendingCheckoutSettlementWindow(): void
    {
        $this->product->configureKind(ShopProductKind::Gameserver, ['billing_policy' => 'monthly_prepaid']);
        $this->em->flush();
        $contract = $this->order('monthly_prepaid');
        $invoice = $contract->getPrepaymentInvoice();
        self::assertNotNull($invoice);
        $checkout = new PaymentCheckout($invoice, 'stripe', 'prepaid-initial-settling', $invoice->getAmountTotalCents(), 'EUR');
        $checkoutStartedAt = $invoice->getDueDate()->modify('-2 days');
        (new \ReflectionProperty($checkout, 'createdAt'))->setValue($checkout, $checkoutStartedAt);
        $this->em->persist($checkout);
        $this->em->flush();

        $request = Request::create('https://localhost/shop');
        try {
            $this->service->cancel($contract, $this->customer, $request, $checkoutStartedAt);
            self::fail('Cancellation must wait for the in-flight payment.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('Zahlung wird gerade verarbeitet', $error->getMessage());
        }
        self::assertTrue($this->em->isOpen());
        self::assertNull($contract->getCancelledAt());
        $this->service->run($invoice->getDueDate()->modify('+1 day'), $request);
        self::assertSame('pending', $contract->getStatus());
        self::assertSame(InvoiceStatus::Open, $invoice->getStatus());
        self::assertNull($contract->getOrder()->getInstance());
        $this->service->run($checkoutStartedAt->modify('+14 days +1 minute'), $request);
        self::assertSame('ended', $contract->getStatus());
        self::assertSame(InvoiceStatus::Cancelled, $invoice->getStatus());
    }

    public function testShopGameserverUsesTheConfiguredNodeDirectoryAndKeepsExistingInstallPath(): void
    {
        $node = $this->product->getProvisioningNode();
        $node->setMetadata(['os' => 'linux', 'instance_base_dirs' => ['/mnt/game-disk', '/srv/other-games']]);
        $this->em->persist(new \App\Module\Core\Domain\Entity\AppSetting('instance_base_dir', 'var/easywi'));
        $this->em->flush();
        $contract = $this->order();
        $instance = $contract->getOrder()->getInstance();
        self::assertNotNull($instance);
        self::assertSame('/mnt/game-disk', $instance->getInstanceBaseDir());
        self::assertStringStartsWith('/mnt/game-disk/gs', $instance->getInstallPath());
        $path = $instance->getInstallPath();
        $node->setMetadata(['os' => 'linux', 'instance_base_dirs' => ['/srv/changed-config']]);
        $this->em->flush();
        $this->service->run(new \DateTimeImmutable(), Request::create('/shop'));
        self::assertSame($path, $instance->getInstallPath());
        self::assertSame('/mnt/game-disk', $instance->getInstanceBaseDir());
    }

    public function testProductCanSelectAnotherInstallDirectoryOfTheSameNode(): void
    {
        $this->product->getProvisioningNode()->setMetadata(['os' => 'linux', 'instance_base_dirs' => ['/mnt/game-disk', '/srv/other-games']]);
        $this->product->configureKind(ShopProductKind::Gameserver, ['instance_base_dir' => '/srv/other-games']);
        $this->em->flush();
        $instance = $this->order()->getOrder()->getInstance();
        self::assertSame('/srv/other-games', $instance->getInstanceBaseDir());
        self::assertStringStartsWith('/srv/other-games/gs', $instance->getInstallPath());
    }

    public function testSharedGameserverCheckoutRequiresTheSelectedReflinkDirectoryAndKeepsThatMode(): void
    {
        $template = $this->product->getTemplate();
        $template->setGameKey('cs2');
        $template->setSteamAppId(730);
        $template->setSniperProfile('steam');
        $template->setRequiredPorts([['name' => 'game', 'protocol' => 'udp']]);
        $template->setInstallCommand('steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 730 validate +quit');
        $template->setUpdateCommand('steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 730 +quit');
        $node = $this->product->getNode();
        $node->setJobConcurrency(2);
        $node->setMetadata(['os' => 'linux', 'gameserver_depot_cache' => true, 'instance_base_dirs' => ['/srv/games', '/srv/other-games'],
            'gameserver_depot_reflink_dirs' => ['/srv/games']]);
        $agent = $this->createStub(AgentGameServerClientInterface::class);
        $agent->method('checkFreePortsForNode')->willReturnCallback(static fn (Agent $node, array $checks): array => array_map(static fn (array $check): array => $check + ['free' => true], $checks));
        self::getContainer()->set(NodePortAvailability::class, new NodePortAvailability($agent));
        $this->em->persist(new PortPool($node, 'Shared game ports', 'shared', 27000, 27010));
        $this->product->configureKind(ShopProductKind::Gameserver, ['instance_base_dir' => '/srv/other-games', 'gameserver_storage_mode' => 'shared']);
        $this->em->flush();

        try {
            $this->order();
            self::fail('A shared product must reject a directory without tested reflink support.');
        } catch (\DomainException $error) {
            self::assertSame('Der gewählte Speicher ist zurzeit nicht verfügbar.', $error->getMessage());
        }
        self::assertSame(0, $this->em->getRepository(ShopContract::class)->count([]));

        $this->product->configureKind(ShopProductKind::Gameserver, ['instance_base_dir' => '/srv/games', 'gameserver_storage_mode' => 'shared']);
        $this->em->flush();
        $contract = $this->order();
        self::assertSame('shared', $contract->getConfiguration()['gameserver_storage_mode']);
        $instance = $contract->getOrder()->getInstance();
        self::assertNotNull($instance);
        self::assertSame('shared', $instance->getStorageMode()->value);

        $otherCustomer = new User('second-shared-rental@example.test', UserType::Customer);
        $otherCustomer->setPasswordHash('unused');
        $this->em->persist($otherCustomer);
        $this->em->flush();
        $input = ['billing_mode' => 'postpaid'];
        $otherContract = $this->service->order($otherCustomer, $this->product, $input, bin2hex(random_bytes(16)), ContractQuote::digest($this->quotes->build($this->product, $input, true)));
        $otherInstance = $otherContract->getOrder()->getInstance();
        self::assertNotNull($otherInstance);
        self::assertNotSame($instance->getInstallPath(), $otherInstance->getInstallPath());

        $this->product->configureKind(ShopProductKind::Gameserver, ['gameserver_storage_mode' => 'dedicated']);
        $this->em->flush();
        $this->service->run(new \DateTimeImmutable(), Request::create('/shop'));
        $job = $this->em->find(Job::class, $contract->getJobId());
        self::assertNotNull($job);
        self::assertTrue($job->getPayload()['game_depot_cache']['require_reflink']);

        $agentApi = self::getContainer()->get(AgentApiController::class);
        $dispatch = (new \ReflectionMethod($agentApi, 'buildJobsResponse'))->getClosure($agentApi);
        $response = $this->em->getConnection()->transactional(static fn () => $dispatch($node));
        $jobs = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['jobs'];
        $dispatched = array_column(array_column($jobs, 'payload'), null, 'customer_id');
        self::assertCount(2, $dispatched);
        $first = $dispatched[$this->customer->getId()];
        $second = $dispatched[$otherCustomer->getId()];
        self::assertSame($instance->getInstallPath(), $first['install_path']);
        self::assertSame($otherInstance->getInstallPath(), $second['install_path']);
        self::assertSame($first['game_depot_cache'], $second['game_depot_cache']);
        self::assertNotEmpty($first['ports']);
        self::assertNotEmpty($second['ports']);
        self::assertSame([], array_intersect($first['ports'], $second['ports']));
    }

    public static function gameserverSlotTariffs(): iterable
    {
        yield 'legacy product' => [null, null, false, 16];
        yield 'standard tariff' => [48, null, false, 48];
        yield 'variant inherits standard tariff' => [48, null, true, 48];
        yield 'variant overrides standard tariff' => [48, 64, true, 64];
    }

    #[DataProvider('gameserverSlotTariffs')]
    public function testGameserverBookingSetsTheSlotLimitAndInitialInstallValues(?int $productSlots, ?int $variantSlots, bool $useVariant, int $expected): void
    {
        if (null !== $productSlots) {
            $this->product->configureKind(ShopProductKind::Gameserver, ['game_slots' => $productSlots]);
        }
        $this->product->getTemplate()->setStartParams('./server +maxplayers {{MAXPLAYERS}}');
        $input = ['slots' => '1024']; // The customer cannot override the tariff.
        if ($useVariant) {
            $variant = new \App\Module\Core\Domain\Entity\ShopProductVariant($this->product, 'GAME-SLOTS', 'Extended', 43200, 1, 2, 20, true);
            $variant->setSlots($variantSlots);
            $this->em->persist($variant);
            $this->em->flush();
            $input['variant_id'] = (string) $variant->getId();
        }
        $contract = $this->order(extra: $input);
        $instance = $contract->getOrder()->getInstance();
        self::assertSame($expected, $contract->getConfiguration()['game_slots']);
        self::assertSame($expected, $instance->getMaxSlots());
        self::assertSame($expected, $instance->getCurrentSlots());
        self::assertFalse($instance->isLockSlots());

        $this->product->configureKind(ShopProductKind::Gameserver, ['game_slots' => 96]);
        $this->em->flush();
        $this->service->run(new \DateTimeImmutable(), Request::create('/shop'));
        $job = $this->em->find(Job::class, $contract->getJobId());
        self::assertNotNull($job);
        self::assertSame((string) $expected, array_column($job->getPayload()['env_vars'], 'value', 'key')['MAXPLAYERS']);
        self::assertSame($expected, $instance->getMaxSlots());
    }

    public function testOrderAndProvisioningDoNotRequireMerchantCredentialsOrUpfrontInvoice(): void
    {
        $nonce = bin2hex(random_bytes(16));
        $contract = $this->order(nonce: $nonce);
        self::assertSame($contract, $this->order(nonce: $nonce));
        self::assertSame(0, $this->em->getRepository(Invoice::class)->count([]));
        self::assertNull($contract->getStartedAt());
        $now = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->service->run($now, Request::create('/shop'));
        self::assertSame('provisioning', $contract->getStatus());
        self::assertSame(0, $contract->getChargedMinutes());
        self::assertSame(0, $contract->getPendingUnits());
    }

    public function testGameserverChoicesAreTakenFromTheOrderedProductAndKeptWithTheInstance(): void
    {
        $defaultId = $this->product->getGameTemplate()?->getId();
        self::assertNotNull($defaultId);
        $alternative = new Template('rental-alternative', 'Alternative', '', null, null, [], './server', [], [], [], [], 'true', 'true', [], [], [], [], ['linux']);
        $this->em->persist($alternative);
        $this->em->flush();
        $alternativeId = $alternative->getId();
        self::assertNotNull($alternativeId);

        $this->product->configureKind(ShopProductKind::Gameserver, ['game_template_ids' => (string) $alternativeId]);
        $this->em->flush();
        $contract = $this->order(extra: ['game_template_ids' => '999999', 'template_id' => (string) $alternativeId]);
        $instance = $contract->getOrder()->getInstance();
        self::assertNotNull($instance);
        $allowed = [$defaultId, $alternativeId];
        sort($allowed, SORT_NUMERIC);
        self::assertSame($defaultId, $contract->getConfiguration()['template_id']);
        self::assertSame(implode(',', $allowed), $contract->getConfiguration()['game_template_ids']);
        self::assertSame($allowed, $instance->getAllowedGameTemplateIds());

        $this->product->configureKind(ShopProductKind::Gameserver, []);
        $this->em->flush();
        $this->em->refresh($instance);
        self::assertSame($allowed, $instance->getAllowedGameTemplateIds());
        $fixed = $this->order();
        self::assertArrayNotHasKey('game_template_ids', $fixed->getConfiguration());
        self::assertSame([], $fixed->getOrder()->getInstance()?->getAllowedGameTemplateIds());
    }

    public function testCancellationBillsOnlyStartedMinutesAndIsIdempotent(): void
    {
        $contract = $this->order();
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->activate($contract, $start);
        $this->service->cancel($contract, $this->customer, Request::create('/shop'), $start->modify('+61 seconds'));
        self::assertSame(2, $contract->getChargedMinutes());
        self::assertSame($start->getTimestamp() + 61, $contract->getEndedAt()->getTimestamp());
        $invoice = $this->em->getRepository(Invoice::class)->findOneBy(['customer' => $this->customer]);
        self::assertSame(2, $invoice->getAmountTotalCents());
        self::assertSame(InvoiceStatus::Open, $invoice->getStatus());
        $this->service->cancel($contract, $this->customer, Request::create('/shop'), $start->modify('+1 day'));
        self::assertSame(1, $this->em->getRepository(Invoice::class)->count([]));
        self::assertSame(2, $contract->getChargedMinutes());
    }

    public function testWalletUsesActualMinutesAndCreatesPaidUsageInvoiceOnce(): void
    {
        $account = $this->accounts->forCustomer($this->customer, 'EUR');
        $this->accounts->credit($account, $this->admin, 100, 'credit-test-001', 'Bank transfer');
        $contract = $this->order('wallet');
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->activate($contract, $start);
        $this->service->cancel($contract, $this->customer, Request::create('/shop'), $start->modify('+61 seconds'));
        self::assertSame(98, $account->getBalanceCents());
        $invoice = $this->em->getRepository(Invoice::class)->findOneBy(['customer' => $this->customer]);
        self::assertSame(InvoiceStatus::Paid, $invoice->getStatus());
        self::assertSame(2, $invoice->getAmountTotalCents());
        self::assertSame(1, $this->em->getRepository(RentalCredit::class)->count([]));
        self::assertCount(1, $invoice->getPayments());
    }

    public function testWalletStopsAtLastCoveredMinuteWithoutNegativeBalance(): void
    {
        $account = $this->accounts->forCustomer($this->customer, 'EUR');
        $this->accounts->credit($account, $this->admin, 1, 'credit-one-cent', 'Payment');
        $contract = $this->order('wallet');
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->activate($contract, $start);
        $this->service->run($start->modify('+10 minutes'), Request::create('/shop'));
        self::assertSame(1, $contract->getChargedMinutes());
        self::assertSame(0, $account->getBalanceUnits());
        self::assertSame($start->getTimestamp() + 60, $contract->getEndedAt()->getTimestamp());
        self::assertSame('stopping', $contract->getStatus());
    }

    public function testPendingCancellationReleasesWalletWithoutChargingForSetup(): void
    {
        $account = $this->accounts->forCustomer($this->customer, 'EUR');
        $this->accounts->credit($account, $this->admin, 100, 'credit-pending', 'Transfer');
        $contract = $this->order('wallet');
        self::assertLessThan($account->getBalanceUnits(), $account->getAvailableUnits());
        $this->service->cancel($contract, $this->customer, Request::create('/shop'));
        self::assertSame(100, $account->getBalanceCents());
        self::assertSame($account->getBalanceUnits(), $account->getAvailableUnits());
        self::assertSame(0, $contract->getChargedMinutes());
        self::assertSame(0, $this->em->getRepository(Invoice::class)->count([]));
    }

    public function testCreditLimitIncludesUnbilledUsageAndStopsFurtherCharging(): void
    {
        $account = $this->accounts->forCustomer($this->customer, 'EUR');
        $account->setCreditLimitCents(2);
        $this->em->flush();
        $contract = $this->order();
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->activate($contract, $start);
        $this->service->run($start->modify('+10 minutes'), Request::create('/shop'));
        self::assertSame(2, $contract->getChargedMinutes());
        self::assertSame($start->getTimestamp() + 120, $contract->getEndedAt()->getTimestamp());
    }

    public function testFractionalCentsAreCarriedAcrossContractsInsteadOfRoundingEachMinute(): void
    {
        $this->product->setPriceMonthlyCents(1000);
        $this->em->flush();
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $first = $this->order();
        $this->activate($first, $start);
        $this->service->cancel($first, $this->customer, Request::create('/shop'), $start->modify('+1 minute'));
        self::assertSame(0, $this->em->getRepository(Invoice::class)->count([]));
        $second = $this->order();
        $start = $start->modify('+1 hour');
        $this->activate($second, $start);
        $this->service->cancel($second, $this->customer, Request::create('/shop'), $start->modify('+43 minutes'));
        $invoice = $this->em->getRepository(Invoice::class)->findOneBy(['customer' => $this->customer]);
        self::assertSame(1, $invoice->getAmountTotalCents());
        self::assertSame(800, $second->getAccount()->getCarry('postpaid'));
    }

    public function testCustomerCannotCreditWalletAndDuplicateAdminCreditsAreIdempotent(): void
    {
        $account = $this->accounts->forCustomer($this->customer, 'EUR');
        $this->accounts->credit($account, $this->admin, 100, 'same-reference', 'Transfer');
        $this->accounts->credit($account, $this->admin, 100, 'same-reference', 'Transfer');
        self::assertSame(100, $account->getBalanceCents());
        $this->expectException(\InvalidArgumentException::class);
        $this->accounts->credit($account, $this->customer, 500, 'forged-reference', 'Forged');
    }

    public function testFixedDomainTermRequiresConfirmedRegistrationAndCancelsAtItsEnd(): void
    {
        $this->product->configureKind(ShopProductKind::Domain, ['term_months' => 12]);
        $this->product->setPriceMonthlyCents(100);
        $this->em->flush();
        $contract = $this->order(extra: ['hostname' => 'example-customer.test']);
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->service->run($start, Request::create('/shop'));
        self::assertSame(0, $this->em->getRepository(Invoice::class)->count([]));
        self::assertNull($contract->getStartedAt());
        $this->service->confirmDomain($contract, $this->admin, 'REG-123', Request::create('/shop'), $start);
        $this->service->confirmDomain($contract, $this->admin, 'REG-123', Request::create('/shop'), $start);
        self::assertSame(1200, $this->em->getRepository(Invoice::class)->findOneBy(['customer' => $this->customer])->getAmountTotalCents());
        self::assertSame(1, $this->em->getRepository(Invoice::class)->count([]));
        $this->service->cancel($contract, $this->customer, Request::create('/shop'), $start->modify('+1 day'));
        self::assertNull($contract->getEndedAt());
        $end = $contract->getTermEndsAt();
        $this->service->run($end->modify('+1 minute'), Request::create('/shop'));
        self::assertSame($end->getTimestamp(), $contract->getEndedAt()->getTimestamp());
        self::assertSame(1, $this->em->getRepository(Invoice::class)->count([]));
    }

    public function testUnknownCustomerCannotCancelSomeoneElsesContract(): void
    {
        $contract = $this->order();
        $other = new User('other-rental@example.test', UserType::Customer);
        $other->setPasswordHash('unused');
        $this->em->persist($other);
        $this->em->flush();
        $this->expectException(\DomainException::class);
        $this->service->cancel($contract, $other, Request::create('/shop'));
    }

    public function testPanelHostnameCannotBePurchasedAsAWebspace(): void
    {
        $site = $this->em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $site->setHost('panel.example.test');
        $this->product->configureKind(ShopProductKind::Webspace, ['php_version' => '8.4']);
        $this->em->flush();
        $this->expectException(\InvalidArgumentException::class);
        $this->quotes->build($this->product, ['hostname' => 'panel.example.test'], true);
    }

    public static function voiceKinds(): iterable
    {
        yield [ShopProductKind::Teamspeak3];
        yield [ShopProductKind::Teamspeak6];
    }

    #[DataProvider('voiceKinds')]
    public function testVoiceContractUsesExistingAgentProtocolAndRevokesAccessOnCancellation(ShopProductKind $kind): void
    {
        $node = $this->product->getNode();
        $crypto = self::getContainer()->get(\App\Module\Core\Application\SecretsCryptoInterface::class);
        $voice = ShopProductKind::Teamspeak3 === $kind ? new \App\Module\Core\Domain\Entity\Ts3Node('Rental voice', $node, 'https://agent.example.test', $crypto->encrypt('token'), 'https://vendor.example.test/ts.tar.gz', '/opt/teamspeak', 'voice', 'voice.service') : new \App\Module\Core\Domain\Entity\Ts6Node('Rental voice', $node, 'https://agent.example.test', $crypto->encrypt('token'), 'https://vendor.example.test/ts.tar.gz', '/opt/teamspeak6', 'voice6', 'voice6.service');
        $voice->setAdminPassword('fixture-password', $crypto);
        $this->em->persist($voice);
        $this->em->persist(new \App\Module\Core\Domain\Entity\ModuleSetting(ShopProductKind::Teamspeak3 === $kind ? 'ts' : 'ts6', '1.0', true));
        $this->em->flush();
        $this->em->persist(new \App\Module\Core\Domain\Entity\RentalCapacityPool($kind->value.':'.$voice->getId(), ['slots' => 10000, 'systems' => 1000]));
        $this->product->configureKind($kind, ['voice_node_id' => $voice->getId(), 'slots' => 32]);
        $variant = new \App\Module\Core\Domain\Entity\ShopProductVariant($this->product, 'VOICE-64', '64 Slots', 43200, 1, 2, 20);
        $variant->setSlots(64);
        $this->em->persist($variant);
        $this->em->flush();
        $contract = $this->order(extra: ['variant_id' => (string) $variant->getId()]);
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->service->run($start, Request::create('/shop'));
        $job = $this->em->find(\App\Module\AgentOrchestrator\Domain\Entity\AgentJob::class, $contract->getJobId());
        self::assertSame(64, $job->getPayload()['params']['slots']);
        self::assertSame(ShopProductKind::Teamspeak3 === $kind ? 'ts3.virtual.create' : 'ts6.virtual.create', $job->getType());
        $server = ShopProductKind::Teamspeak3 === $kind ? $this->em->find(\App\Module\Core\Domain\Entity\Ts3VirtualServer::class, (int) $contract->getResourceId()) : $this->em->find(\App\Module\Core\Domain\Entity\Ts6VirtualServer::class, (int) $contract->getResourceId());
        $server->setSid(123);
        $job->markFinished(\App\Module\AgentOrchestrator\Domain\Enum\AgentJobStatus::Success, $start);
        $this->em->flush();
        $this->service->run($start->modify('+1 minute'), Request::create('/shop'));
        self::assertSame('active', $contract->getStatus());
        $this->service->cancel($contract, $this->customer, Request::create('/shop'), $start->modify('+61 seconds'));
        self::assertNotNull($server->getArchivedAt());
        self::assertNotNull($contract->getStopJobId());
        self::assertSame(2, $contract->getChargedMinutes());
    }

    public static function kvmAddressModes(): iterable
    {
        yield 'legacy DHCP' => [false];
        yield 'static IP pool' => [true];
    }

    #[DataProvider('kvmAddressModes')]
    public function testKvmContractBindsTheNativeVmUuidAndRemovesCustomerAssignmentWhenCancelled(bool $static): void
    {
        $this->configureKvmProduct($static);
        $orderInput = ['hostname' => 'customer-vm', 'ssh_keys' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFixtureKey'];
        $contract = $this->order(extra: $orderInput + ['address_mode' => $static ? 'dhcp' : 'pool']);
        $this->product->configureKind(ShopProductKind::Kvm, array_replace($this->product->getProvisioningOptions(), ['address_mode' => $static ? 'dhcp' : 'pool']));
        $this->em->flush();
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->service->run($start, Request::create('/shop'));
        $job = $this->em->find(AgentJob::class, $contract->getJobId());
        self::assertNotNull($job);
        self::assertSame($contract->getResourceId(), $job->getPayload()['operation_id']);
        self::assertSame(2048, $job->getPayload()['memory_mib']);
        self::assertSame($static ? 'pool' : null, $job->getPayload()['address_mode'] ?? null);
        $job->markFinished(AgentJobStatus::Success, $start);
        $this->em->flush();
        $this->service->run($start->modify('+1 minute'), Request::create('/shop'));
        self::assertSame('active', $contract->getStatus());
        $this->service->cancel($contract, $this->customer, Request::create('/shop'), $start->modify('+61 seconds'));
        self::assertSame(0, $this->em->getRepository(\App\Module\Nodes\Domain\Entity\KvmGuestAssignment::class)->count(['customer' => $this->customer]));
        self::assertNotNull($contract->getStopJobId());
    }

    public function testKvmShopRejectsCheckoutWithoutAnAddressPoolForTheSelectedNetwork(): void
    {
        $this->configureKvmProduct(true, 'other-network');
        $availability = self::getContainer()->get(RentalCapacity::class)->inspect($this->product);
        self::assertFalse($availability['orderable']);
        self::assertSame('address_pool_missing', $availability['state']);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('keinen IP-Pool gemeldet');
        $this->order(extra: ['hostname' => 'customer-vm', 'ssh_keys' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFixtureKey']);
    }

    public function testKvmPoolRejectionBeforeCreationReleasesReservedCapacityWithoutBillingOrDeletion(): void
    {
        $this->configureKvmProduct(true);
        $contract = $this->order(extra: ['hostname' => 'customer-vm', 'ssh_keys' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFixtureKey']);
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->service->run($start, Request::create('/shop'));
        $job = $this->em->find(AgentJob::class, $contract->getJobId());
        self::assertNotNull($job);
        $job->setResultPayload(['address_pool_rejected' => true]);
        $job->markFinished(AgentJobStatus::Failed, $start);
        $this->em->flush();
        $this->service->run($start->modify('+1 minute'), Request::create('/shop'));
        self::assertSame('ended', $contract->getStatus());
        self::assertSame(0, $contract->getChargedMinutes());
        self::assertNull($contract->getStopJobId());
        self::assertNotNull($contract->getPurgedAt());
        self::assertNotNull($contract->getBackupsPurgedAt());
        self::assertSame(0, $this->em->getRepository(\App\Module\Nodes\Domain\Entity\KvmGuestAssignment::class)->count(['customer' => $this->customer]));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM rental_capacity_leases WHERE released_at IS NULL'));
    }

    private function configureKvmProduct(bool $static, string $poolNetwork = 'default'): void
    {
        $node = $this->product->getNode();
        $node->setMetadata(['kvm_managed' => ['version' => 1, 'supported' => true, 'address_pool_version' => 1]]);
        $options = ['kvm_template' => 'ubuntu--26.04-v1', 'network' => 'default', 'network_type' => 'network'];
        if ($static) {
            $options['address_mode'] = 'pool';
            $job = new AgentJob(Uuid::v4()->toRfc4122(), $node, 'kvm.managed', ['action' => 'inspect']);
            $job->setResultPayload(['inventory' => ['address_pools' => [['network_type' => 'network', 'network' => $poolNetwork, 'family' => 4]]]]);
            $job->markFinished(AgentJobStatus::Success);
            $this->em->persist($job);
        }
        $this->product->configureKind(ShopProductKind::Kvm, $options);
        $this->em->flush();
    }

    public static function proxmoxRentalOutcomes(): iterable
    {
        yield 'successful rental and retirement' => ['retire'];
        yield 'cancel before dispatch' => ['cancel'];
        yield 'mismatched template resources' => ['mismatch'];
        yield 'VM identity changed before retirement' => ['foreign'];
        yield 'provider loses deletion response' => ['lost-delete'];
        yield 'larger plan with synchronous disk growth' => ['resize-sync'];
        yield 'larger plan waits for asynchronous disk growth' => ['resize-async'];
        yield 'larger plan recovers a lost resize response' => ['resize-lost'];
        yield 'profile change must be confirmed before power-on' => ['unconfirmed-profile'];
        yield 'old SSH key must not survive deployment' => ['unconfirmed-key'];
        yield 'network settings must be confirmed before power-on' => ['unconfirmed-network'];
        yield 'SSH configuration changed during first boot' => ['changed-key'];
        yield 'smaller disk plan is rejected during checkout' => ['undersized'];
        yield 'accepted clone with lost response' => ['clone-lost'];
        yield 'VM ID taken by another guest during lost clone' => ['clone-foreign'];
        yield 'cancel while recovering a lost clone response' => ['clone-cancel'];
        yield 'cancel while password confirmation is pending' => ['password-cancel'];
    }

    #[DataProvider('proxmoxRentalOutcomes')]
    public function testProxmoxContractUsesTheCommittedInstallationAndConfirmsRetirement(string $outcome): void
    {
        $container = self::getContainer();
        $fixture = $this->proxmoxFixture;
        $cluster = new \App\Module\Nodes\Domain\Entity\ProxmoxCluster('Rental PVE', new \App\Module\Nodes\Domain\Proxmox\ProxmoxConnection('https://pve.example.test:8006', 'panel@pve!test', 'synthetic'), $container->get(\App\Module\Core\Application\SecretsCrypto::class));
        $this->em->persist($cluster);
        $this->em->flush();
        $pools = $container->get(\App\Module\Nodes\Application\Proxmox\ProxmoxIpPools::class);
        $pools->save($cluster, 'pve-a', new \App\Module\Nodes\Domain\Proxmox\ProxmoxIpRange(4, '192.0.2.10', '192.0.2.11', 24, '192.0.2.1'), 'vmbr0', null, true);
        $this->em->persist(new \App\Module\Core\Domain\Entity\RentalCapacityPool('proxmox:'.$cluster->getId().':pve-a', ['cpu' => 8, 'ram_mib' => 8192, 'disk_mib' => 40960, 'systems' => 2]));
        $this->product->configureKind(ShopProductKind::Proxmox, ['proxmox_cluster_id' => $cluster->getId(), 'proxmox_node' => 'pve-a', 'proxmox_template_id' => 900, 'address_mode' => 'pool']);
        $this->em->flush();

        $fixture->configs[900] = ['template' => 1, 'cores' => 1, 'memory' => 2048, 'scsi0' => 'local-lvm:vm-900-disk-0,size=20G',
            'ide2' => 'local-lvm:vm-900-cloudinit,media=cdrom', 'net0' => 'virtio=52:54:00:12:34:56,bridge=vmbr0'];
        $key = \phpseclib3\Crypt\EC::createKey('Ed25519')->getPublicKey()->toString('OpenSSH');
        $request = Request::create('/shop');
        $now = new \DateTimeImmutable();
        if ('undersized' === $outcome) {
            $this->product->setDiskLimit(19);
            $this->em->flush();
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('Vorlage passt nicht zum Tarif');
            $this->order(extra: ['hostname' => 'customer-pve', 'ssh_keys' => $key]);

            return;
        }
        $variantId = 0;
        $largerPlan = str_starts_with($outcome, 'resize-');
        if ($largerPlan) {
            $variant = new \App\Module\Core\Domain\Entity\ShopProductVariant($this->product, 'PVE-PLUS', 'Plus', 43200, 4, 4, 30, true);
            $this->em->persist($variant);
            $this->em->flush();
            $variantId = $variant->getId();
            $fixture->configs[900]['sockets'] = 2;
            $fixture->configs[900]['vcpus'] = 1;
            $fixture->configs[900]['cpulimit'] = 1;
            $fixture->configs[900]['balloon'] = 1024;
        }
        $contract = $this->order(extra: ['hostname' => 'customer-pve', 'ssh_keys' => $key, 'proxmox_template_id' => '101', 'variant_id' => (string) $variantId]);
        $this->service->run($now, $request);
        $installation = $this->em->find(\App\Module\Nodes\Domain\Entity\ProxmoxTask::class, (int) $contract->getJobId());
        self::assertSame('queued', $installation?->getState());
        self::assertSame([], $fixture->writes());
        self::assertCount(1, $pools->leases($installation));
        self::assertSame(900, $installation->getVmId());
        $vmId = $installation->getTargetVmId();
        $sync = $container->get(\App\Module\Nodes\Application\Proxmox\ProxmoxTaskSynchronizer::class);
        $this->em->getConnection()->transactional(static fn (): array => $sync->run(25));
        self::assertSame([], $fixture->writes());
        if ('cancel' === $outcome) {
            $this->service->cancel($contract, $this->customer, $request, $now);
            $sync->run(25);
            self::assertSame([], $fixture->writes());
            self::assertSame('ended', $contract->getStatus());
            self::assertSame([], $pools->leases($installation));
            self::assertSame(0, $contract->getChargedMinutes());

            return;
        }
        if ('mismatch' === $outcome) {
            $fixture->configs[900]['scsi0'] = 'local-lvm:vm-900-disk-0,size=21G';
            $sync->run(25);
            $this->service->run($now->modify('+1 minute'), $request);
            self::assertSame([], $fixture->writes());
            self::assertSame('ended', $contract->getStatus());
            self::assertSame([], $pools->leases($installation));

            return;
        }
        $lostClone = str_starts_with($outcome, 'clone-');
        if ($lostClone) {
            $fixture->lostWritePath = '/nodes/pve-a/qemu/900/clone';
        }
        $sync->run(25);
        self::assertSame('/nodes/pve-a/qemu/900/clone', $fixture->writes()[0]['path']);
        if ($lostClone) {
            self::assertSame('submitting', $installation->getState());
            self::assertNull($installation->getUpid());
            $sync->run(25);
            self::assertSame('submitting', $installation->getState());
            self::assertCount(1, $fixture->writes());
        }
        $fixture->complete = true;
        $fixture->guests[] = ['vmid' => $vmId, 'type' => 'qemu', 'node' => 'pve-a', 'status' => 'stopped'];
        $fixture->configs[$vmId] = ['description' => $fixture->writes()[0]['body']['description'], 'template' => 0] + $fixture->configs[900];
        if ($lostClone) {
            $description = $fixture->configs[$vmId]['description'];
            $fixture->configs[$vmId]['description'] = 'Another VM';
            $fixture->configs[$vmId]['lock'] = 'clone';
            $sync->run(25);
            self::assertSame('submitting', $installation->getState());
            self::assertCount(1, $fixture->writes());
            unset($fixture->configs[$vmId]['lock']);
            if ('clone-foreign' === $outcome) {
                $sync->run(25);
                $this->service->run($now->modify('+1 minute'), $request);
                self::assertSame('identity_mismatch', $installation->getResult());
                self::assertSame('uncertain', $installation->getState());
                self::assertNull($contract->getStartedAt());
                self::assertCount(1, $pools->leases($installation));
                self::assertCount(1, $fixture->writes());

                return;
            }
            $fixture->configs[$vmId]['description'] = $description;
            $fixture->auditPermission = false;
            $sync->run(25);
            self::assertCount(1, $fixture->writes());
            $fixture->auditPermission = true;
            $fixture->propagatePermissions = false;
            $fixture->activeJobs = [['id' => '900', 'type' => 'qmclone']];
            if ('clone-cancel' === $outcome) {
                $this->service->cancel($contract, $this->customer, $request, $now->modify('+1 minute'));
            }
            $sync->run(25);
            self::assertSame('submitting', $installation->getState());
            self::assertCount(1, $fixture->writes(), 'The source worker can remain active after the target unlocks.');
            $fixture->activeJobs = [];
            if ('clone-cancel' === $outcome) {
                $sync->run(25);
                self::assertSame('cancelled', $installation->getResult());
                self::assertNull($contract->getStartedAt());
                self::assertSame(0, $contract->getChargedMinutes());
                self::assertCount(1, $pools->leases($installation));
                self::assertCount(1, $fixture->writes());

                return;
            }
        }
        if (str_starts_with($outcome, 'unconfirmed-')) {
            // The provider acknowledged the update, but its current config is still different.
            [$field, $value] = match ($outcome) {
                'unconfirmed-key' => ['sshkeys', rawurlencode(\phpseclib3\Crypt\EC::createKey('Ed25519')->getPublicKey()->toString('OpenSSH'))],
                'unconfirmed-network' => ['ipconfig0', 'ip=dhcp'],
                default => ['memory', 1024],
            };
            $fixture->configs[$vmId][$field] = $value;
            $fixture->ignoredConfigFields = [$field];
            $sync->run(25);
            $this->service->run($now->modify('+1 minute'), $request);
            self::assertCount(2, $fixture->writes());
            self::assertSame('/nodes/pve-a/qemu/'.$vmId.'/config', $fixture->writes()[1]['path']);
            self::assertSame('uncertain', $installation->getState());
            self::assertSame('unconfirmed-profile' === $outcome ? 'rental_resources_unconfirmed' : 'rental_cloud_init_unconfirmed', $installation->getResult());
            self::assertNull($contract->getStartedAt());
            self::assertSame(0, $contract->getChargedMinutes());
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('pve.error.review_rental_installation');
            $container->get(\App\Module\Nodes\Application\Proxmox\ProxmoxManager::class)->reviewTask($installation, $this->admin, true, 'VM und Auftragsliste geprüft.');

            return;
        }
        $configWrite = 1;
        if ($largerPlan) {
            $fixture->asynchronousResize = 'resize-async' === $outcome;
            if ('resize-lost' === $outcome) {
                $fixture->lostWritePath = '/nodes/pve-a/qemu/'.$vmId.'/resize';
            }
            $sync->run(25);
            self::assertCount(2, $fixture->writes());
            self::assertSame('/nodes/pve-a/qemu/'.$vmId.'/resize', $fixture->writes()[1]['path']);
            self::assertSame(['disk' => 'scsi0', 'size' => '30G', 'digest' => 'fixture-digest'], $fixture->writes()[1]['body']);
            if ('resize-sync' !== $outcome) {
                $sync->run(25);
                self::assertCount(2, $fixture->writes(), 'Polling before the size is visible must not resize again or start the VM.');
                $fixture->configs[$vmId]['scsi0'] = 'local-lvm:vm-'.$vmId.'-disk-0,size=30G';
            }
            if ('resize-lost' === $outcome) {
                $fixture->activeJobs = [['id' => (string) $vmId, 'type' => 'qmresize']];
                $sync->run(25);
                self::assertCount(2, $fixture->writes(), 'A lost request may still have an active storage job.');
                $fixture->activeJobs = [];
            }
            $configWrite = 2;
        }
        $sync->run(25);
        self::assertSame('ip=192.0.2.10/24,gw=192.0.2.1', $fixture->writes()[$configWrite]['body']['ipconfig0']);
        self::assertSame($largerPlan ? '4096' : '2048', $fixture->writes()[$configWrite]['body']['memory']);
        self::assertSame($largerPlan ? '4' : '1', $fixture->writes()[$configWrite]['body']['cores']);
        foreach (['sockets' => '1', 'balloon' => '0', 'cpulimit' => '0'] as $key => $expected) {
            self::assertSame($expected, $fixture->writes()[$configWrite]['body'][$key]);
        }
        self::assertSame('/nodes/pve-a/qemu/'.$vmId.'/status/start', $fixture->writes()[$configWrite + 1]['path']);
        $fixture->guests[3]['status'] = 'running';
        $sync->run(25);
        $this->service->run($now->modify('+1 minute'), $request);
        self::assertSame('provisioning', $contract->getStatus());
        self::assertNull($contract->getStartedAt());
        $fixture->cloudInitFinished = true;
        // The provider may return the same network properties in a different order.
        $fixture->configs[$vmId]['ipconfig0'] = 'gw=192.0.2.1,ip=192.0.2.10/24';
        if ('changed-key' === $outcome) {
            $fixture->configs[$vmId]['sshkeys'] = '';
        }
        if ('password-cancel' === $outcome) {
            $fixture->rootPasswordPermission = true;
            $fixture->loseResponseAfterWrite = '/nodes/pve-a/qemu/'.$vmId.'/agent/set-user-password';
        }
        $sync->run(25);
        $this->service->run($now->modify('+2 minutes'), $request);
        if ('password-cancel' === $outcome) {
            $assignments = $this->em->getRepository(\App\Module\Nodes\Domain\Entity\ProxmoxGuestAssignment::class);
            self::assertSame('submitting', $installation->getState());
            self::assertSame('setting_password', $installation->getInstallation()['phase']);
            self::assertSame('provisioning', $contract->getStatus());
            self::assertNull($contract->getStartedAt());
            self::assertSame(0, $assignments->count(['customer' => $this->customer]));
            $writes = count($fixture->writes());
            $this->service->cancel($contract, $this->customer, $request, $now->modify('+3 minutes'));
            $sync->run(25);
            self::assertSame('cancelled', $installation->getResult());
            self::assertArrayNotHasKey('root_password_setup', $installation->getInstallation());
            self::assertCount($writes, $fixture->writes());
            self::assertSame(0, $contract->getChargedMinutes());

            return;
        }
        if ('changed-key' === $outcome) {
            self::assertSame('rental_cloud_init_unconfirmed', $installation->getResult());
            self::assertSame('uncertain', $installation->getState());
            self::assertNull($contract->getStartedAt());
            self::assertSame(0, $contract->getChargedMinutes());

            return;
        }
        self::assertSame('active', $contract->getStatus());
        $assignments = $this->em->getRepository(\App\Module\Nodes\Domain\Entity\ProxmoxGuestAssignment::class);
        self::assertSame(1, $assignments->count(['customer' => $this->customer]));

        $this->service->cancel($contract, $this->customer, $request, $now->modify('+3 minutes'));
        self::assertSame(0, $assignments->count(['customer' => $this->customer]));
        $sync->run(25);
        self::assertSame('/nodes/pve-a/qemu/'.$vmId.'/status/stop', array_slice($fixture->writes(), -1)[0]['path']);
        $fixture->guests[3]['status'] = 'stopped';
        $sync->run(25);
        $this->service->run($now->modify('+4 minutes'), $request);
        self::assertSame('ended', $contract->getStatus());
        self::assertCount(1, $pools->leases($installation));

        $container->get(\App\Module\Core\Application\Contracts\RentalSettings::class)->save(['cleanup_enabled' => true]);
        $cleanup = $container->get(\App\Module\Core\Application\Contracts\RentalCleanup::class);
        $cleanup->run($now->modify('+100 days'));
        self::assertSame([], $contract->getCleanupJobs());
        $cleanup->run($now->modify('+108 days'));
        self::assertCount(1, $contract->getCleanupJobs());
        if ('foreign' === $outcome) {
            $fixture->configs[$vmId]['description'] = 'Different VM';
        }
        if ('lost-delete' === $outcome) {
            $fixture->lostWritePath = '/nodes/pve-a/qemu/'.$vmId;
        }
        $writes = count($fixture->writes());
        $sync->run(25);
        if ('foreign' === $outcome) {
            self::assertCount($writes, $fixture->writes());
            self::assertCount(1, $pools->leases($installation));

            return;
        }
        self::assertSame('DELETE', array_slice($fixture->writes(), -1)[0]['method']);
        self::assertCount(1, $pools->leases($installation));
        unset($fixture->guests[3]);
        $fixture->auditPermission = false;
        $sync->run(25);
        self::assertCount(1, $pools->leases($installation));
        $fixture->auditPermission = true;
        $fixture->propagatePermissions = false;
        $sync->run(25);
        self::assertCount($writes + 1, $fixture->writes());
        $cleanup->run($now->modify('+109 days'));
        self::assertNotNull($contract->getPurgedAt());
        self::assertSame([], $pools->leases($installation));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM rental_capacity_leases WHERE released_at IS NULL'));
    }

    public function testHostingWaitsForBothPoolAndVhostBeforeBillingAndRetainsFilesOnCancellation(): void
    {
        $this->product->configureKind(ShopProductKind::Webspace, ['php_version' => '8.4']);
        $this->em->flush();
        $contract = $this->order(extra: ['hostname' => 'hosting-customer.test']);
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->service->run($start, Request::create('/shop'));
        $job = $this->em->find(Job::class, $contract->getJobId());
        $job->transitionTo(JobStatus::Running);
        $job->transitionTo(JobStatus::Succeeded);
        (new \ReflectionProperty($job, 'updatedAt'))->setValue($job, $start);
        $this->em->flush();
        $this->service->run($start->modify('+1 minute'), Request::create('/shop'));
        self::assertNull($contract->getStartedAt());
        self::assertCount(1, $contract->getAuxiliaryJobs());
        $vhost = $this->em->find(Job::class, $contract->getAuxiliaryJobs()[0]);
        $vhost->transitionTo(JobStatus::Running);
        $vhost->transitionTo(JobStatus::Succeeded);
        (new \ReflectionProperty($vhost, 'updatedAt'))->setValue($vhost, $start->modify('+75 seconds'));
        $this->em->flush();
        $this->service->run($start->modify('+2 minutes'), Request::create('/shop'));
        self::assertSame($start->getTimestamp() + 75, $contract->getStartedAt()->getTimestamp());
        $this->service->cancel($contract, $this->customer, Request::create('/shop'), $start->modify('+3 minutes'));
        $web = $this->em->find(\App\Module\Core\Domain\Entity\Webspace::class, (int) $contract->getResourceId());
        self::assertSame('suspended', $web->getStatus());
        self::assertNull($web->getDeletedAt());
        foreach ($contract->getStopJobs() as $id) {
            $stop = $this->em->find(Job::class, $id);
            self::assertSame('remove', $stop->getPayload()['action']);
            self::assertSame('webspace.domain.apply', $stop->getType());
        }
    }

    public function testCancellationDuringInstallationDoesNotGetUndoneByLateProvisioningSuccess(): void
    {
        $contract = $this->order();
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->service->run($start, Request::create('/shop'));
        $this->service->cancel($contract, $this->customer, Request::create('/shop'), $start->modify('+10 seconds'));
        self::assertNull($contract->getStopJobId());
        $job = $this->em->find(Job::class, $contract->getJobId());
        $job->transitionTo(JobStatus::Running);
        $job->transitionTo(JobStatus::Succeeded);
        $this->em->flush();
        $this->service->run($start->modify('+1 minute'), Request::create('/shop'));
        self::assertNotNull($contract->getStopJobId());
        self::assertNull($contract->getStartedAt());
        self::assertSame(0, $contract->getChargedMinutes());
        self::assertSame(0, $this->em->getRepository(Invoice::class)->count([]));
    }

    public function testExistingMutationEndpointsAndSchedulesCannotReactivateEndedRentalResources(): void
    {
        $contract = $this->order();
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->activate($contract, $start);
        $schedule = new \App\Module\Core\Domain\Entity\InstanceSchedule($contract->getOrder()->getInstance(), $this->customer, \App\Module\Core\Domain\Enum\InstanceScheduleAction::Start, '* * * * *', 'UTC', true);
        $definition = new \App\Module\Core\Domain\Entity\BackupDefinition($this->customer, \App\Module\Core\Domain\Enum\BackupTargetType::Game, (string) $contract->getOrder()->getInstance()->getId(), 'Rental backup');
        $backupSchedule = new \App\Module\Core\Domain\Entity\BackupSchedule($definition, '* * * * *', 7, 7, true);
        $definition->setSchedule($backupSchedule);
        foreach ([$schedule, $definition, $backupSchedule] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->service->cancel($contract, $this->customer, Request::create('/shop'), $start->modify('+61 seconds'));
        self::assertFalse($schedule->isEnabled());
        self::assertFalse($backupSchedule->isEnabled());
        $controller = (new \ReflectionClass(\App\Module\Gameserver\UI\Controller\Customer\CustomerInstanceController::class))->newInstanceWithoutConstructor();
        $request = Request::create('/instances/'.$contract->getOrder()->getInstance()->getId().'/install', 'POST');
        $request->attributes->set('current_user', $this->customer);
        $event = new \Symfony\Component\HttpKernel\Event\ControllerEvent(self::$kernel, [$controller, 'install'], $request, \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST);
        self::getContainer()->get(\App\Module\Core\EventSubscriber\RentalResourceAccessSubscriber::class)->check($event);
        $response = ($event->getController())();
        self::assertSame(403, $response->getStatusCode());
    }

    public function testMonthlyInvoiceDoesNotBillTheSameStartedMinuteTwice(): void
    {
        $contract = $this->order();
        $start = new \DateTimeImmutable('2026-12-31 23:58:30');
        $this->activate($contract, $start);
        $midnight = new \DateTimeImmutable('2027-01-01 00:00:00');
        $this->service->run($midnight, Request::create('/shop'));
        self::assertSame(2, $this->em->getRepository(Invoice::class)->findOneBy(['customer' => $this->customer])->getAmountTotalCents());
        $this->service->run($midnight->modify('+1 second'), Request::create('/shop'));
        self::assertSame(1, $this->em->getRepository(Invoice::class)->count([]));
        $this->service->cancel($contract, $this->customer, Request::create('/shop'), $midnight->modify('+61 seconds'));
        $invoices = $this->em->getRepository(Invoice::class)->findBy(['customer' => $this->customer]);
        self::assertSame(3, array_sum(array_map(static fn (Invoice $i) => $i->getAmountTotalCents(), $invoices)));
    }

    public function testTariffCountsStartedMinutesWithoutFloatingPointMoney(): void
    {
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        self::assertSame(0, MinuteTariff::minutes($start, $start));
        self::assertSame(1, MinuteTariff::minutes($start, $start->modify('+1 second')));
        self::assertSame(1, MinuteTariff::minutes($start, $start->modify('+60 seconds')));
        self::assertSame(2, MinuteTariff::minutes($start, $start->modify('+61 seconds')));
    }

    public function testJavaContractInstallKeepsNativeMemoryReserveInItsJob(): void
    {
        $this->product->getGameTemplate()->setInstallResolver(['type' => 'minecraft_vanilla']);
        $this->product->getNode()->recordHeartbeat(['os' => 'linux'], 'new-agent', '127.0.0.1', [], ['os' => 'linux', 'minecraft_managed_install' => true, 'instance_runtime_limits' => true]);
        $entry = new \App\Module\Core\Domain\Entity\MinecraftVersionCatalog('vanilla', '1.21.11', null, 'https://example.test/server.jar');
        $entry->setJavaVersion('21');
        $entry->setMetadata(['release_type' => 'release']);
        $this->em->persist($entry);
        $this->em->flush();
        $contract = $this->order();
        $this->service->run(new \DateTimeImmutable(), Request::create('/shop'));
        $job = $this->em->find(Job::class, $contract->getJobId());
        self::assertNotNull($job, $contract->getStatus());
        self::assertSame('2560', $job->getPayload()['ram_limit']);
        self::assertSame(2048, $contract->getOrder()->getInstance()->getRamLimit());
        self::assertSame('2048M', array_column($job->getPayload()['env_vars'], 'value', 'key')['JAVA_XMX']);
    }

    public function testJavaCapacityIncludesNativeReserveWithoutReducingPurchasedRam(): void
    {
        $this->product->getGameTemplate()->setInstallResolver(['type' => 'minecraft_vanilla']);
        $this->product->setRamLimit(4);
        $pool = $this->em->find(\App\Module\Core\Domain\Entity\RentalCapacityPool::class, 'agent:'.$this->product->getNode()->getId());
        $pool->configure(['cpu' => 2, 'ram_mib' => 5120, 'disk_mib' => 40960, 'systems' => 2], true);
        $this->em->flush();
        $quote = $this->quotes->build($this->product, ['billing_mode' => 'postpaid'], true);
        self::assertSame(4096, $quote['ram_mib']);
        self::assertSame(5120, $quote['runtime_ram_mib']);
        self::assertSame(43200, $quote['monthly_cents']);
        $contract = $this->order();
        self::assertSame(4096, $contract->getOrder()->getInstance()->getRamLimit());
        $capacity = self::getContainer()->get(\App\Module\Core\Application\Contracts\RentalCapacity::class);
        self::assertSame(0, $capacity->available($pool)['ram_mib']);
        // Historical leases did not include a native reserve. Account for it
        // without rewriting existing tariffs or reservations.
        $this->em->getConnection()->executeStatement('UPDATE rental_capacity_leases SET ram_mib=4096 WHERE contract_id=?', [$contract->getId()]);
        self::assertSame(0, $capacity->available($pool)['ram_mib']);
    }

    public function testFlexibleGameserverReservesTheLargestCompatibleRuntimeMemoryBudget(): void
    {
        $javaGame = new Template('rental-java-alternative', 'Java Alternative', '', null, null, [], './server', [], [], [], [], 'true', 'true', [], [], supportedOs: ['linux']);
        $javaGame->setInstallResolver(['type' => 'minecraft_vanilla']);
        $this->em->persist($javaGame);
        $this->em->flush();
        $this->product->configureKind(ShopProductKind::Gameserver, ['game_template_ids' => (string) $javaGame->getId()]);
        $this->product->setRamLimit(4);
        $pool = $this->em->find(\App\Module\Core\Domain\Entity\RentalCapacityPool::class, 'agent:'.$this->product->getNode()->getId());
        $pool->configure(['cpu' => 2, 'ram_mib' => 5120, 'disk_mib' => 40960, 'systems' => 2], true);
        $this->em->flush();

        $capacity = self::getContainer()->get(RentalCapacity::class);
        self::assertSame(5120, $capacity->inspect($this->product)['required']['ram_mib']);
        $quote = $this->quotes->build($this->product, ['billing_mode' => 'postpaid'], true);
        self::assertSame(4096, $quote['ram_mib']);
        self::assertSame(5120, $quote['runtime_ram_mib']);
        $selectedQuote = $this->quotes->build($this->product, ['game_template_id' => (string) $javaGame->getId()], true);
        self::assertSame($javaGame->getId(), $selectedQuote['template_id']);
        self::assertSame($quote['runtime_ram_mib'], $selectedQuote['runtime_ram_mib']);

        $contract = $this->order();
        self::assertSame($this->product->getGameTemplate(), $contract->getOrder()->getInstance()?->getTemplate());
        self::assertSame(4096, $contract->getOrder()->getInstance()?->getRamLimit());
        self::assertSame(0, $capacity->available($pool)['ram_mib']);
    }

    public function testFlexibleGameserverCheckoutReservesTheLargestPortBlockBeforeInstall(): void
    {
        $agent = $this->createStub(AgentGameServerClientInterface::class);
        $agent->method('checkFreePortsForNode')->willReturnCallback(static fn (Agent $node, array $checks): array => array_map(static fn (array $check): array => $check + ['free' => true], $checks));
        self::getContainer()->set(NodePortAvailability::class, new NodePortAvailability($agent));

        $this->setFlexibleShopProductPorts(27010);
        $pool = $this->em->find(\App\Module\Core\Domain\Entity\RentalCapacityPool::class, 'agent:'.$this->product->getNode()->getId());
        $pool->configure(['cpu' => 2, 'ram_mib' => 4096, 'disk_mib' => 40960, 'ports' => 4, 'systems' => 2], true);
        $this->em->flush();

        $capacity = self::getContainer()->get(RentalCapacity::class);
        self::assertSame(3, $capacity->inspect($this->product)['required']['ports']);
        $contract = $this->order();
        self::assertSame(3, $contract->getConfiguration()['port_count']);
        $instance = $contract->getOrder()->getInstance();
        self::assertNotNull($instance);
        $block = $this->em->getRepository(PortBlock::class)->findByInstance($instance);
        self::assertSame([27000, 27001, 27002], $block?->getPorts());
        self::assertSame(27000, $instance->getAssignedPort());
        self::assertSame(1, $capacity->available($pool)['ports']);

        $this->service->run(new \DateTimeImmutable(), Request::create('/shop'));
        $job = $this->em->find(Job::class, $contract->getJobId());
        self::assertSame([27000], $job?->getPayload()['ports'] ?? null);
        self::assertSame([['role' => 'game', 'protocol' => 'udp', 'port' => 27000]], $job?->getPayload()['port_reservations'] ?? null);

        // A manually expanded legacy block counts against capacity as well.
        $this->em->getConnection()->executeStatement('UPDATE rental_capacity_leases SET ports=1 WHERE contract_id=?', [$contract->getId()]);
        self::assertSame(1, $capacity->available($pool)['ports']);
        $this->em->wrapInTransaction(function () use ($capacity, $instance): void {
            $capacity->assertAdditionalGameserverPorts($instance, 4);
            $this->expectExceptionMessage('Die freigegebene Verkaufskapazität reicht für den größeren Portblock nicht aus.');
            $capacity->assertAdditionalGameserverPorts($instance, 5);
        });
    }

    public function testUnavailableFlexibleGameserverBlockRollsBackCheckout(): void
    {
        $this->setFlexibleShopProductPorts(27001);

        try {
            $this->order();
            self::fail('The order was accepted without the required three-port block.');
        } catch (\DomainException $exception) {
            self::assertSame('customer_game_switch_ports_unavailable', $exception->getPrevious()?->getMessage());
            self::assertStringNotContainsString('customer_game_switch_', $exception->getMessage());
        }

        $connection = $this->em->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM shop_contracts'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM rental_capacity_leases'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM port_blocks'));
    }

    public function testFlexibleGameserverUsesTheSelectedTemplateForInitialInstallation(): void
    {
        $agent = $this->createStub(AgentGameServerClientInterface::class);
        $agent->method('checkFreePortsForNode')->willReturnCallback(static fn (Agent $node, array $checks): array => array_map(static fn (array $check): array => $check + ['free' => true], $checks));
        self::getContainer()->set(NodePortAvailability::class, new NodePortAvailability($agent));

        $alternative = $this->setFlexibleShopProductPorts(27010);
        $alternative->setInstallCommand('echo selected-game-install');
        $alternative->setStartParams('./selected-server');
        $this->em->flush();
        $original = $this->product->getGameTemplate();
        self::assertNotNull($original);
        $defaultQuote = $this->quotes->build($this->product, [], true);
        self::assertSame($defaultQuote, $this->quotes->build($this->product, ['game_template_id' => (string) $original->getId()], true));

        $selection = ['game_template_id' => (string) $alternative->getId()];
        $selectedQuote = $this->quotes->build($this->product, $selection, true);
        self::assertSame($alternative->getId(), $selectedQuote['template_id']);
        self::assertSame($defaultQuote['game_template_ids'], $selectedQuote['game_template_ids']);
        self::assertSame(3, $selectedQuote['port_count']);
        self::assertNotSame(ContractQuote::digest($defaultQuote), ContractQuote::digest($selectedQuote));

        $contract = $this->order(extra: $selection);
        self::assertSame($alternative->getId(), $contract->getConfiguration()['template_id']);
        $instance = $contract->getOrder()->getInstance();
        self::assertNotNull($instance);
        self::assertSame($alternative, $instance->getTemplate());
        self::assertEqualsCanonicalizing([$original->getId(), $alternative->getId()], $instance->getAllowedGameTemplateIds());
        $block = $this->em->getRepository(PortBlock::class)->findByInstance($instance);
        self::assertSame([27000, 27001, 27002], $block?->getPorts());

        $this->product->configureKind(ShopProductKind::Gameserver, []);
        $this->em->flush();
        $this->service->run(new \DateTimeImmutable(), Request::create('/shop'));
        $job = $this->em->find(Job::class, $contract->getJobId());
        self::assertNotNull($job, $contract->getStatus());
        self::assertSame('echo selected-game-install', $job->getPayload()['install_command']);
        self::assertSame('./selected-server', $job->getPayload()['start_params']);
        self::assertSame([27000, 27001, 27002], $job->getPayload()['ports']);
    }

    public function testFlexibleGameserverRejectsUnlistedAndIncompatibleTemplates(): void
    {
        $alternative = $this->setFlexibleShopProductPorts(27010);
        $unlisted = new Template('not-sold', 'Unlisted', '', null, null, [], './server', [], [], [], [], 'true', 'true', [], [], supportedOs: ['linux']);
        $windows = new Template('windows-only', 'Windows only', '', null, null, [], './server', [], [], [], [], 'true', 'true', [], [], supportedOs: ['windows']);
        $this->em->persist($unlisted);
        $this->em->persist($windows);
        $this->em->flush();
        $this->product->configureKind(ShopProductKind::Gameserver, ['game_template_ids' => $alternative->getId().','.$windows->getId()]);
        self::assertSame([$this->product->getGameTemplate(), $alternative], $this->quotes->gameTemplates($this->product));

        foreach ([(string) $unlisted->getId(), (string) $windows->getId(), $alternative->getId().'forged', '+'.$alternative->getId(), ''] as $candidate) {
            try {
                $this->quotes->build($this->product, ['game_template_id' => $candidate], true);
                self::fail('An unavailable game template was accepted.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('Dieses Spiel ist für dieses Angebot nicht freigegeben.', $exception->getMessage());
            }
        }
    }

    public function testGameserverBillingPolicyQuotesTheMonthlyInvoiceAndRegularRenewalPrice(): void
    {
        self::assertSame(['postpaid', 'wallet'], $this->quotes->billingModes($this->product));
        $this->product->configureKind(ShopProductKind::Gameserver, ['billing_policy' => 'choice']);
        self::assertSame(['postpaid', 'wallet', 'monthly_prepaid'], $this->quotes->billingModes($this->product));
        $this->product->configureKind(ShopProductKind::Gameserver, ['billing_policy' => 'monthly_prepaid']);
        $this->em->persist(new ShopCoupon($this->product->getSiteId(), 'PREPAY10', 'percent', 10));
        $this->em->flush();

        self::assertSame(['monthly_prepaid'], $this->quotes->billingModes($this->product));
        $quote = $this->quotes->build($this->product, ['coupon' => 'PREPAY10'], true);
        self::assertSame('monthly_prepaid', $quote['billing_mode']);
        self::assertSame(0, $quote['term_months']);
        self::assertSame(38880, $quote['period_cents']);
        self::assertSame(43200, $quote['base_monthly_cents']);

        $this->expectExceptionMessage('Ungültige Zahlungsweise.');
        $this->quotes->build($this->product, ['billing_mode' => 'postpaid'], true);
    }

    public function testMonthlyPrepaymentCouponCoversOnlyTheFirstPeriodWithoutARecordedPayment(): void
    {
        $this->product->configureKind(ShopProductKind::Gameserver, ['billing_policy' => 'choice']);
        $coupon = new ShopCoupon($this->product->getSiteId(), 'COVERSALL', 'percent', 100, maximumUses: 1);
        $this->em->persist($coupon);
        $this->em->flush();

        $request = Request::create('https://localhost/shop');
        $input = ['billing_mode' => 'monthly_prepaid', 'coupon' => 'COVERSALL'];
        $quote = $this->quotes->build($this->product, $input, true);
        self::assertSame(0, $quote['period_cents']);
        self::assertSame(43200, $quote['base_monthly_cents']);
        $digest = ContractQuote::digest($quote);
        $nonce = str_repeat('c', 32);
        $contract = $this->service->order($this->customer, $this->product, $input, $nonce, $digest, $request);
        $invoice = $contract->getPrepaymentInvoice();
        self::assertNotNull($invoice);
        self::assertNull($contract->getOrder()->getInstance());
        self::assertSame($contract, $this->service->order($this->customer, $this->product, $input, $nonce, $digest, $request));
        self::assertSame(1, $coupon->getUsedCount());
        self::assertSame(InvoiceStatus::Paid, $invoice->getStatus());
        self::assertTrue($invoice->isPaidInFull());
        self::assertSame(0, $invoice->getAmountTotalCents());
        self::assertSame(0, $invoice->getOutstandingCents());
        self::assertCount(0, $invoice->getPayments());
        self::assertSame(0, $this->em->getRepository(PaymentCheckout::class)->count(['invoice' => $invoice]));
        self::assertStringContainsString('Gutschein COVERSALL', $invoice->getBillingDetails()['items'][0]['description']);
        self::assertSame($invoice->getNumber().'.pdf', $this->em->getRepository(InvoiceArchive::class)->findOneBy(['invoice' => $invoice])?->getFileName());

        $readyAt = new \DateTimeImmutable();
        $this->activate($contract, $readyAt);
        $end = $contract->getTermEndsAt() ?? throw new \LogicException('Expected paid period.');
        self::assertSame($readyAt->modify('+30 days')->format(DATE_ATOM), $end->format(DATE_ATOM));
        $this->service->run($end->modify('-7 days'), $request);
        $renewal = $contract->getPrepaymentInvoice();
        self::assertNotNull($renewal);
        self::assertNotSame($invoice->getId(), $renewal->getId());
        self::assertSame(43200, $renewal->getAmountTotalCents());
        self::assertSame(InvoiceStatus::Open, $renewal->getStatus());
        self::assertFalse($renewal->isPaidInFull());
        $this->service->run($end, $request);
        self::assertSame('stopping', $contract->getStatus());
    }

    public function testMonthlyPrepaymentCanCancelACouponCoveredOrderBeforeInstallationStarts(): void
    {
        $this->product->configureKind(ShopProductKind::Gameserver, ['billing_policy' => 'monthly_prepaid']);
        $coupon = new ShopCoupon($this->product->getSiteId(), 'CANCEL100', 'percent', 100, maximumUses: 1);
        $this->em->persist($coupon);
        $this->em->flush();
        $contract = $this->order('monthly_prepaid', ['coupon' => 'CANCEL100']);
        $invoice = $contract->getPrepaymentInvoice();
        self::assertNotNull($invoice);
        self::assertSame(1, $coupon->getUsedCount());

        $request = Request::create('https://localhost/shop');
        $this->service->cancel($contract, $this->customer, $request);
        $this->service->run(new \DateTimeImmutable('+1 minute'), $request);
        self::assertSame('ended', $contract->getStatus());
        self::assertNull($contract->getOrder()->getInstance());
        self::assertNull($contract->getJobId());
        self::assertSame(InvoiceStatus::Cancelled, $invoice->getStatus());
        self::assertCount(0, $invoice->getCreditNotes());
        self::assertSame(0, $coupon->getUsedCount());
    }

    public function testMonthlyPrepaymentDoesNotProvisionARegularInvoiceSettledOnlyByCredit(): void
    {
        $this->product->configureKind(ShopProductKind::Gameserver, ['billing_policy' => 'monthly_prepaid']);
        $this->em->flush();
        $contract = $this->order('monthly_prepaid');
        $invoice = $contract->getPrepaymentInvoice();
        self::assertNotNull($invoice);
        self::getContainer()->get(InvoiceAdjustmentService::class)->credit($invoice, $invoice->getAmountTotalCents(), 'Testgutschrift', $this->admin);
        self::assertSame(InvoiceStatus::Paid, $invoice->getStatus());
        self::assertFalse($invoice->isPaidInFull());

        $this->service->run(new \DateTimeImmutable(), Request::create('https://localhost/shop'));
        self::assertSame('pending', $contract->getStatus());
        self::assertNull($contract->getOrder()->getInstance());
        self::assertNull($contract->getJobId());
    }

    public function testWalletBalanceFundsTheInitialAndRenewalPrepaymentExactlyOnce(): void
    {
        $this->product->configureKind(ShopProductKind::Gameserver, ['billing_policy' => 'monthly_prepaid']);
        $this->em->flush();
        $account = $this->accounts->forCustomer($this->customer, 'EUR');
        $this->accounts->credit($account, $this->admin, 86437, 'prepayment-wallet-full', 'Transfer');
        $nonce = str_repeat('d', 32);
        $contract = $this->order('monthly_prepaid', nonce: $nonce);
        $invoice = $contract->getPrepaymentInvoice();
        self::assertNotNull($invoice);
        self::assertTrue($invoice->isPaidInFull());
        self::assertSame(43200, $invoice->getPaidAmountCents());
        self::assertNull($contract->getOrder()->getInstance());
        self::assertSame($contract, $this->order('monthly_prepaid', nonce: $nonce));
        self::assertSame(43237, $account->getBalanceCents());
        $ledger = $this->em->getRepository(WalletEntry::class);
        $debit = $ledger->findOneBy(['invoice' => $invoice, 'kind' => 'invoice_payment']);
        self::assertNotNull($debit);
        self::assertSame($contract, $debit->getContract());
        self::assertSame(-MinuteTariff::centsToUnits(43200), $debit->getUnits());

        $this->activate($contract, new \DateTimeImmutable());
        $instance = $contract->getOrder()->getInstance();
        self::assertNotNull($instance);
        $this->assertAppliedPrepaymentCannotBeCancelled($invoice);
        self::assertSame(43237, $account->getBalanceCents());

        $end = $contract->getTermEndsAt() ?? throw new \LogicException('Expected paid period.');
        $request = Request::create('https://localhost/shop');
        $this->service->run($end->modify('-7 days'), $request);
        $renewal = $contract->getPrepaymentInvoice();
        self::assertNotNull($renewal);
        self::assertNotSame($invoice, $renewal);
        self::assertTrue($renewal->isPaidInFull());
        self::assertSame(43200, $renewal->getPaidAmountCents());
        $this->assertAppliedPrepaymentCannotBeCancelled($invoice);
        self::assertSame(37, $account->getBalanceCents());

        $this->service->run($end->modify('-6 days'), $request);
        $this->service->run($end, $request);
        $this->service->run($end->modify('+1 minute'), $request);
        self::assertSame('active', $contract->getStatus());
        self::assertSame($instance, $contract->getOrder()->getInstance());
        self::assertSame($end->modify('+30 days')->format(DATE_ATOM), $contract->getTermEndsAt()?->format(DATE_ATOM));
        self::assertSame(37, $account->getBalanceCents());
        self::assertSame(2, $ledger->count(['account' => $account, 'kind' => 'invoice_payment']));
        self::assertSame(0, $ledger->count(['account' => $account, 'kind' => 'invoice_refund']));
        self::assertCount(1, $invoice->getPayments());
        self::assertCount(1, $renewal->getPayments());

        $this->service->run($end->modify('+23 days'), $request);
        $partialRenewal = $contract->getPrepaymentInvoice();
        self::assertNotNull($partialRenewal);
        self::assertNotSame($renewal, $partialRenewal);
        self::assertSame(37, $partialRenewal->getPaidAmountCents());
        self::assertSame(0, $account->getBalanceCents());

        $cancelledAt = $end->modify('+24 days');
        $this->service->cancel($contract, $this->customer, $request, $cancelledAt);
        $this->em->refresh($contract);
        self::assertSame($cancelledAt->format(DATE_ATOM), $contract->getCancelledAt()?->format(DATE_ATOM));
        self::assertSame('active', $contract->getStatus());
        self::assertSame(InvoiceStatus::Cancelled, $partialRenewal->getStatus());
        self::assertSame(37, $account->getBalanceCents());
        self::assertSame(1, $ledger->count(['invoice' => $partialRenewal, 'kind' => 'invoice_refund']));
    }

    private function assertAppliedPrepaymentCannotBeCancelled(Invoice $invoice): void
    {
        try {
            self::getContainer()->get(InvoiceAdjustmentService::class)->cancel($invoice, 'Teststornierung', $this->admin);
            self::fail('An applied prepayment must remain paid.');
        } catch (\DomainException $error) {
            self::assertSame('billing.prepayment_already_applied', $error->getMessage());
        }
        self::assertTrue($this->em->isOpen());
        self::assertTrue($invoice->isPaidInFull());
        self::assertCount(0, $invoice->getCreditNotes());
    }

    public function testPartialPrepaymentUsesOnlyUnreservedWalletBalanceAndWaitsForTheRest(): void
    {
        $this->product->configureKind(ShopProductKind::Gameserver, ['billing_policy' => 'choice']);
        $this->em->flush();
        $account = $this->accounts->forCustomer($this->customer, 'EUR');
        $this->accounts->credit($account, $this->admin, 101, 'prepayment-wallet-partial', 'Transfer');
        $walletContract = $this->order('wallet');
        self::assertSame(MinuteTariff::centsToUnits(100), $account->getAvailableUnits());
        $contract = $this->order('monthly_prepaid');
        $invoice = $contract->getPrepaymentInvoice();
        self::assertNotNull($invoice);
        self::assertSame(43200, $invoice->getAmountTotalCents());
        self::assertSame(100, $invoice->getPaidAmountCents());
        $payment = $invoice->getPayments()->first();
        self::assertInstanceOf(Payment::class, $payment);
        self::assertSame('wallet_invoice', $payment->getProvider());
        self::assertSame(43100, $invoice->getOutstandingCents());
        self::assertSame(InvoiceStatus::Open, $invoice->getStatus());
        self::assertSame(MinuteTariff::centsToUnits(1), $account->getBalanceUnits());
        self::assertSame(0, $account->getAvailableUnits());

        $now = new \DateTimeImmutable();
        $request = Request::create('https://localhost/shop');
        $this->service->run($now, $request);
        $this->service->run($now->modify('+1 minute'), $request);
        self::assertSame('pending', $contract->getStatus());
        self::assertNull($contract->getJobId());
        self::assertNull($contract->getOrder()->getInstance());
        self::assertCount(1, $invoice->getPayments());
        self::assertSame(MinuteTariff::centsToUnits(1), $walletContract->getReservedUnits());

        self::getContainer()->get(PaymentRecorder::class)->record($invoice, 'bank_transfer', 'prepaid-wallet-remainder', 43100, 'EUR', PaymentStatus::Succeeded);
        $this->activate($contract, $now->modify('+2 minutes'));
        self::assertTrue($invoice->isPaidInFull());
        self::assertSame(MinuteTariff::centsToUnits(1), $account->getBalanceUnits());
        self::assertSame(0, $account->getAvailableUnits());
    }

    public static function postpaidWalletFundingCases(): iterable
    {
        yield 'whole invoice' => [5, 2, InvoiceStatus::Paid];
        yield 'partial invoice' => [1, 1, InvoiceStatus::Open];
    }

    #[DataProvider('postpaidWalletFundingCases')]
    public function testMonthlyPostpaidInvoiceAutomaticallyAppliesWalletBalance(int $walletCents, int $debitedCents, InvoiceStatus $status): void
    {
        $account = $this->accounts->forCustomer($this->customer, 'EUR');
        $this->accounts->credit($account, $this->admin, $walletCents, 'postpaid-wallet', 'Transfer');
        $contract = $this->order();
        $billingAt = $account->getNextInvoiceAt();
        $this->activate($contract, $billingAt->modify('-2 minutes'));
        $request = Request::create('https://localhost/shop');
        $this->service->run($billingAt, $request);
        $invoices = $this->em->getRepository(Invoice::class);
        $invoice = $invoices->findOneBy(['customer' => $this->customer]);
        self::assertNotNull($invoice);
        self::assertSame(2, $invoice->getAmountTotalCents());
        self::assertSame($debitedCents, $invoice->getPaidAmountCents());
        self::assertSame(2 - $debitedCents, $invoice->getOutstandingCents());
        self::assertSame($status, $invoice->getStatus());

        $this->service->run($billingAt, $request);
        self::assertSame(1, $invoices->count(['customer' => $this->customer]));
        self::assertSame($walletCents - $debitedCents, $account->getBalanceCents());
        $ledger = $this->em->getRepository(WalletEntry::class);
        self::assertSame(1, $ledger->count(['invoice' => $invoice, 'kind' => 'invoice_payment']));
        self::assertSame(-MinuteTariff::centsToUnits($debitedCents), $ledger->findOneBy(['invoice' => $invoice])?->getUnits());
        self::assertCount(1, $invoice->getPayments());
    }

    public function testExpiredPartialPrepaymentReturnsWalletFundsExactlyOnce(): void
    {
        $this->product->configureKind(ShopProductKind::Gameserver, ['billing_policy' => 'monthly_prepaid']);
        $this->em->flush();
        $account = $this->accounts->forCustomer($this->customer, 'EUR');
        $this->accounts->credit($account, $this->admin, 100, 'prepayment-wallet-expiry', 'Transfer');
        $contract = $this->order('monthly_prepaid');
        $invoice = $contract->getPrepaymentInvoice();
        self::assertNotNull($invoice);
        self::assertSame(0, $account->getBalanceCents());
        self::assertSame(100, $invoice->getPaidAmountCents());
        self::getContainer()->get(PaymentRecorder::class)->record($invoice, 'bank_transfer', 'prepaid-expiry-wallet-and-bank', 200, 'EUR', PaymentStatus::Succeeded);

        $due = $invoice->getDueDate();
        $request = Request::create('https://localhost/shop');
        $this->service->run($due->modify('+1 minute'), $request);
        $this->service->run($due->modify('+2 minutes'), $request);
        self::assertSame('ended', $contract->getStatus());
        self::assertNull($contract->getJobId());
        self::assertNull($contract->getOrder()->getInstance());
        self::assertSame(InvoiceStatus::Cancelled, $invoice->getStatus());
        self::assertSame(300, $invoice->getPaidAmountCents());
        self::assertSame(100, $account->getBalanceCents());
        $ledger = $this->em->getRepository(WalletEntry::class);
        self::assertSame(1, $ledger->count(['invoice' => $invoice, 'kind' => 'invoice_refund']));
        $refund = $ledger->findOneBy(['invoice' => $invoice, 'kind' => 'invoice_refund']);
        self::assertNotNull($refund);
        self::assertSame(MinuteTariff::centsToUnits(100), $refund->getUnits());
        self::assertSame($contract, $refund->getContract());
    }

    private function setFlexibleShopProductPorts(int $rangeEnd): Template
    {
        $defaultPorts = [['name' => 'game', 'protocol' => 'udp']];
        $this->product->getGameTemplate()->setRequiredPorts($defaultPorts);
        $alternative = new Template('rental-extra-ports', 'Game with extra ports', '', null, null, [...$defaultPorts, ['name' => 'query', 'protocol' => 'udp'], ['name' => 'rcon', 'protocol' => 'tcp']], './server', [], [], [], [], 'true', 'true', [], [], supportedOs: ['linux']);
        $this->em->persist($alternative);
        $this->em->persist(new PortPool($this->product->getNode(), 'Flexible game ports', 'flex', 27000, $rangeEnd));
        $this->em->flush();
        $this->product->configureKind(ShopProductKind::Gameserver, ['game_template_ids' => (string) $alternative->getId()]);
        $this->em->flush();

        return $alternative;
    }

    public function testCapacityIsHeldBeforeProvisioningAndReleasedWhenAnUnprovisionedOrderIsCancelled(): void
    {
        $pool = $this->em->find(\App\Module\Core\Domain\Entity\RentalCapacityPool::class, 'agent:'.$this->product->getNode()->getId());
        $pool->configure(['cpu' => 1, 'ram_mib' => 2048, 'disk_mib' => 20480, 'systems' => 1], true);
        $this->em->flush();
        $contract = $this->order();
        $capacity = self::getContainer()->get(\App\Module\Core\Application\Contracts\RentalCapacity::class);
        self::assertSame(0, $capacity->available($pool)['systems']);
        self::assertNotNull($contract->getOrder()->getInstance());
        $this->service->cancel($contract, $this->customer, Request::create('/shop'));
        self::assertSame(1, $capacity->available($pool)['systems']);
        self::assertSame('ended', $contract->getStatus());
        self::assertNotSame($contract->getId(), $this->order()->getId());
    }

    public function testProvisioningTimeoutStopsBillingWithoutPretendingThatAnInFlightInstallationWasDeleted(): void
    {
        $contract = $this->order();
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->service->run($start, Request::create('/shop'));
        $this->service->run($start->modify('+121 minutes'), Request::create('/shop'));
        self::assertSame('stopping', $contract->getStatus());
        self::assertSame(0, $contract->getChargedMinutes());
        self::assertNull($contract->getStartedAt());
        self::assertNull($contract->getStopJobId());
        self::assertSame(0, $contract->getAccount()->getPostpaidReservedUnits());
        self::assertSame(0, $this->em->getRepository(Invoice::class)->count([]));
    }

    public function testSchedulerOutageDoesNotDiscardAnInstallationThatCompletedWithinItsDeadline(): void
    {
        $contract = $this->order();
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->service->run($start, Request::create('/shop'));
        $job = $this->em->find(Job::class, $contract->getJobId());
        $job->transitionTo(JobStatus::Running);
        $job->transitionTo(JobStatus::Succeeded);
        (new \ReflectionProperty($job, 'updatedAt'))->setValue($job, $start->modify('+5 minutes'));
        $this->em->flush();
        $this->service->run($start->modify('+3 hours'), Request::create('/shop'));
        self::assertSame('active', $contract->getStatus());
        self::assertSame($start->getTimestamp() + 300, $contract->getStartedAt()->getTimestamp());
        self::assertSame(175, $contract->getChargedMinutes());
    }

    public function testWalletLedgerReconcilesSettledAndRunningUsageWithoutOnePostingPerMinute(): void
    {
        $account = $this->accounts->forCustomer($this->customer, 'EUR');
        $this->accounts->credit($account, $this->admin, 100, 'ledger-credit-01', 'Bank transfer');
        $contract = $this->order('wallet');
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->activate($contract, $start);
        $this->service->run($start->modify('+2 minutes'), Request::create('/shop'));
        self::assertSame(1, $this->em->getRepository(\App\Module\Core\Domain\Entity\WalletEntry::class)->count([]));
        $posted = (int) $this->em->getConnection()->fetchOne('SELECT SUM(units) FROM wallet_entries WHERE account_id=?', [$account->getId()]);
        self::assertSame($account->getBalanceUnits(), $posted - $contract->getPendingUnits());
        $this->service->cancel($contract, $this->customer, Request::create('/shop'), $start->modify('+121 seconds'));
        self::assertSame(2, $this->em->getRepository(\App\Module\Core\Domain\Entity\WalletEntry::class)->count([]));
        self::assertSame($account->getBalanceUnits(), (int) $this->em->getConnection()->fetchOne('SELECT SUM(units) FROM wallet_entries WHERE account_id=?', [$account->getId()]));
    }

    public function testCorrectionsAndRecordedRefundsAreAuditedAndIdempotent(): void
    {
        $account = $this->accounts->forCustomer($this->customer, 'EUR');
        $this->accounts->credit($account, $this->admin, 100, 'refund-credit-01', 'Bank transfer');
        $this->accounts->adjust($account, $this->admin, -40, 'payout-bank-001', 'Already paid to customer', true);
        $this->accounts->adjust($account, $this->admin, -40, 'payout-bank-001', 'Already paid to customer', true);
        self::assertSame(60, $account->getBalanceCents());
        self::assertSame(2, $this->em->getRepository(\App\Module\Core\Domain\Entity\WalletEntry::class)->count([]));
        self::assertSame($account->getBalanceUnits(), (int) $this->em->getConnection()->fetchOne('SELECT SUM(units) FROM wallet_entries'));
    }

    public function testCleanupRequiresNoticeGracePeriodAndAcknowledgedDeletionBeforeReleasingInventory(): void
    {
        $this->em->getConnection()->executeStatement('CREATE TABLE backup_plans (record_key VARCHAR(64) PRIMARY KEY, payload TEXT NOT NULL)');
        self::getContainer()->get(\App\Module\Core\Application\Contracts\RentalSettings::class)->save(['cleanup_enabled' => true, 'data_retention_days' => 1, 'backup_retention_days' => 12]);
        $contract = $this->order();
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->activate($contract, $start);
        $this->service->cancel($contract, $this->customer, Request::create('/shop'), $start->modify('+61 seconds'));
        $stop = $this->em->find(Job::class, $contract->getStopJobId());
        $stop->transitionTo(JobStatus::Running);
        $stop->transitionTo(JobStatus::Succeeded);
        $this->em->flush();
        $this->service->run($start->modify('+2 minutes'), Request::create('/shop'));
        $cleanup = self::getContainer()->get(\App\Module\Core\Application\Contracts\RentalCleanup::class);
        $cleanup->run($start->modify('+2 days'));
        self::assertNotNull($contract->getDeletionNoticeAt());
        self::assertSame($contract->getEndedAt()->modify('+12 days')->getTimestamp(), $contract->getDeleteAfterAt()->getTimestamp());
        self::assertSame([], $contract->getCleanupJobs());
        $contract->retain(true);
        $this->em->flush();
        $cleanup->run($start->modify('+10 days'));
        self::assertSame([], $contract->getCleanupJobs());
        $contract->retain(false);
        $this->em->flush();
        $cleanup->run($start->modify('+10 days'));
        self::assertSame([], $contract->getCleanupJobs(), 'A longer backup retention must protect colocated backups.');
        $cleanup->run($start->modify('+13 days'));
        self::assertCount(1, $contract->getCleanupJobs());
        self::assertNull($contract->getPurgedAt());
        $job = $this->em->find(Job::class, $contract->getCleanupJobs()[0]['id']);
        self::assertSame('instance.delete', $job->getType());
        $job->transitionTo(JobStatus::Running);
        $job->transitionTo(JobStatus::Succeeded);
        $this->em->flush();
        $cleanup->run($start->modify('+13 days +2 minutes'));
        self::assertNotNull($contract->getPurgedAt());
        self::assertNotNull($contract->getBackupsPurgedAt());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM rental_capacity_leases WHERE released_at IS NULL'));
    }

    public static function startedCleanupStates(): iterable
    {
        yield 'core deletion queued' => ['core'];
        yield 'agent deletion queued' => ['agent'];
        yield 'backup deletion queued' => ['backups'];
        yield 'resource already deleted' => ['purged'];
    }

    #[DataProvider('startedCleanupStates')]
    public function testRetentionProtectionCannotBePromisedAfterCleanupWasHandedOff(string $state): void
    {
        $contract = $this->order();
        if ('purged' === $state) {
            $contract->purged(new \DateTimeImmutable());
        } elseif ('backups' === $state) {
            $contract->backupCleanupJobs([['system' => 'agent', 'id' => 'queued-backup-delete']]);
        } else {
            $contract->cleanupJobs([['system' => $state, 'id' => 'queued-resource-delete']]);
        }
        $rejected = false;
        try {
            $contract->retain(true);
        } catch (\DomainException) {
            $rejected = true;
        }
        self::assertTrue($rejected, 'An already dispatched deletion cannot be recalled by changing a panel flag.');
        self::assertFalse($contract->isRetentionHold());
        $contract->retain(false);
        self::assertFalse($contract->isRetentionHold());
    }

    public function testLateFirstDeletionNoticeDisplaysTheActualSevenDayGraceDeadline(): void
    {
        self::getContainer()->get(\App\Module\Core\Application\Contracts\RentalSettings::class)->save(['cleanup_enabled' => true, 'data_retention_days' => 1, 'backup_retention_days' => 1]);
        $contract = $this->order();
        $start = new \DateTimeImmutable('2026-12-01 12:00:00');
        $this->activate($contract, $start);
        $this->service->cancel($contract, $this->customer, Request::create('/shop'), $start->modify('+61 seconds'));
        $stop = $this->em->find(Job::class, $contract->getStopJobId());
        $stop->transitionTo(JobStatus::Running);
        $stop->transitionTo(JobStatus::Succeeded);
        $this->em->flush();
        $this->service->run($start->modify('+2 minutes'), Request::create('/shop'));
        $noticed = $start->modify('+45 days');
        $cleanup = self::getContainer()->get(\App\Module\Core\Application\Contracts\RentalCleanup::class);
        $cleanup->run($noticed);
        self::assertSame($noticed->modify('+7 days')->getTimestamp(), $contract->getDeleteAfterAt()->getTimestamp());
        self::assertSame([], $contract->getCleanupJobs());
        $notice = $this->em->getRepository(\App\Module\Core\Domain\Entity\RentalNotice::class)->findOneBy(['eventKey' => 'rental.'.$contract->getId().'.deletion-notice']);
        self::assertNotNull($notice);
        self::assertStringContainsString($contract->getDeleteAfterAt()->format('d.m.Y'), $notice->getBody());
        $cleanup->run($noticed->modify('+6 days'));
        self::assertSame([], $contract->getCleanupJobs());
        self::assertNull($contract->getPurgedAt());
    }
}
