<?php

declare(strict_types=1);

namespace App\Security;

use App\Module\Core\Application\PortalLocale;
use App\Module\Core\Application\TraceContext;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Enum\UserType;
use App\Repository\ApiTokenRepository;
use Doctrine\DBAL\Exception as DatabaseException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ApiTokenSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private ApiTokenRepository $tokens,
        private ApiTokenScopes $scopes,
        private PortalAccessPolicy $portals,
        private TwoFactorPolicy $twoFactor,
        #[Autowire(service: 'limiter.api_credential')]
        private RateLimiterFactoryInterface $apiCredentialLimiter,
        private TraceContext $trace,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /** @return array<string, array{string, int}> */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        // RouterListener is 32; SessionGuard is 15. Reject before any session fallback.
        return [
            KernelEvents::REQUEST => ['authenticate', 16],
            KernelEvents::RESPONSE => ['onResponse', -18],
        ];
    }

    public function authenticate(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $header = $request->headers->get('Authorization', '');
        if (preg_match('/^\s*Bearer\s+ewi_/i', $header) !== 1) {
            return;
        }
        $request->attributes->set(ApiTokenIdentity::ATTRIBUTE, new ApiTokenIdentity(null));
        $request->attributes->remove('current_user');
        if (preg_match('/^(?i:Bearer) (ewi_[a-f0-9]{64})$/D', $header, $match) !== 1) {
            $this->deny($event, 401, 'API_TOKEN_INVALID');
            return;
        }
        $hash = hash('sha256', $match[1]);
        $token = $this->tokens->findOneBy(['tokenHash' => $hash]);
        $tokenId = $token?->getId();
        if (!$token instanceof ApiToken || $tokenId === null || !hash_equals($token->getTokenHash(), $hash)
            || $token->isRevoked() || $token->isExpired() || !$token->hasCurrentCredentials()
            || $token->getCustomer()->isEmailVerificationPending()) {
            $this->deny($event, 401, 'API_TOKEN_INVALID');
            return;
        }
        $owner = $token->getCustomer();
        $scope = $this->scopes->required($request->attributes->getString('_route'), $request->getMethod());
        if ($scope === null || !$this->scopes->allowsRole($owner, $scope) || !in_array($scope, $token->getScopes(), true)) {
            $this->deny($event, 403, 'API_TOKEN_SCOPE_DENIED');
            return;
        }
        if ((!$owner->isAdmin() && ($owner->getType() !== UserType::Customer || !$owner->isCustomerAccessEnabled())) || !$this->portals->isAllowed($owner, $request->getPathInfo())) {
            $this->deny($event, 403, 'FORBIDDEN');
            return;
        }
        if ($this->twoFactor->isRequired($owner) && !$owner->isTotpEnabled()) {
            $this->deny($event, 403, 'TWO_FACTOR_REQUIRED');
            return;
        }
        if (!$this->scopes->enabled($scope)) {
            $this->deny($event, 403, 'MODULE_DISABLED');
            return;
        }
        $limit = $this->apiCredentialLimiter->create('id:'.$tokenId)->consume();
        if (!$limit->isAccepted()) {
            $this->deny($event, 429, 'RATE_LIMITED');
            $event->getResponse()?->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));
            return;
        }
        $request->attributes->set(ApiTokenIdentity::ATTRIBUTE, new ApiTokenIdentity($token));
        // Existing session/portal, module and rental guards still execute.
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $identity = ApiTokenIdentity::fromRequest($event->getRequest());
        if ($identity === null) {
            return;
        }

        $response = $event->getResponse();
        $response->headers->set('Cache-Control', 'private, no-store');
        if (!$response->isSuccessful() || $identity->token === null || $identity->authenticatedHash === null) {
            return;
        }

        try {
            $this->tokens->recordSuccessfulUse($identity->token, $identity->authenticatedHash, new \DateTimeImmutable());
        } catch (DatabaseException $exception) {
            $this->logger->warning('api.credential_usage_update_failed', [
                'token_id' => $identity->token->getId(),
                'exception_class' => $exception::class,
            ]);
        }
    }

    private function deny(RequestEvent $event, int $status, string $code): void
    {
        $request = $event->getRequest();
        $requestId = $this->trace->requestId($request);
        $correlationId = $this->trace->correlationId($request);
        $messageKey = match ($code) {
            'API_TOKEN_INVALID' => 'api_access_error_token_invalid',
            'API_TOKEN_SCOPE_DENIED' => 'api_access_error_scope_denied',
            'MODULE_DISABLED' => 'portal_problem_module_disabled_message',
            'TWO_FACTOR_REQUIRED' => 'portal_problem_two_factor_required_message',
            'RATE_LIMITED' => 'portal_problem_rate_limited_message',
            default => 'portal_problem_forbidden_message',
        };
        $locale = PortalLocale::normalize($request->query->all()['lang'] ?? null)
            ?? PortalLocale::normalize($request->cookies->get('portal_language'))
            ?? $request->getLocale();
        $response = new JsonResponse([
            'ok' => false,
            'error_code' => $code,
            'message' => $this->translator->trans($messageKey, [], 'portal', $locale),
            'request_id' => $requestId,
            'correlation_id' => $correlationId,
        ], $status);
        $response->headers->set(TraceContext::REQUEST_HEADER, $requestId);
        $response->headers->set(TraceContext::CORRELATION_HEADER, $correlationId);
        $response->headers->set('Cache-Control', 'no-store');
        if ($status === 401) {
            $response->headers->set('WWW-Authenticate', 'Bearer');
        }
        $event->setResponse($response);
    }
}
