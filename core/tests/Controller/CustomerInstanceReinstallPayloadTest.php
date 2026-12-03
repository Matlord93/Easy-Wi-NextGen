<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Message\InstanceActionMessage;
use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLogger;
use App\Module\Core\Application\DiskEnforcementService;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Application\NodeDiskProtectionService;
use App\Module\Core\Application\SetupChecker;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Core\UI\Api\ResponseEnvelopeFactory;
use App\Module\Gameserver\Application\ConsoleCommandSettings;
use App\Module\Gameserver\Application\ConsoleCommandValidator;
use App\Module\Gameserver\Application\GameServerPathResolver;
use App\Module\Gameserver\Application\GithubReleaseAssetUrlResolver;
use App\Module\Gameserver\Application\InstanceJobPayloadBuilder;
use App\Module\Gameserver\Application\MinecraftCatalogService;
use App\Module\Gameserver\Application\TemplateInstallResolver;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Gameserver\UI\Controller\Customer\CustomerInstanceActionApiController;
use App\Module\Ports\Infrastructure\Repository\PortBlockFinderInterface;
use App\Repository\BackupDefinitionRepository;
use App\Repository\BackupRepository;
use App\Repository\BackupTargetRepository;
use App\Repository\GamePluginRepository;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\JobLogRepository;
use App\Repository\JobRepositoryInterface;
use App\Repository\TemplateRepository;
use App\Repository\MinecraftVersionCatalogRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CustomerInstanceReinstallPayloadTest extends TestCase
{
    #[DataProvider('legacyStorageRequests')]
    public function testReinstallUsesStoredStorageAndKeepsDefaultVersionUnlocked(bool $legacyStorage, bool $submittedStorage, GameserverStorageMode $mode): void
    {
        $instance = $this->buildInstance();
        $instance->setStorageMode($mode);
        $instance->setSharedStorageEnabled($legacyStorage);
        $instance->getTemplate()->setRequirements(['shared_paths' => [['source' => 'bin', 'target' => 'bin', 'mode' => 'bind', 'readonly' => true]]]);
        $instanceRepository = $this->createStub(InstanceRepositoryInterface::class);
        $instanceRepository->method('find')->willReturn($instance);
        $jobRepository = $this->createStub(JobRepositoryInterface::class);
        $jobRepository->method('findLatestActiveByTypesAndInstanceId')->willReturn(null);

        $catalogRepo = new class () implements MinecraftVersionCatalogRepositoryInterface {
            public function findVersionsByChannel(string $channel, bool $activeOnly = true): array
            {
                return [];
            }

            public function findBuildsGroupedByVersion(string $channel, bool $activeOnly = true): array
            {
                return [];
            }
            public function findActiveByChannel(string $channel): array
            {
                return [];
            }

            public function findLatestVersion(string $channel, bool $activeOnly = true): ?string
            {
                return null;
            }
            public function findLatestBuild(string $channel, string $version, bool $activeOnly = true): ?string
            {
                return null;
            }
            public function findEntry(string $channel, string $version, ?string $build, bool $activeOnly = true): ?\App\Module\Core\Domain\Entity\MinecraftVersionCatalog
            {
                return null;
            }
            public function versionExists(string $channel, string $version, bool $activeOnly = true): bool
            {
                return false;
            }
            public function buildExists(string $channel, string $version, string $build, bool $activeOnly = true): bool
            {
                return false;
            }
        };
        $templateResolver = new TemplateInstallResolver(new MinecraftCatalogService($catalogRepo));
        $appSettings = $this->createStub(AppSettingsServiceInterface::class);
        $portBlockFinder = new class () implements PortBlockFinderInterface {
            public function findByInstance(Instance $instance): ?\App\Module\Ports\Domain\Entity\PortBlock
            {
                return null;
            }
        };
        $payloadBuilder = new InstanceJobPayloadBuilder($templateResolver, $portBlockFinder, $this->newInstanceWithoutConstructor(TemplateRepository::class));

        $messageBus = $this->createStub(MessageBusInterface::class);
        $captured = null;
        $messageBus->method('dispatch')->willReturnCallback(function (object $message) use (&$captured) {
            $captured = $message;
            return new Envelope($message, [new HandledStamp(['status' => 'queued', 'job_id' => '42'], 'handler')]);
        });

        $diskEnforcementService = new DiskEnforcementService(new NodeDiskProtectionService(), $this->createStub(TranslatorInterface::class));
        $consoleCommandValidator = new ConsoleCommandValidator(new class () implements ConsoleCommandSettings {
            public function getCustomerConsoleAllowedCommands(): array
            {
                return [];
            }
        });

        $controller = new CustomerInstanceActionApiController(
            $instanceRepository,
            $this->newInstanceWithoutConstructor(BackupDefinitionRepository::class),
            $this->newInstanceWithoutConstructor(BackupRepository::class),
            $this->newInstanceWithoutConstructor(BackupTargetRepository::class),
            $this->newInstanceWithoutConstructor(GamePluginRepository::class),
            $jobRepository,
            $this->newInstanceWithoutConstructor(JobLogRepository::class),
            $diskEnforcementService,
            $this->newInstanceWithoutConstructor(AuditLogger::class),
            $consoleCommandValidator,
            $this->newInstanceWithoutConstructor(GameServerPathResolver::class),
            new SetupChecker(),
            $appSettings,
            $this->newInstanceWithoutConstructor(MinecraftCatalogService::class),
            $payloadBuilder,
            $this->newInstanceWithoutConstructor(RateLimiterFactory::class),
            $this->createStub(EntityManagerInterface::class),
            $messageBus,
            new ResponseEnvelopeFactory(),
            $this->createStub(EncryptionServiceInterface::class),
            $this->createStub(TranslatorInterface::class),
            null,
            null,
            $this->newInstanceWithoutConstructor(GithubReleaseAssetUrlResolver::class),
        );

        $customer = $instance->getCustomer();
        $optionsRequest = Request::create('/api/instances/1/reinstall/options');
        $optionsRequest->attributes->set('current_user', $customer);
        $optionsResponse = $controller->reinstallOptions($optionsRequest, 1);
        $options = json_decode((string) $optionsResponse->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(200, $optionsResponse->getStatusCode());
        self::assertArrayNotHasKey('shared_storage', $options['data']);

        $request = Request::create(
            '/api/instances/1/reinstall',
            'POST',
            [],
            [],
            [],
            [],
            json_encode(['confirm' => true, 'version' => 'default', 'use_shared_storage' => $submittedStorage], JSON_THROW_ON_ERROR),
        );
        $request->attributes->set('current_user', $customer);

        $response = $controller->reinstall($request, 1);

        if ($mode === GameserverStorageMode::Shared) {
            self::assertSame(409, $response->getStatusCode());
            $error = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('REINSTALL_UNAVAILABLE', $error['error_code']);
            self::assertNull($captured);

            return;
        }
        self::assertSame(202, $response->getStatusCode());
        self::assertInstanceOf(InstanceActionMessage::class, $captured);

        $payload = $captured->getPayload();
        self::assertSame('false', $payload['autostart'] ?? null);
        self::assertNotEmpty($payload['install_command'] ?? null);
        self::assertNotEmpty($payload['env_vars'] ?? null);
        self::assertArrayNotHasKey('locked_version', $payload);
        self::assertNull($instance->getLockedVersion());
        self::assertSame($legacyStorage, $instance->isSharedStorageEnabled());
        self::assertSame($legacyStorage ? 'true' : null, $payload['use_shared_storage'] ?? null);
    }

    public static function legacyStorageRequests(): iterable
    {
        yield 'cannot enable legacy storage' => [false, true, GameserverStorageMode::Auto];
        yield 'cannot disable legacy storage' => [true, false, GameserverStorageMode::Auto];
        yield 'cannot enable legacy storage on a dedicated tariff' => [false, true, GameserverStorageMode::Dedicated];
        yield 'cannot fall back to a full copy on a shared tariff' => [false, false, GameserverStorageMode::Shared];
    }

    public function testReinstallWithoutConfirmReturnsInvalidInputEnvelope(): void
    {
        $instance = $this->buildInstance();

        $instanceRepository = $this->createStub(InstanceRepositoryInterface::class);
        $instanceRepository->method('find')->willReturn($instance);
        $jobRepository = $this->createStub(JobRepositoryInterface::class);
        $jobRepository->method('findLatestActiveByTypesAndInstanceId')->willReturn(null);

        $catalogRepo = $this->newInstanceWithoutConstructor(\App\Repository\MinecraftVersionCatalogRepository::class);
        $templateResolver = new TemplateInstallResolver(new MinecraftCatalogService($catalogRepo));
        $portBlockFinder = new class () implements PortBlockFinderInterface {
            public function findByInstance(Instance $instance): ?\App\Module\Ports\Domain\Entity\PortBlock
            {
                return null;
            }
        };
        $payloadBuilder = new InstanceJobPayloadBuilder($templateResolver, $portBlockFinder, $this->newInstanceWithoutConstructor(TemplateRepository::class));
        $appSettings = $this->createStub(AppSettingsServiceInterface::class);

        $messageBus = $this->createStub(MessageBusInterface::class);
        $diskEnforcementService = new DiskEnforcementService(new NodeDiskProtectionService(), $this->createStub(TranslatorInterface::class));
        $consoleCommandValidator = new ConsoleCommandValidator(new class () implements ConsoleCommandSettings {
            public function getCustomerConsoleAllowedCommands(): array
            {
                return [];
            }
        });

        $controller = new CustomerInstanceActionApiController(
            $instanceRepository,
            $this->newInstanceWithoutConstructor(BackupDefinitionRepository::class),
            $this->newInstanceWithoutConstructor(BackupRepository::class),
            $this->newInstanceWithoutConstructor(BackupTargetRepository::class),
            $this->newInstanceWithoutConstructor(GamePluginRepository::class),
            $jobRepository,
            $this->newInstanceWithoutConstructor(\App\Repository\JobLogRepository::class),
            $diskEnforcementService,
            $this->newInstanceWithoutConstructor(AuditLogger::class),
            $consoleCommandValidator,
            $this->newInstanceWithoutConstructor(GameServerPathResolver::class),
            new SetupChecker(),
            $appSettings,
            $this->newInstanceWithoutConstructor(MinecraftCatalogService::class),
            $payloadBuilder,
            $this->newInstanceWithoutConstructor(RateLimiterFactory::class),
            $this->createStub(EntityManagerInterface::class),
            $messageBus,
            new ResponseEnvelopeFactory(),
            $this->createStub(EncryptionServiceInterface::class),
            $this->createStub(TranslatorInterface::class),
            null,
            null,
            $this->newInstanceWithoutConstructor(GithubReleaseAssetUrlResolver::class),
        );

        $request = Request::create('/api/instances/1/reinstall', 'POST', [], [], [], [], json_encode([]));
        $request->attributes->set('current_user', $instance->getCustomer());

        $response = $controller->reinstall($request, 1);
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(422, $response->getStatusCode());
        self::assertFalse((bool) $payload['ok']);
        self::assertSame('INVALID_INPUT', $payload['error_code']);
    }

    public function testReinstallReturnsConflictWhenLifecycleJobActive(): void
    {
        $instance = $this->buildInstance();
        $instanceRepository = $this->createStub(InstanceRepositoryInterface::class);
        $instanceRepository->method('find')->willReturn($instance);

        $jobRepository = $this->createStub(JobRepositoryInterface::class);
        $jobRepository->method('findLatestActiveByTypesAndInstanceId')->willReturn(new \App\Module\Core\Domain\Entity\Job('instance.backup.create', []));

        $payloadBuilder = $this->newInstanceWithoutConstructor(InstanceJobPayloadBuilder::class);
        $appSettings = $this->createStub(AppSettingsServiceInterface::class);

        $controller = new CustomerInstanceActionApiController(
            $instanceRepository,
            $this->newInstanceWithoutConstructor(BackupDefinitionRepository::class),
            $this->newInstanceWithoutConstructor(BackupRepository::class),
            $this->newInstanceWithoutConstructor(BackupTargetRepository::class),
            $this->newInstanceWithoutConstructor(GamePluginRepository::class),
            $jobRepository,
            $this->newInstanceWithoutConstructor(JobLogRepository::class),
            new DiskEnforcementService(new NodeDiskProtectionService(), $this->createStub(TranslatorInterface::class)),
            $this->newInstanceWithoutConstructor(AuditLogger::class),
            new ConsoleCommandValidator(new class () implements ConsoleCommandSettings {
                public function getCustomerConsoleAllowedCommands(): array
                {
                    return [];
                }
            }),
            $this->newInstanceWithoutConstructor(GameServerPathResolver::class),
            new SetupChecker(),
            $appSettings,
            $this->newInstanceWithoutConstructor(MinecraftCatalogService::class),
            $payloadBuilder,
            $this->newInstanceWithoutConstructor(RateLimiterFactory::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(MessageBusInterface::class),
            new ResponseEnvelopeFactory(),
            $this->createStub(EncryptionServiceInterface::class),
            $this->createStub(TranslatorInterface::class),
            null,
            null,
            $this->newInstanceWithoutConstructor(GithubReleaseAssetUrlResolver::class),
        );

        $request = Request::create('/api/instances/1/reinstall', 'POST', [], [], [], [], json_encode(['confirm' => true]));
        $request->attributes->set('current_user', $instance->getCustomer());

        $response = $controller->reinstall($request, 1);
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('REINSTALL_CONFLICT', $payload['error_code']);
    }

    private function setPrivateProperty(object $target, string $property, mixed $value): void
    {
        $reflectionProperty = new \ReflectionProperty($target, $property);
        $reflectionProperty->setValue($target, $value);
    }

    /**
     * @template TObject of object
     * @param class-string<TObject> $className
     * @return TObject
     */
    private function newInstanceWithoutConstructor(string $className): object
    {
        $reflection = new \ReflectionClass($className);

        return $reflection->newInstanceWithoutConstructor();
    }

    private function buildInstance(): Instance
    {
        $template = new Template(
            'game',
            'Game',
            null,
            222860,
            null,
            [['name' => 'game', 'label' => 'Game', 'protocol' => 'udp']],
            '{{INSTANCE_DIR}}/srcds_run',
            [['key' => 'SERVER_NAME', 'value' => 'Test']],
            [],
            [],
            [],
            'steamcmd +app_update 222860 validate +quit',
            'steamcmd +app_update 222860 +quit',
            [],
            [],
            [],
            [],
            ['linux'],
            [],
            [],
        );

        $customer = new User('customer@example.test', UserType::Customer);
        $this->setPrivateProperty($customer, 'id', 1);
        $agent = new Agent('node-1', [
            'key_id' => 'key-1',
            'nonce' => 'nonce',
            'ciphertext' => 'ciphertext',
        ]);
        $agent->recordHeartbeat(['os' => 'linux'], '1.0.0', null);

        $instance = new Instance(
            $customer,
            $template,
            $agent,
            100,
            1024,
            10240,
            null,
            InstanceStatus::PendingSetup,
            InstanceUpdatePolicy::Manual,
        );
        $instance->setSetupVars(['SERVER_NAME' => 'Test Server']);
        $this->setPrivateProperty($instance, 'id', 1);

        return $instance;
    }
}
