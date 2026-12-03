<?php

declare(strict_types=1);

namespace App\Extension\Twig;

use App\Infrastructure\Http\RequestActor;
use App\Module\Cms\Application\ThemeResolver;
use App\Module\Core\Application\AgentReleaseChecker;
use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\CookieConsentService;
use App\Module\Core\Application\CookieCatalogProvider;
use App\Module\Core\Application\ModuleRegistry;
use App\Module\Core\Application\PortalLocale;
use App\Module\Cms\Application\CmsSiteResolver;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Setup\Application\WebinterfaceUpdateService;
use App\Repository\AgentRepositoryInterface;
use App\Repository\NotificationRepository;
use App\Security\AdminGroupPolicy;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class PortalContextTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly NotificationRepository $notificationRepository,
        private readonly WebinterfaceUpdateService $webinterfaceUpdateService,
        private readonly AgentRepositoryInterface $agentRepository,
        private readonly AgentReleaseChecker $agentReleaseChecker,
        private readonly AppSettingsServiceInterface $appSettingsService,
        private readonly TranslatorInterface $translator,
        private readonly CookieConsentService $cookieConsentService,
        private readonly ThemeResolver $themeResolver,
        private readonly CmsSiteResolver $siteResolver,
        private readonly CookieCatalogProvider $cookieCatalog,
        private readonly ModuleRegistry $modules,
    ) {
    }

    #[\Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('current_user', [$this, 'currentUser']),
            new TwigFunction('admin_group_can', [$this, 'adminGroupCan']),
            new TwigFunction('admin_group_navigation', [$this, 'adminGroupNavigation']),
            new TwigFunction('admin_update_status', [$this, 'adminUpdateStatus']),
            new TwigFunction('page_locale', [$this, 'pageLocale']),
            new TwigFunction('unread_notifications', [$this, 'unreadNotifications']),
            new TwigFunction('t', [$this, 'translate']),
            new TwigFunction('app_setting', [$this, 'appSetting']),
            new TwigFunction('app_settings', [$this, 'appSettings']),
            new TwigFunction('cookie_consent', [$this, 'cookieConsent']),
            new TwigFunction('cookie_catalog', [$this, 'cookieCatalog']),
            new TwigFunction('cookie_has_consent', [$this, 'cookieHasConsent']),
            new TwigFunction('cookie_consent_cookie_name', [$this, 'cookieConsentCookieName']),
            new TwigFunction('cookie_consent_version', [$this, 'cookieConsentVersion']),
            new TwigFunction('active_theme', [$this, 'activeTheme']),
            new TwigFunction('cms_themes', [$this, 'cmsThemes']),
        ];
    }

    public function activeTheme(): string
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return 'minimal';
        }

        $site = $this->siteResolver->resolve($request);
        if ($site === null) {
            return 'minimal';
        }

        return $this->themeResolver->resolveThemeKey($site);
    }

    /** @return list<string> */
    public function cmsThemes(): array
    {
        return $this->themeResolver->supportedThemes();
    }

    public function currentUser(): ?User
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request?->attributes->get('_cms_preview') === true) {
            return null;
        }
        $actor = RequestActor::user($request);

        return $actor instanceof User ? $actor : null;
    }

    public function pageLocale(): string
    {
        $request = $this->requestStack->getCurrentRequest();
        $locale = $request?->getLocale();

        return PortalLocale::normalize($locale) ?? PortalLocale::DEFAULT;
    }

    public function adminGroupCan(string $route, string $method = 'GET'): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        $user = RequestActor::user($request);
        if ($request === null || $user === null) {
            return false;
        }

        return $user->isAdmin() || ($user->getType() === UserType::AdminStaff
            && AdminGroupPolicy::can($request, $route, $method));
    }

    /** @return array<string, array{key: string, label: string, icon: string, module: ?string}> */
    public function adminGroupNavigation(): array
    {
        $request = $this->requestStack->getCurrentRequest();
        $user = RequestActor::user($request);
        if ($request === null || $user === null || $user->getType() !== UserType::AdminStaff) {
            return [];
        }

        $links = [];
        foreach (AdminGroupPolicy::navigation() as $route => $item) {
            if (AdminGroupPolicy::can($request, $route) && ($item['module'] === null || $this->modules->isEnabled($item['module']))) {
                $links[$route] = $item;
            }
        }

        return $links;
    }

    public function unreadNotifications(): int
    {
        $request = $this->requestStack->getCurrentRequest();
        $actor = RequestActor::user($request);

        if (!$actor instanceof User) {
            return 0;
        }

        return $this->notificationRepository->findUnreadCount($actor);
    }

    /**
     * @return array{coreUpdateAvailable: bool, agentUpdates: int, hasUpdates: bool}|null
     */
    public function adminUpdateStatus(): ?array
    {
        $request = $this->requestStack->getCurrentRequest();
        $actor = RequestActor::user($request);

        if (!$actor instanceof User || !$actor->isAdmin()) {
            return null;
        }

        $coreStatus = $this->webinterfaceUpdateService->checkForUpdate();
        $coreUpdateAvailable = $coreStatus->updateAvailable === true;

        $latestVersion = $this->agentReleaseChecker->getLatestVersion();
        $agentUpdates = 0;
        if ($latestVersion !== null && $latestVersion !== '') {
            $agents = $this->agentRepository->findBy([], ['updatedAt' => 'DESC']);
            foreach ($agents as $agent) {
                if ($this->agentReleaseChecker->isUpdateAvailable($agent->getLastHeartbeatVersion(), $latestVersion)) {
                    $agentUpdates++;
                }
            }
        }

        return [
            'coreUpdateAvailable' => $coreUpdateAvailable,
            'agentUpdates' => $agentUpdates,
            'hasUpdates' => $coreUpdateAvailable || $agentUpdates > 0,
        ];
    }

    public function translate(string $key, ?string $locale = null): string
    {
        $resolvedLocale = $locale ?? $this->pageLocale();

        return $this->translator->trans($key, [], 'portal', $resolvedLocale);
    }


    /** @return array{version:int, necessary:bool, statistics:bool, marketing:bool}|null */
    public function cookieConsent(): ?array
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return null;
        }

        return $this->cookieConsentService->readFromRequest($request);
    }

    public function cookieHasConsent(string $category): bool
    {
        if ($category === 'necessary') {
            return true;
        }

        $consent = $this->cookieConsent();
        if ($consent === null) {
            return false;
        }

        return match ($category) {
            'statistics' => $consent['statistics'],
            'marketing' => $consent['marketing'],
            default => false,
        };
    }

    /** @return list<array{name:string,purpose:string,category:string,duration:string,provider:string}> */
    public function cookieCatalog(): array
    {
        return $this->cookieCatalog->all();
    }

    public function cookieConsentCookieName(): string
    {
        return CookieConsentService::COOKIE_NAME;
    }

    public function cookieConsentVersion(): int
    {
        return CookieConsentService::VERSION;
    }

    public function appSetting(string $key, mixed $default = null): mixed
    {
        $settings = $this->appSettingsService->getSettings();

        return $settings[$key] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function appSettings(): array
    {
        return $this->appSettingsService->getSettings();
    }
}
