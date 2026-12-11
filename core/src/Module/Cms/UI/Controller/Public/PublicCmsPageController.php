<?php

declare(strict_types=1);

namespace App\Module\Cms\UI\Controller\Public;

use App\Module\Cms\Application\BlockRenderer\BlockRendererRegistry;
use App\Module\Cms\Application\CmsRenderingFlowResolver;
use App\Module\Cms\Application\CmsSettingsProvider;
use App\Module\Cms\Application\CmsServerBlocks;
use App\Module\Cms\Application\HomepageStatsProvider;
use App\Module\Cms\Application\PageResolver;
use App\Module\Cms\Application\ThemeResolver;
use App\Module\Cms\UI\Http\MaintenancePageResponseFactory;
use App\Module\Cms\Application\CmsSiteResolver;
use App\Module\Core\Domain\Entity\CmsBlock;
use App\Module\Core\Domain\Entity\CmsPage;
use App\Module\Core\Domain\Entity\Site;
use App\Module\Setup\Application\InstallerService;
use App\Repository\CmsBlockRepository;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PublicCmsPageController
{
    public function __construct(
        private readonly PageResolver $pageResolver,
        private readonly CmsBlockRepository $blockRepository,
        private readonly CmsSiteResolver $siteResolver,
        private readonly InstallerService $installerService,
        private readonly ThemeResolver $themeResolver,
        private readonly CmsRenderingFlowResolver $renderingFlowResolver,
        private readonly CmsSettingsProvider $settingsProvider,
        private readonly BlockRendererRegistry $blockRendererRegistry,
        private readonly MaintenancePageResponseFactory $maintenancePageResponseFactory,
        private readonly HomepageStatsProvider $homepageStatsProvider,
        private readonly CmsServerBlocks $serverBlocks,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/', name: 'public_cms_home', methods: ['GET'], priority: 20)]
    public function home(Request $request): Response
    {
        return $this->renderHomePage($request);
    }

    #[Route(
        path: '/{slug}',
        name: 'public_cms_page_slug',
        methods: ['GET'],
        requirements: ['slug' => '(?!login$|logout$|register$|2fa$|2fa_check$|admin$|admin/|api$|api/|system$|system/|assets$|assets/|_profiler$|_wdt$|install$)[a-z0-9][a-z0-9-]*'],
        priority: -100
    )]
    public function show(Request $request, string $slug): Response
    {
        return $this->renderPage($request, $slug);
    }

    private function renderHomePage(Request $request): Response
    {
        if (!$this->installerService->isLocked()) {
            return new RedirectResponse('/install');
        }

        $site = $this->siteResolver->resolve($request);
        if ($site === null) {
            return new Response($this->translator->trans('error_site_not_found'), Response::HTTP_NOT_FOUND);
        }

        $flow = $this->renderingFlowResolver->resolve($request, $site);
        $maintenance = $flow['maintenance'];
        if ($maintenance['active']) {
            return $this->maintenancePageResponseFactory->create($maintenance);
        }

        $page = $this->pageResolver->resolveHomePage($site);

        return $this->renderResolvedPage($site, $page, home: true);
    }

    private function renderPage(Request $request, string $slug): Response
    {
        if (!$this->installerService->isLocked()) {
            return new RedirectResponse('/install');
        }

        $site = $this->siteResolver->resolve($request);
        if ($site === null) {
            return new Response($this->translator->trans('error_site_not_found'), Response::HTTP_NOT_FOUND);
        }

        if ($this->pageResolver->isReservedSlug($slug)) {
            return new Response($this->translator->trans('error_not_found'), Response::HTTP_NOT_FOUND);
        }

        $flow = $this->renderingFlowResolver->resolve($request, $site);
        $maintenance = $flow['maintenance'];
        if ($maintenance['active']) {
            return $this->maintenancePageResponseFactory->create($maintenance);
        }

        $page = $this->pageResolver->resolvePublishedPage($site, $slug);
        if ($page === null) {
            return new Response($this->translator->trans('error_not_found'), Response::HTTP_NOT_FOUND);
        }

        return $this->renderResolvedPage($site, $page);
    }

    public function renderForPreview(CmsPage $page, string $theme): Response
    {
        return $this->renderResolvedPage($page->getSite(), $page, $theme);
    }

    private function renderResolvedPage(Site $site, ?CmsPage $page, ?string $previewTheme = null, bool $home = false): Response
    {
        $blocks = $page === null ? [] : $this->blockRepository->findBy(['page' => $page], ['sortOrder' => 'ASC']);
        $templateKey = $previewTheme ?? $this->themeResolver->resolveThemeKey($site);
        $slug = $page?->getSlug() ?? 'startseite';
        $home = $home || $slug === 'startseite';
        $template = $this->resolveTemplate($templateKey, $slug);
        $hasCommunityDashboard = $template === 'themes/nexus-gaming/pages/startseite.html.twig' && $page !== null;
        $showWelcome = $home && $blocks === [] && !$hasCommunityDashboard;

        $extraVars = $showWelcome ? [] : $this->resolveSlugExtras($site, $slug);

        return new Response($this->twig->render($showWelcome ? 'themes/site/starter_homepage.html.twig' : $template, array_merge([
            'page' => [
                'title' => $page?->getTitle() ?? $site->getName(),
                'id' => $page?->getId(),
                'slug' => $slug,
            ],
            'cms_is_homepage' => $home,
            'cms_site_name' => $site->getName(),
            'blocks' => $this->normalizeBlocks($blocks),
            'template_key' => $templateKey,
            'active_theme' => $templateKey,
            'cms_navigation' => $this->settingsProvider->getNavigationLinks($site),
            'cms_footer_links' => $this->settingsProvider->getFooterLinks($site),
            'cms_branding' => $this->settingsProvider->getBranding($site),
        ], $extraVars)));
    }

    /** @param CmsBlock[] $blocks */
    private function normalizeBlocks(array $blocks): array
    {
        $serverLists = [];

        return array_map(function (CmsBlock $block) use (&$serverLists): array {
            if (in_array($block->getType(), ['server_list', 'server_featured'], true)) {
                $key = hash('sha256', $block->getType().'|'.$block->getContent().'|'.json_encode($block->getPayloadJson(), JSON_THROW_ON_ERROR));

                return $serverLists[$key] ??= $this->serverBlocks->renderData($block);
            }

            return [
                'type' => $block->getType(),
                'html' => $this->blockRendererRegistry->render($block),
                'servers' => [],
                'settings' => ['show_players' => false, 'show_join_button' => false],
            ];
        }, $blocks);
    }

    private function resolveTemplate(string $templateKey, string $slug): string
    {
        $themeSlugTemplate = sprintf('themes/%s/pages/%s.html.twig', $templateKey, $slug);
        if ($this->templateExists($themeSlugTemplate)) {
            return $themeSlugTemplate;
        }

        $themeDefaultTemplate = sprintf('themes/%s/pages/default.html.twig', $templateKey);
        if ($this->templateExists($themeDefaultTemplate)) {
            return $themeDefaultTemplate;
        }

        return 'themes/minimal/pages/default.html.twig';
    }

    /** @return array<string, mixed> */
    private function resolveSlugExtras(Site $site, string $slug): array
    {
        return match ($slug) {
            'startseite' => $this->homepageStatsProvider->getTemplateVars($site),
            'impressum' => ['cms_impressum_content' => $this->settingsProvider->getImpressumContent($site)],
            'datenschutz' => ['cms_datenschutz_content' => $this->settingsProvider->getDatenschutzContent($site)],
            default => [],
        };
    }

    private function templateExists(string $template): bool
    {
        $loader = $this->twig->getLoader();

        return $loader->exists($template);
    }
}
