<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\UI\Controller\Public;

use App\Module\Cms\Application\CmsMaintenanceService;
use App\Module\Cms\Application\ThemeResolver;
use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\Contracts\CheckoutSelection;
use App\Module\Cms\Application\CmsSiteResolver;
use App\Module\Setup\Application\InstallerService;
use App\Repository\UserRepositoryInterface;
use App\Security\IdentifierHasher;
use App\Security\LoginCredentialVerifier;
use App\Security\LoginFinalizer;
use App\Security\PostLoginRedirectResolver;
use App\Security\TwoFactorPolicy;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PublicLoginController
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly LoginCredentialVerifier $credentialVerifier,
        private readonly LoginFinalizer $loginFinalizer,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly CmsSiteResolver $siteResolver,
        private readonly InstallerService $installerService,
        private readonly TwoFactorPolicy $twoFactorPolicy,
        private readonly PostLoginRedirectResolver $redirectResolver,
        private readonly CmsMaintenanceService $maintenanceService,
        private readonly ThemeResolver $themeResolver,
        private readonly AppSettingsServiceInterface $appSettings,
        private readonly IdentifierHasher $identifierHasher,
        #[Autowire(service: 'limiter.public_login_ip')]
        private readonly RateLimiterFactory $loginIpLimiter,
        #[Autowire(service: 'limiter.public_login_identifier')]
        private readonly RateLimiterFactory $loginIdentifierLimiter,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
        private readonly CheckoutSelection $checkout,
    ) {
    }

    #[Route(path: '/login', name: 'public_login', methods: ['GET', 'POST'])]
    public function login(Request $request): Response
    {
        if (!$this->installerService->isLocked()) {
            return new RedirectResponse('/install');
        }

        $site = $this->siteResolver->resolve($request);
        if ($site === null) {
            return new Response($this->translator->trans('error_site_not_found'), Response::HTTP_NOT_FOUND);
        }

        $maintenance = $this->maintenanceService->resolve($request, $site);

        $form = ['email' => ''];
        $errors = [];
        $status = Response::HTTP_OK;
        $retryAfter = null;
        $target = PostLoginRedirectResolver::localTarget($request->request->all()['target'] ?? $request->query->all()['target'] ?? null);

        if ($request->isMethod('POST')) {
            $email = trim((string) $request->request->get('email', ''));
            $password = (string) $request->request->get('password', '');
            $form['email'] = $email;

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Enter a valid email address.';
            }

            if ($password === '') {
                $errors[] = 'Enter your password.';
            }

            $ipAddress = $request->getClientIp() ?? 'public';
            $identifier = $email !== '' ? mb_strtolower($email) : 'unknown';
            $identifierHash = $this->identifierHasher->hash($identifier);

            $ipLimit = $this->loginIpLimiter->create($ipAddress)->consume(1);
            $idLimit = $this->loginIdentifierLimiter->create($identifier)->consume(1);
            if (!$ipLimit->isAccepted() || !$idLimit->isAccepted()) {
                $status = Response::HTTP_TOO_MANY_REQUESTS;
                $errors = ['Unable to sign in. Please try again later.'];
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
                    'reason' => 'rate_limited',
                    'context' => 'public_login',
                ]);
            }

            if ($errors === []) {
                $user = $this->users->findOneByEmail($email);
                if (!$this->credentialVerifier->isValid($user, $password) || $user === null) {
                    $status = Response::HTTP_UNAUTHORIZED;
                    $errors[] = 'Invalid credentials.';
                    $this->auditLogger->log($user, 'auth.login_failed', [
                        'channel' => 'auth',
                        'ip_address' => $ipAddress,
                        'identifier_hash' => $identifierHash,
                        'reason' => 'invalid_credentials',
                        'context' => 'public_login',
                    ]);
                } elseif ($user->isEmailVerificationPending()) {
                    $status = Response::HTTP_FORBIDDEN;
                    $errors[] = $this->translator->trans('registration_email_pending', [], 'portal');
                } else {
                    $requiresTwoFactor = $this->twoFactorPolicy->isRequired($user);
                    if ($user->isTotpEnabled()) {
                        $session = $request->getSession();
                        $session->set('auth_pending_user_id', $user->getId());
                        $session->set('auth_pending_since', time());
                        $session->set('auth_pending_credentials_version', $user->getCredentialsVersion());
                        $session->set('auth_pending_target_path', $target ?? PostLoginRedirectResolver::localTarget($session->get(PostLoginRedirectResolver::SESSION_TARGET_KEY)));
                        $session->remove('auth_2fa_attempts');
                        $session->remove('auth_2fa_locked_until');

                        return new RedirectResponse('/2fa');
                    }

                    if ($requiresTwoFactor) {
                        $redirectPath = $user->isAdmin() ? '/admin/profile' : '/account/security';

                        return $this->loginFinalizer->finalizeLogin($request, $user, $redirectPath, 'public_login');
                    }

                    $redirectPath = $this->redirectResolver->resolve($user, $request);

                    return $this->loginFinalizer->finalizeLogin($request, $user, $redirectPath, 'public_login');
                }
            } elseif ($status === Response::HTTP_OK) {
                $status = Response::HTTP_BAD_REQUEST;
            }
        }

        $templateKey = $this->themeResolver->resolveThemeKey($site);
        $registrationAllowed = !$maintenance['active'] && $this->appSettings->isRegistrationEnabled();
        $registrationTarget = $this->checkout->registrationTarget($request, $target);
        $session = $request->getSession();
        $feedback = $session instanceof FlashBagAwareSessionInterface ? $session->getFlashBag()->get('registration_feedback') : [];

        $response = new Response($this->twig->render($this->resolveLoginTemplate($templateKey), [
            'form' => $form,
            'errors' => $errors,
            'siteName' => $site->getName(),
            'registrationAllowed' => $registrationAllowed,
            'loginTarget' => $target ?? '',
            'registrationTarget' => $registrationTarget,
            'loginFeedback' => $feedback,
            'template_key' => $templateKey,
            'active_theme' => $templateKey,
        ]), $status, ['Cache-Control' => 'private, no-store']);

        if ($retryAfter !== null) {
            $seconds = max(1, $retryAfter->getTimestamp() - time());
            $response->headers->set('Retry-After', (string) $seconds);
        }

        return $response;
    }

    private function resolveLoginTemplate(string $templateKey): string
    {
        $themeTemplate = sprintf('themes/%s/auth/login.html.twig', $templateKey);
        if ($this->templateExists($themeTemplate)) {
            return $themeTemplate;
        }

        return 'themes/minimal/auth/login.html.twig';
    }

    private function templateExists(string $template): bool
    {
        $loader = $this->twig->getLoader();

        return $loader->exists($template);
    }
}
