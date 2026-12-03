<?php

declare(strict_types=1);

namespace App\Module\Core\UI\Controller;

use App\Infrastructure\Http\RequestActor;
use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Repository\ApiTokenRepository;
use App\Security\ApiTokenIdentity;
use App\Security\ApiTokenScopes;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

final readonly class ApiAccessController
{
    public function __construct(
        private ApiTokenRepository $tokens,
        private EntityManagerInterface $em,
        private CsrfTokenManagerInterface $csrf,
        private ApiTokenScopes $scopes,
        private Environment $twig,
        private AuditLoggerInterface $audit,
    ) {
    }

    #[Route('/admin/api-access', name: 'admin_api_access', methods: ['GET'])]
    #[Route('/customer/api-access', name: 'customer_api_access', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->render($request, $this->owner($request));
    }

    #[Route('/admin/api-access', name: 'admin_api_access_create', methods: ['POST'])]
    #[Route('/customer/api-access', name: 'customer_api_access_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $owner = $this->owner($request);
        $this->validateCsrf($request, 'api-access-'.EntityIdentifier::require($owner->getId()));
        $name = trim($request->request->getString('name'));
        $rawScopes = $request->request->all()['scopes'] ?? [];
        $days = $request->request->getInt('expires_days', 30);
        $available = $this->scopes->available($owner);
        if ($name === '' || mb_strlen($name) > 190 || !is_array($rawScopes) || $rawScopes === [] || !in_array($days, [7, 30, 90, 365], true)) {
            return $this->render($request, $owner, error: 'api_access_invalid', status: 422);
        }
        $selected = [];
        foreach ($rawScopes as $scope) {
            if (!is_string($scope) || !isset($available[$scope])) {
                return $this->render($request, $owner, error: 'api_access_invalid', status: 422);
            }
            $selected[] = $scope;
        }
        if ($this->tokens->count(['customer' => $owner, 'revokedAt' => null]) >= 100) {
            return $this->render($request, $owner, error: 'api_access_limit', status: 422);
        }
        $raw = self::generateKey();
        $token = new ApiToken($owner, $name, $selected, substr($raw, 0, 12), hash('sha256', $raw), null, new \DateTimeImmutable('+'.$days.' days'));
        $this->em->persist($token);
        $this->audit->log($owner, 'api_token.created', ['name' => $name, 'scopes' => $token->getScopes()]);
        $this->em->flush();

        return $this->render($request, $owner, raw: $raw);
    }

    #[Route('/admin/api-access/{id}/revoke', name: 'admin_api_access_revoke', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[Route('/customer/api-access/{id}/revoke', name: 'customer_api_access_revoke', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function revoke(Request $request, int $id): Response
    {
        $owner = $this->owner($request);
        $this->validateCsrf($request, 'api-access-'.EntityIdentifier::require($owner->getId()));
        $token = $this->ownedToken($owner, $id);
        $token->revoke();
        $this->audit->log($owner, 'api_token.revoked', ['token_id' => $token->getId()]);
        $this->em->flush();
        $response = new RedirectResponse($owner->isAdmin() ? '/admin/api-access' : '/customer/api-access');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/admin/api-access/{id}/rotate', name: 'admin_api_access_rotate', requirements: ['id' => '[1-9]\d{0,9}'], methods: ['POST'])]
    #[Route('/customer/api-access/{id}/rotate', name: 'customer_api_access_rotate', requirements: ['id' => '[1-9]\d{0,9}'], methods: ['POST'])]
    public function rotate(Request $request, int $id): Response
    {
        $owner = $this->owner($request);
        $token = $this->ownedToken($owner, $id);
        // Tie the confirmation to the key shown in the form so an older tab cannot replace it again.
        $csrfId = 'api-access-rotate-'.$id.'-'.$token->getTokenPrefix();
        $this->validateCsrf($request, $csrfId);

        do {
            $raw = self::generateKey();
            $prefix = substr($raw, 0, 12);
        } while ($prefix === $token->getTokenPrefix());
        $hash = hash('sha256', $raw);
        $rotated = $this->em->wrapInTransaction(function () use ($owner, $token, $prefix, $hash): bool {
            if (!$this->tokens->rotateActive($token, $prefix, $hash, new \DateTimeImmutable())) {
                return false;
            }

            $this->audit->log($owner, 'api_token.rotated', ['token_id' => $token->getId()]);

            return true;
        });

        if (!$rotated) {
            $this->em->detach($token);

            return $this->render($request, $owner, error: 'api_access_rotate_unavailable', status: Response::HTTP_CONFLICT);
        }

        $this->csrf->removeToken($csrfId);

        return $this->render($request, $owner, raw: $raw);
    }

    private function ownedToken(User $owner, int $id): ApiToken
    {
        $token = $this->tokens->findOneBy(['id' => $id, 'customer' => $owner]);
        if ($token === null) {
            throw new NotFoundHttpException();
        }

        return $token;
    }

    private function owner(Request $request): User
    {
        if ($request->attributes->get(ApiTokenIdentity::ATTRIBUTE) instanceof ApiTokenIdentity) {
            throw new AccessDeniedHttpException('API credentials cannot manage credentials.');
        }
        $owner = RequestActor::user($request);
        $adminPath = str_starts_with($request->getPathInfo(), '/admin/');
        if ($owner === null || ($adminPath ? !$owner->isAdmin() : ($owner->getType() !== UserType::Customer || !$owner->isCustomerAccessEnabled()))) {
            throw new AccessDeniedHttpException();
        }

        return $owner;
    }

    private function validateCsrf(Request $request, string $tokenId): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken($tokenId, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    private static function generateKey(): string
    {
        return 'ewi_'.bin2hex(random_bytes(32));
    }

    private function render(Request $request, User $owner, ?string $raw = null, ?string $error = null, int $status = 200): Response
    {
        $response = new Response($this->twig->render('shared/api_access/index.html.twig', [
            'activeNav' => 'api-access', 'apiAccessAdmin' => $owner->isAdmin(), 'apiAccessOwner' => $owner,
            'apiAccessTokens' => $this->tokens->findBy(['customer' => $owner, 'revokedAt' => null], ['createdAt' => 'DESC'], 100),
            'apiAccessScopes' => $this->scopes->available($owner), 'apiAccessOperations' => $this->scopes->operations(), 'apiAccessRaw' => $raw, 'apiAccessError' => $error,
        ]), $status);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
