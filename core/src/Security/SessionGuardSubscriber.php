<?php

declare(strict_types=1);

namespace App\Security;

use App\Module\Setup\Application\InstallerService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class SessionGuardSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly SessionAuthenticator $sessionAuthenticator,
        private readonly PortalAccessPolicy $portalAccessPolicy,
        private readonly InstallerService $installerService,
        private readonly TwoFactorPolicy $twoFactorPolicy,
        private readonly PortalAccessResponse $responses,
    ) {
    }

    /** @return array{'kernel.request': array{0: string, 1: int}} */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 15],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        if (!$this->installerService->isLocked()) {
            return;
        }

        $request = $event->getRequest();
        $path = $this->normalizePath($request->getPathInfo());
        $isPublic = $this->isPublicPath($path) || $this->isPublicRoute($request->attributes->get('_route'));
        $requiresSession = $this->requiresSession($path);

        if ($isPublic || !$requiresSession) {
            $user = $this->sessionAuthenticator->authenticate($request);
            if ($user !== null) {
                $request->attributes->set('current_user', $user);
            } elseif ($path !== '/logout') {
                $this->invalidateExpiredBrowserSession($request);
            }
            return;
        }

        $user = $this->sessionAuthenticator->authenticate($request);
        if ($user === null) {
            $response = $this->responses->signIn($request);
            $this->invalidateExpiredBrowserSession($request);
            $event->setResponse($response);
            return;
        }

        $request->attributes->set('current_user', $user);

        if (!$this->portalAccessPolicy->isAllowed($user, $path)) {
            $event->setResponse($this->responses->problem($request, Response::HTTP_FORBIDDEN, 'forbidden', '/login'));
            return;
        }

        if ($this->twoFactorPolicy->isRequired($user) && !$user->isTotpEnabled()) {
            if ($this->isTwoFactorEnrollmentPath($path)) {
                return;
            }

            $event->setResponse($this->responses->problem($request, Response::HTTP_FORBIDDEN, 'two_factor_required', $user->isAdmin() ? '/admin/profile' : '/account/security'));
            return;
        }
    }

    private function invalidateExpiredBrowserSession(Request $request): void
    {
        if ($request->headers->has('Authorization') || $request->attributes->getBoolean('_stateless') || !$request->hasPreviousSession()) {
            return;
        }

        if ($request->getSession()->has('last_login_at') && !$this->sessionAuthenticator->hasBrowserLogin($request)) {
            BrowserSession::invalidate($request);
        }
    }

    private function requiresSession(string $path): bool
    {
        if (str_starts_with($path, '/api/')) {
            return true;
        }

        return $this->isUiRoute($path);
    }

    private function isPublicPath(string $path): bool
    {
        return str_starts_with($path, '/api/auth/')
            || str_starts_with($path, '/api/v1/auth/')
            || str_starts_with($path, '/agent/')
            || str_starts_with($path, '/api/v1/agent/')
            || $path === '/'
            || str_starts_with($path, '/install')
            || $path === '/logout'
            || $path === '/login'
            || $path === '/session-expired'
            || $path === '/2fa'
            || $path === '/2fa_check'
            || $path === '/2fa/qr'
            || $path === '/profile/security'
            || str_starts_with($path, '/profile/security/')
            || $path === '/register'
            || $path === '/register/verify'
            || $path === '/contact'
            || $path === '/kontakt'
            || $path === '/status'
            || $path === '/changelog'
            || $path === '/downloads'
            || $path === '/blog'
            || str_starts_with($path, '/blog/')
            || str_starts_with($path, '/docs')
            || str_starts_with($path, '/servers')
            || str_starts_with($path, '/pages/')
            || str_starts_with($path, '/viewer/')
            || str_starts_with($path, '/_')
            || str_starts_with($path, '/assets/')
            || str_starts_with($path, '/css/')
            || str_starts_with($path, '/js/')
            || str_starts_with($path, '/images/');
    }

    private function isPublicRoute(mixed $routeName): bool
    {
        if (!is_string($routeName)) {
            return false;
        }

        return $routeName === 'payment_webhook'
            || $routeName === 'payment_paypal_return'
            || str_starts_with($routeName, 'public_cms_')
            || str_starts_with($routeName, 'public_forum_')
            || str_starts_with($routeName, 'public_cookie_')
            || str_starts_with($routeName, 'public_robots')
            || str_starts_with($routeName, 'public_sitemap')
            || $routeName === 'public_theme_preview'
            || $routeName === 'public_kontakt';
    }

    private function isUiRoute(string $path): bool
    {
        return !str_starts_with($path, '/api/');
    }

    private function isTwoFactorEnrollmentPath(string $path): bool
    {
        return $path === '/profile/security'
            || str_starts_with($path, '/profile/security/')
            || $path === '/account/security'
            || str_starts_with($path, '/account/security/')
            || $path === '/admin/profile'
            || str_starts_with($path, '/admin/profile/')
            || $path === '/logout';
    }

    private function normalizePath(string $path): string
    {
        if ($path === '/') {
            return $path;
        }

        return rtrim($path, '/');
    }
}
