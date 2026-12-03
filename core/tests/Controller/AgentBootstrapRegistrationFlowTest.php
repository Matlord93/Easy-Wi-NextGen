<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AgentCreatorInterface;
use App\Module\Core\Application\AgentSignatureVerifier;
use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Application\LimiterFactoryInterface;
use App\Module\Core\Application\TokenGeneratorInterface;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\AgentBootstrapToken;
use App\Module\Core\Domain\Entity\AgentRegistrationToken;
use App\Module\Nodes\UI\Controller\Agent\AgentBootstrapController;
use App\Module\Nodes\UI\Controller\Agent\AgentRegistrationController;
use App\Repository\AgentBootstrapTokenRepositoryInterface;
use App\Repository\AgentRegistrationTokenRepositoryInterface;
use App\Repository\AgentRepositoryInterface;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;

final class AgentBootstrapRegistrationFlowTest extends TestCase
{
    public function testBootstrapRateLimitReportsPositiveDeltaSeconds(): void
    {
        $retryAt = time() + 120;
        $limiter = $this->createStub(LimiterInterface::class);
        $limiter->method('consume')->willReturn(
            new RateLimit(0, new DateTimeImmutable('@'.$retryAt), false, 1),
            new RateLimit(0, new DateTimeImmutable('@'.($retryAt - 180)), false, 1),
        );
        $limiterFactory = $this->createStub(LimiterFactoryInterface::class);
        $limiterFactory->method('create')->willReturn($limiter);
        $bootstrapRepo = $this->createMock(AgentBootstrapTokenRepositoryInterface::class);
        $bootstrapRepo->expects(self::never())->method('findActiveByHash');

        $controller = new AgentBootstrapController(
            $bootstrapRepo,
            $this->createStub(AgentRepositoryInterface::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(TokenGeneratorInterface::class),
            $this->createStub(AuditLoggerInterface::class),
            $limiterFactory,
            300,
            false,
        );
        $request = Request::create('/api/v1/agent/bootstrap', 'POST');
        $before = time();
        $response = $controller->bootstrap($request);
        $remaining = $response->headers->get('Retry-After');
        self::assertSame(429, $response->getStatusCode());
        self::assertIsString($remaining);
        self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', $remaining);
        self::assertGreaterThanOrEqual(max(1, $retryAt - time()), (int) $remaining);
        self::assertLessThanOrEqual(max(1, $retryAt - $before), (int) $remaining);

        $expired = $controller->bootstrap($request);
        self::assertSame(429, $expired->getStatusCode());
        self::assertSame('1', $expired->headers->get('Retry-After'));
    }

    public function testBootstrapReturns503ForWindowsWhenDisabled(): void
    {
        $bootstrapRepo = $this->createMock(AgentBootstrapTokenRepositoryInterface::class);
        $bootstrapRepo->expects($this->never())->method('findActiveByHash');

        $agentRepo = $this->createStub(AgentRepositoryInterface::class);
        $tokenGenerator = $this->createStub(TokenGeneratorInterface::class);
        $auditLogger = $this->createStub(AuditLoggerInterface::class);

        $limiter = $this->createStub(LimiterInterface::class);
        $limiter->method('consume')->willReturn(new RateLimit(1, new DateTimeImmutable(), true, 1));

        $limiterFactory = $this->createStub(LimiterFactoryInterface::class);
        $limiterFactory->method('create')->willReturn($limiter);

        $entityManager = $this->createStub(EntityManagerInterface::class);

        $bootstrapController = new AgentBootstrapController(
            $bootstrapRepo,
            $agentRepo,
            $entityManager,
            $tokenGenerator,
            $auditLogger,
            $limiterFactory,
            300,
            false,
        );

        $bootstrapRequest = Request::create(
            'http://example.com/api/v1/agent/bootstrap',
            'POST',
            [],
            [],
            [],
            [],
            json_encode([
                'bootstrap_token' => 'bootstrap-token',
                'hostname' => 'node-1',
                'os' => 'windows',
                'agent_version' => '1.0.0',
            ], JSON_THROW_ON_ERROR),
        );

        $bootstrapResponse = $bootstrapController->bootstrap($bootstrapRequest);
        $this->assertSame(503, $bootstrapResponse->getStatusCode());
        $this->assertSame(
            ['error' => 'Windows nodes are currently disabled.'],
            json_decode((string) $bootstrapResponse->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public static function registrationServiceUrls(): array
    {
        return ['legacy' => ['', true], 'loopback' => ['http://127.0.0.1:7456', true], 'private' => ['https://10.1.2.3:7456', true], 'bad scheme' => ['file:///etc/passwd', false], 'credentials' => ['http://user:password@127.0.0.1:7456', false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('registrationServiceUrls')]
    public function testBootstrapThenRegisterHappyPath(string $serviceUrl, bool $valid): void
    {
        $bootstrapTokenValue = 'bootstrap-token';
        $bootstrapTokenHash = hash('sha256', $bootstrapTokenValue);
        $bootstrapToken = new AgentBootstrapToken(
            'bootstrap',
            'boot',
            $bootstrapTokenHash,
            ['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'c'],
            new DateTimeImmutable('+1 hour'),
        );

        $bootstrapRepo = $this->createMock(AgentBootstrapTokenRepositoryInterface::class);
        $bootstrapRepo->expects($this->once())
            ->method('findActiveByHash')
            ->with($bootstrapTokenHash)
            ->willReturn($bootstrapToken);

        $agentRepo = $this->createStub(AgentRepositoryInterface::class);
        $agentRepo->method('find')->willReturn(null);

        $tokenGenerator = $this->createMock(TokenGeneratorInterface::class);
        $registerToken = 'register-token';
        $registerTokenHash = hash('sha256', $registerToken);
        $tokenGenerator->expects($this->once())
            ->method('generate')
            ->willReturn([
                'token' => $registerToken,
                'token_hash' => $registerTokenHash,
                'token_prefix' => 'reg',
                'encrypted_token' => ['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'c'],
            ]);

        $auditLogger = $this->createStub(AuditLoggerInterface::class);
        $auditLogger->method('log');

        $limiter = $this->createStub(LimiterInterface::class);
        $limiter->method('consume')->willReturn(new RateLimit(1, new DateTimeImmutable(), true, 1));

        $limiterFactory = $this->createStub(LimiterFactoryInterface::class);
        $limiterFactory->method('create')->willReturn($limiter);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist');
        $entityManager->method('flush');

        $bootstrapController = new AgentBootstrapController(
            $bootstrapRepo,
            $agentRepo,
            $entityManager,
            $tokenGenerator,
            $auditLogger,
            $limiterFactory,
            300,
            true,
        );

        $bootstrapRequest = Request::create(
            'http://example.com/api/v1/agent/bootstrap',
            'POST',
            [],
            [],
            [],
            [],
            json_encode([
                'bootstrap_token' => $bootstrapTokenValue,
                'hostname' => 'node-1',
                'os' => 'linux',
                'agent_version' => '1.0.0',
            ], JSON_THROW_ON_ERROR),
        );

        $bootstrapResponse = $bootstrapController->bootstrap($bootstrapRequest);
        $bootstrapPayload = json_decode((string) $bootstrapResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $agentId = $bootstrapPayload['agent_id'];
        $registrationToken = new AgentRegistrationToken(
            $agentId,
            'reg',
            $registerTokenHash,
            ['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'c'],
            new DateTimeImmutable('+10 minutes'),
            $bootstrapToken,
        );

        $registrationRepo = $this->createMock(AgentRegistrationTokenRepositoryInterface::class);
        $registrationRepo->expects($this->once())
            ->method('findActiveByHash')
            ->with($registerTokenHash)
            ->willReturn($registrationToken);

        $encryptionService = $this->createStub(EncryptionServiceInterface::class);
        $encryptionService->method('encrypt')
            ->willReturn(['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'c']);

        $signatureVerifier = new AgentSignatureVerifier(new \App\Module\Core\Application\AgentNonceStore($this->createStub(\Doctrine\DBAL\Connection::class)), new NullLogger(), 300, 600);

        $createdAgent = null;
        $agentCreator = $this->createStub(AgentCreatorInterface::class);
        $agentCreator->method('create')
            ->willReturnCallback(static function (string $id, array $secretPayload, ?string $name) use (&$createdAgent): Agent {
                return $createdAgent = new Agent($id, $secretPayload, $name);
            });

        $appSettingsService = $this->createStub(AppSettingsServiceInterface::class);

        $registrationController = new AgentRegistrationController(
            $agentRepo,
            $registrationRepo,
            $entityManager,
            $encryptionService,
            $signatureVerifier,
            $agentCreator,
            $auditLogger,
            $appSettingsService,
        );

        $registerPayload = json_encode([
            'agent_id' => $agentId,
            'register_token' => $registerToken,
            'name' => '',
            'service_base_url' => $serviceUrl,
        ], JSON_THROW_ON_ERROR);

        $timestamp = (new DateTimeImmutable())->format(DateTimeImmutable::RFC3339);
        $nonce = 'nonce-1';
        $signaturePayload = AgentSignatureVerifier::buildSignaturePayload(
            $agentId,
            'POST',
            '/api/v1/agent/register',
            $timestamp,
            $nonce,
            $registerPayload,
        );
        $signature = hash_hmac('sha256', $signaturePayload, $registerToken);

        $registerRequest = Request::create('/api/v1/agent/register', 'POST', [], [], [], [], $registerPayload);
        $registerRequest->headers->set('X-Agent-ID', $agentId);
        $registerRequest->headers->set('X-Timestamp', $timestamp);
        $registerRequest->headers->set('X-Nonce', $nonce);
        $registerRequest->headers->set('X-Signature', $signature);

        if (!$valid) { $this->expectException(\Symfony\Component\HttpKernel\Exception\BadRequestHttpException::class); }
        $registerResponse = $registrationController->register($registerRequest);
        $this->assertSame(201, $registerResponse->getStatusCode());
        self::assertSame($serviceUrl, $createdAgent->getServiceBaseUrl());
    }
}
