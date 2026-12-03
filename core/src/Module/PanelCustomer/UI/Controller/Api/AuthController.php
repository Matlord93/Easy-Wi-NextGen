<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\UI\Controller\Api;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\SecretsCryptoInterface;
use App\Module\Core\Application\TwoFactorService;
use App\Module\Core\Domain\Entity\UserSession;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Setup\Application\InstallerService;
use App\Repository\UserRepositoryInterface;
use App\Security\IdentifierHasher;
use App\Security\LoginCredentialVerifier;
use App\Security\SessionTokenGenerator;
use App\Security\TwoFactorPolicy;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AuthController
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly LoginCredentialVerifier $credentialVerifier,
        private readonly SessionTokenGenerator $tokenGenerator,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly AppSettingsServiceInterface $settingsService,
        private readonly EntityManagerInterface $entityManager,
        private readonly InstallerService $installerService,
        private readonly TwoFactorService $twoFactorService,
        private readonly SecretsCryptoInterface $secretsCrypto,
        private readonly TwoFactorPolicy $twoFactorPolicy,
        private readonly IdentifierHasher $identifierHasher,
        #[Autowire(service: 'limiter.public_login_ip')]
        private readonly RateLimiterFactory $loginIpLimiter,
        #[Autowire(service: 'limiter.public_login_identifier')]
        private readonly RateLimiterFactory $loginIdentifierLimiter,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/api/auth/login', name: 'auth_login', methods: ['POST'])]
    #[Route(path: '/api/v1/auth/login', name: 'auth_login_v1', methods: ['POST'])]
    public function login(Request $request): JsonResponse
    {
        if (!$this->installerService->isLocked()) {
            return new JsonResponse(['error' => $this->translator->trans('error_installation_incomplete')], JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }

        $payload = $request->toArray();
        $email = (string) ($payload['email'] ?? '');
        $password = (string) ($payload['password'] ?? '');
        $otp = trim((string) ($payload['otp'] ?? ''));
        $recoveryCode = trim((string) ($payload['recovery_code'] ?? ''));

        $ipAddress = $request->getClientIp() ?? 'api';
        $identifier = $email !== '' ? mb_strtolower($email) : 'unknown';
        $identifierHash = $this->identifierHasher->hash($identifier);
        $retryAfter = null;

        $ipLimit = $this->loginIpLimiter->create($ipAddress)->consume(1);
        $idLimit = $this->loginIdentifierLimiter->create($identifier)->consume(1);
        if (!$ipLimit->isAccepted() || !$idLimit->isAccepted()) {
            foreach ([$ipLimit, $idLimit] as $limit) {
                if (!$limit->isAccepted()) {
                    if ($retryAfter === null || $limit->getRetryAfter() > $retryAfter) {
                        $retryAfter = $limit->getRetryAfter();
                    }
                }
            }

            $this->auditLogger->log(null, 'auth.login_failed', [
                'channel' => 'auth',
                'ip_address' => $ipAddress,
                'identifier_hash' => $identifierHash,
                'context' => 'api_login',
                'reason' => 'rate_limited',
                'retry_after' => $retryAfter?->format(DATE_ATOM),
            ]);

            $response = new JsonResponse(['error' => $this->translator->trans('error_too_many_login')], JsonResponse::HTTP_TOO_MANY_REQUESTS);
            if ($retryAfter !== null) {
                $seconds = max(1, $retryAfter->getTimestamp() - time());
                $response->headers->set('Retry-After', (string) $seconds);
            }

            return $response;
        }

        if ($email === '' || $password === '') {
            return new JsonResponse(['error' => $this->translator->trans('Invalid credentials.', [], 'security')], JsonResponse::HTTP_UNAUTHORIZED);
        }

        $user = $this->users->findOneByEmail($email);
        if (!$this->credentialVerifier->isValid($user, $password) || $user === null) {
            $this->auditLogger->log($user, 'auth.login_failed', [
                'channel' => 'auth',
                'ip_address' => $ipAddress,
                'identifier_hash' => $identifierHash,
                'reason' => 'invalid_credentials',
                'context' => 'api_login',
            ]);

            return new JsonResponse(['error' => $this->translator->trans('Invalid credentials.', [], 'security')], JsonResponse::HTTP_UNAUTHORIZED);
        }

        if ($user->isEmailVerificationPending()) {
            return new JsonResponse(['error' => $this->translator->trans('registration_email_pending', [], 'portal'), 'code' => 'EMAIL_VERIFICATION_REQUIRED'], JsonResponse::HTTP_FORBIDDEN);
        }
        if ($user->getType() === UserType::AdminStaff || $user->isCustomerSubaccount()) {
            $this->auditLogger->log($user, 'auth.login_failed', [
                'channel' => 'auth',
                'ip_address' => $ipAddress,
                'identifier_hash' => $identifierHash,
                'context' => 'api_login',
                'reason' => 'browser_login_required',
            ]);
            $this->entityManager->flush();

            return new JsonResponse([
                'error' => $this->translator->trans(
                    $user->isCustomerSubaccount() ? 'customer_subaccount_browser_login_required' : 'admin_staff_browser_login_required',
                    domain: 'portal',
                ),
                'code' => 'BROWSER_LOGIN_REQUIRED',
            ], JsonResponse::HTTP_FORBIDDEN, ['Cache-Control' => 'private, no-store']);
        }
        $requiresTwoFactor = $this->twoFactorPolicy->isRequired($user);
        if ($requiresTwoFactor && !$user->isTotpEnabled()) {
            $this->auditLogger->log($user, 'auth.login.enrollment_required', [
                'user_id' => $user->getId(),
                'context' => 'api_login',
            ]);

            return new JsonResponse(['error' => $this->translator->trans('error_2fa_enrollment_required')], JsonResponse::HTTP_FORBIDDEN);
        }

        if ($user->isTotpEnabled()) {
            $secret = $user->getTotpSecret($this->secretsCrypto);
            if ($secret === null) {
                return new JsonResponse(['error' => $this->translator->trans('error_2fa_not_configured')], JsonResponse::HTTP_FORBIDDEN);
            }

            if ($otp === '' && $recoveryCode === '') {
                $this->auditLogger->log($user, 'auth.login_failed', [
                    'channel' => 'auth',
                    'ip_address' => $ipAddress,
                    'identifier_hash' => $identifierHash,
                    'reason' => 'two_factor_missing',
                    'context' => 'api_login',
                ]);

                return new JsonResponse(['error' => $this->translator->trans('error_2fa_required')], JsonResponse::HTTP_UNAUTHORIZED);
            }

            $recoveryIndex = null;
            $valid = $otp !== '' && $this->twoFactorService->verifyCode($secret, $otp);
            if (!$valid && $recoveryCode !== '') {
                $recoveryIndex = $this->twoFactorService->verifyRecoveryCode($recoveryCode, $user->getTotpRecoveryCodes());
                $valid = $recoveryIndex !== null;
            }

            if (!$valid) {
                $this->auditLogger->log($user, '2fa_challenge_failed', [
                    'channel' => 'auth',
                    'ip_address' => $ipAddress,
                    'identifier_hash' => $identifierHash,
                    'reason' => 'two_factor_failed',
                    'context' => 'api_login',
                ]);

                return new JsonResponse(['error' => $this->translator->trans('error_invalid_code')], JsonResponse::HTTP_UNAUTHORIZED);
            }

            if ($recoveryIndex !== null) {
                $codes = $user->getTotpRecoveryCodes();
                unset($codes[$recoveryIndex]);
                $user->setTotpRecoveryCodes(array_values($codes));

                $this->auditLogger->log($user, 'auth.login.recovery_used', [
                    'user_id' => $user->getId(),
                    'context' => 'api_login',
                ]);
            }
        }

        $token = $this->tokenGenerator->generateToken();
        $session = new UserSession($user, $this->tokenGenerator->hashToken($token));
        $session->setExpiresAt((new \DateTimeImmutable())->modify(sprintf('+%d minutes', $this->settingsService->getSessionAbsoluteTimeoutMinutes())));
        $session->setLastUsedAt(new \DateTimeImmutable());

        $this->entityManager->persist($session);
        $this->auditLogger->log($user, 'session.created', [
            'user_id' => $user->getId(),
            'context' => 'api_login',
        ]);
        $this->auditLogger->log($user, 'auth.login_success', [
            'channel' => 'auth',
            'ip_address' => $ipAddress,
            'identifier_hash' => $identifierHash,
            'context' => 'api_login',
        ]);

        $this->entityManager->flush();

        return new JsonResponse([
            'token' => $token,
            'user' => [
                'id' => $user->getId(),
                'email' => $user->getEmail(),
                'type' => $user->getType()->value,
            ],
        ]);
    }
}
