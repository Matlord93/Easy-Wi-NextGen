<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\UI\Controller\Public;

use App\Infrastructure\Http\RequestActor;
use App\Module\Cms\Application\CmsSettingsProvider;
use App\Module\Cms\Application\CmsSiteResolver;
use App\Module\Cms\Application\ThemeResolver;
use App\Module\Core\Application\ChangelogFetcher;
use App\Module\Core\Application\ChangelogNotes;
use App\Module\Core\Application\ModuleRegistry;
use App\Module\Core\Application\PanelChangelog;
use App\Module\Core\Domain\Entity\ChangelogEntry;
use App\Module\Core\Update\ReleaseVersion;
use App\Repository\ChangelogEntryRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @psalm-import-type ChangelogBlock from ChangelogNotes
 * @psalm-type PageEntry = array{title: string, version: ?string, content: string, published_at: ?\DateTimeImmutable, source: string, blocks: list<ChangelogBlock>}
 */
final class PublicChangelogController
{
    public function __construct(
        private readonly ChangelogEntryRepository $changelogRepository,
        private readonly ChangelogFetcher $changelogFetcher,
        private readonly PanelChangelog $panelChangelog,
        private readonly CmsSiteResolver $siteResolver,
        private readonly ThemeResolver $themeResolver,
        private readonly CmsSettingsProvider $cmsSettings,
        private readonly ModuleRegistry $modules,
        #[Autowire(service: 'limiter.public_changelog')]
        private readonly RateLimiterFactory $changelogLimiter,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/changelog', name: 'public_changelog', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $limiter = $this->changelogLimiter->create($request->getClientIp() ?? 'public');
        $limit = $limiter->consume(1);
        if (!$limit->isAccepted()) {
            $response = new Response('Too Many Requests.', Response::HTTP_TOO_MANY_REQUESTS);
            $retryAfter = $limit->getRetryAfter();
            $seconds = max(1, $retryAfter->getTimestamp() - time());
            $response->headers->set('Retry-After', (string) $seconds);

            return $response;
        }

        $site = $this->siteResolver->resolve($request);
        if ($site === null) {
            return new Response($this->translator->trans('error_site_not_found'), Response::HTTP_NOT_FOUND);
        }

        $bundled = $this->panelChangelog->entries();
        $releaseEntries = $bundled === []
            ? $this->normalizeReleaseEntries($this->changelogFetcher->getReleases())
            : array_map(static fn (array $section): array => $section + [
                'title' => '',
                'source' => 'project',
                'blocks' => ChangelogNotes::blocks($section['content']),
            ], $bundled);
        $versions = [];
        foreach ($releaseEntries as $entry) {
            $version = ReleaseVersion::normalize($entry['version']);
            if ($version !== null) {
                $versions[$version] = true;
            }
        }

        $manualEntries = $this->changelogRepository->findVisiblePublicBySite($site->getId() ?? 0);
        $entries = array_merge($releaseEntries, $this->normalizeManualEntries($manualEntries, $versions));
        usort($entries, static function (array $left, array $right): int {
            $leftDate = $left['published_at'];
            $rightDate = $right['published_at'];

            if (!$leftDate instanceof \DateTimeImmutable && !$rightDate instanceof \DateTimeImmutable) {
                return 0;
            }
            if (!$leftDate instanceof \DateTimeImmutable) {
                return 1;
            }
            if (!$rightDate instanceof \DateTimeImmutable) {
                return -1;
            }

            return $rightDate->getTimestamp() <=> $leftDate->getTimestamp();
        });

        $cmsEnabled = $this->modules->isEnabled('cms');
        $response = new Response($this->twig->render('public/changelog/index.html.twig', [
            'entries' => $entries,
            'repository' => $bundled === [] && $releaseEntries !== [] ? $this->changelogFetcher->getRepository() : null,
            'active_theme' => $cmsEnabled ? $this->themeResolver->resolveThemeKey($site) : 'minimal',
            'cms_navigation' => $cmsEnabled ? $this->cmsSettings->getNavigationLinks($site) : [],
            'cms_footer_links' => $cmsEnabled ? $this->cmsSettings->getFooterLinks($site) : [],
            'cms_branding' => $cmsEnabled ? $this->cmsSettings->getBranding($site) + ['name' => $site->getName()] : [],
        ]));

        if (RequestActor::user($request) !== null) {
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }

        // The layout renders locale and consent state from the request cookies.
        $response->setVary(['Cookie', 'Authorization'], false);
        $response->setPublic();
        $response->setMaxAge(60);
        $response->headers->addCacheControlDirective('s-maxage', '60');
        $response->headers->addCacheControlDirective('stale-while-revalidate', '60');

        return $response;
    }

    /**
     * @param ChangelogEntry[] $entries
     * @param array<array-key, true> $officialVersions
     * @return list<PageEntry>
     */
    private function normalizeManualEntries(array $entries, array $officialVersions): array
    {
        $items = [];
        foreach ($entries as $entry) {
            $version = $entry->getVersion();
            $normalized = ReleaseVersion::normalize($version);
            if ($version !== null && $normalized !== null && isset($officialVersions[$normalized])
                && $entry->getTitle() === ChangelogEntryRepository::panelUpdateTitle($version)) {
                continue;
            }

            $items[] = [
                'title' => $entry->getTitle(),
                'version' => $version,
                'content' => $entry->getContent(),
                'published_at' => $entry->getPublishedAt(),
                'source' => 'manual',
                'blocks' => [],
            ];
        }

        return $items;
    }

    /**
     * @param array<int, array{title: string, version: string|null, content: string, published_at: \DateTimeImmutable|null}> $entries
     * @return list<PageEntry>
     */
    private function normalizeReleaseEntries(array $entries): array
    {
        $items = [];
        foreach ($entries as $entry) {
            $blocks = ChangelogNotes::blocks($entry['content']);
            if ($blocks !== []) {
                $items[] = $entry + ['source' => 'github', 'blocks' => $blocks];
            }
        }

        return $items;
    }
}
