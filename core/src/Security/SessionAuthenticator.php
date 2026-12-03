<?php

declare(strict_types=1);

namespace App\Security;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\UserSession;
use App\Repository\UserSessionRepository;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

final class SessionAuthenticator
{
    public const ADMIN_SESSION_COOKIE = 'easywi_session';
    public const CUSTOMER_SESSION_COOKIE = 'easywi_customer_session';

    public function __construct(
        private readonly UserSessionRepository $sessionRepository,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly EntityManagerInterface $entityManager,
        private readonly AppSettingsServiceInterface $settingsService,
    ) {
    }

    public function authenticate(Request $request): ?User
    {
        $apiIdentity = ApiTokenIdentity::fromRequest($request);
        if ($apiIdentity instanceof ApiTokenIdentity) {
            return $apiIdentity->token?->getCustomer();
        }
        $path = $request->getPathInfo();
        $token = $this->extractBearerToken($request);
        $candidateTokens = [];
        if ($token !== null) {
            $candidateTokens[] = $token;
        } else {
            if (!$this->isAdminPath($path) && !$this->isResellerPath($path)) {
                $customerToken = $this->extractCookieToken($request, self::CUSTOMER_SESSION_COOKIE);
                if ($customerToken !== null) {
                    $candidateTokens[] = $customerToken;
                }
            }

            $adminToken = $this->extractCookieToken($request, self::ADMIN_SESSION_COOKIE);
            if ($adminToken !== null) {
                $candidateTokens[] = $adminToken;
            }
        }

        if ($candidateTokens === []) {
            return null;
        }

        $session = null;
        foreach (array_unique($candidateTokens) as $candidateToken) {
            $tokenHash = hash('sha256', $candidateToken);
            try {
                $session = $this->sessionRepository->findActiveByTokenHash($tokenHash);
            } catch (TableNotFoundException) {
                return null;
            }

            if ($session !== null) {
                break;
            }
        }

        if ($session === null || $session->getUser()->isEmailVerificationPending()) {
            return null;
        }

        $now = new \DateTimeImmutable();
        $reason = $this->terminationReason($session, $now);
        if ($reason !== null) {
            $session->revoke();
            $this->entityManager->persist($session);
            $this->auditLogger->log($session->getUser(), 'logout', [
                'session_id' => $session->getId(),
                'reason' => $reason,
            ]);
            $this->entityManager->flush();

            return null;
        }

        $session->setLastUsedAt($now);
        $this->entityManager->persist($session);
        $this->entityManager->flush();

        return $session->getUser();
    }

    /** A role that cannot access the current route can still share this browser session. */
    public function hasBrowserLogin(Request $request): bool
    {
        $now = new \DateTimeImmutable();
        foreach ([self::ADMIN_SESSION_COOKIE, self::CUSTOMER_SESSION_COOKIE] as $cookieName) {
            $token = $this->extractCookieToken($request, $cookieName);
            if ($token === null) {
                continue;
            }

            try {
                $session = $this->sessionRepository->findActiveByTokenHash(hash('sha256', $token));
            } catch (TableNotFoundException) {
                return false;
            }

            if ($session !== null && !$session->getUser()->isEmailVerificationPending() && $this->terminationReason($session, $now) === null) {
                return true;
            }
        }

        return false;
    }

    private function terminationReason(UserSession $session, \DateTimeImmutable $now): ?string
    {
        $user = $session->getUser();
        if ($user->isCustomerSubaccount() && !$user->isCustomerAccessEnabled()) {
            return 'customer_subaccount_disabled';
        }
        $idleMinutes = $this->settingsService->getSessionIdleTimeoutMinutes();
        $lastUsed = $session->getLastUsedAt() ?? $session->getCreatedAt();
        if ($idleMinutes > 0 && $lastUsed <= $now->modify(sprintf('-%d minutes', $idleMinutes))) {
            return 'idle_timeout';
        }
        if ($session->getCredentialsVersion() !== $user->getCredentialsVersion()) {
            return 'credentials_version_mismatch';
        }
        $absoluteMinutes = $this->settingsService->getSessionAbsoluteTimeoutMinutes();
        if ($absoluteMinutes > 0 && $session->getCreatedAt() <= $now->modify(sprintf('-%d minutes', $absoluteMinutes))) {
            return 'absolute_timeout';
        }

        return null;
    }

    private function extractBearerToken(Request $request): ?string
    {
        $header = $request->headers->get('Authorization');
        if ($header === null) {
            return null;
        }

        if (!str_starts_with($header, 'Bearer ')) {
            return null;
        }

        $token = trim(substr($header, 7));
        return $token !== '' ? $token : null;
    }

    private function extractCookieToken(Request $request, string $cookieName): ?string
    {
        $token = $request->cookies->get($cookieName);
        if (!is_string($token)) {
            return null;
        }

        $token = trim($token);
        return $token !== '' ? $token : null;
    }

    private function isAdminPath(string $path): bool
    {
        return str_starts_with($path, '/admin')
            || str_starts_with($path, '/api/admin')
            || str_starts_with($path, '/api/v1/admin');
    }

    private function isResellerPath(string $path): bool
    {
        return str_starts_with($path, '/reseller')
            || str_starts_with($path, '/api/reseller')
            || str_starts_with($path, '/api/v1/reseller');
    }
}
