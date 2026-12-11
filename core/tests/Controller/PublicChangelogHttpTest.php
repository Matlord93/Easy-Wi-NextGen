<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Cms\Application\ThemeResolver;
use App\Module\Core\Application\ChangelogFetcher;
use App\Module\Core\Application\GithubReleaseResolver;
use App\Module\Core\Application\PanelChangelog;
use App\Module\Core\Domain\Entity\ChangelogEntry;
use App\Module\Core\Domain\Entity\CmsSiteSettings;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\Site;
use App\Repository\ChangelogEntryRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PublicChangelogHttpTest extends AbstractWebTestCase
{
    private string $workspace;

    protected function setUp(): void
    {
        $this->seedSite();
        $this->workspace = sys_get_temp_dir().'/easywi-panel-changelog-'.bin2hex(random_bytes(8));
        (new Filesystem())->mkdir($this->workspace.'/core');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->workspace);
        parent::tearDown();
    }

    public function testBundledChangesAndLocalSiteNewsRenderWithoutContactingGithub(): void
    {
        $client = self::createClient();
        file_put_contents($this->workspace.'/CHANGELOG.md', "# Changelog\n\n## 2026-11-30 · v1.4.0\n\n- Source only.\n");
        file_put_contents($this->workspace.'/core/CHANGELOG.md', <<<'MARKDOWN'
            # Changelog

            ## 2026-12-01 · v1.4.0

            ### Gameserver changes

            - Loads `server.cfg`.
            - **New settings are available.**
            - <script>alert('example')</script> [unsafe](javascript:alert(1))
            MARKDOWN);
        self::getContainer()->set(PanelChangelog::class, new PanelChangelog($this->workspace.'/core'));
        $calls = 0;
        self::getContainer()->set(ChangelogFetcher::class, new ChangelogFetcher(new ArrayAdapter(), 'test/offline', releaseResolver: new GithubReleaseResolver(new MockHttpClient(static function () use (&$calls): MockResponse {
            ++$calls;

            return new MockResponse('[]');
        }))));

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        self::assertNotNull($site?->getId());
        $date = new \DateTimeImmutable('2026-12-01T12:00:00+00:00');
        $em->persist(new ChangelogEntry($site->getId(), 'Site maintenance', 'Local notice.', $date, 'v1.4.0', true));
        $em->persist(new ChangelogEntry($site->getId(), ChangelogEntryRepository::panelUpdateTitle('1.4.0'), 'Automated duplicate.', $date, '1.4.0', true));
        $em->persist(new ChangelogEntry($site->getId(), 'Private notice', 'Hidden.', $date, null, false));
        $em->flush();

        $crawler = $client->request('GET', '/changelog');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//h3[text()="Gameserver changes"]'));
        self::assertCount(1, $crawler->filterXPath('//li/code[text()="server.cfg"]'));
        self::assertCount(1, $crawler->filterXPath('//li/strong[text()="New settings are available."]'));
        $body = $crawler->filterXPath('//body')->text();
        self::assertStringContainsString('Local notice.', $body);
        self::assertStringNotContainsString('Automated duplicate.', $body);
        self::assertStringNotContainsString('Source only.', $body);
        self::assertStringNotContainsString('Private notice', $body);
        self::assertCount(0, $crawler->filterXPath('//a[starts-with(@href, "javascript:")]'));
        self::assertStringNotContainsString("<script>alert('example')</script>", $client->getResponse()->getContent());
        self::assertSame(0, $calls);
    }

    public function testLegacyInstallationShowsRealReleaseNotesAndOmitsCompareOnlyEntries(): void
    {
        $client = self::createClient();
        $compare = '**Full Changelog**: https://github.com/test/legacy/compare/v1.3.0...v1.4.0';
        $release = ['published_at' => '2026-11-27T12:00:00Z'];
        $clientFixture = new MockHttpClient([new MockResponse(json_encode([
            $release + ['tag_name' => 'v1.4.0', 'name' => 'Compare only', 'body' => $compare],
            $release + ['tag_name' => 'v1.3.0', 'name' => 'Release with notes', 'body' => "### Legacy fixes\n\n- Preserves legacy release prose.\n\n".$compare],
        ], JSON_THROW_ON_ERROR))]);
        self::getContainer()->set(PanelChangelog::class, new PanelChangelog($this->workspace.'/core'));
        self::getContainer()->set(ChangelogFetcher::class, new ChangelogFetcher(new ArrayAdapter(), 'test/legacy', releaseResolver: new GithubReleaseResolver($clientFixture)));

        $crawler = $client->request('GET', '/changelog');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//h3[text()="Legacy fixes"]'));
        self::assertCount(1, $crawler->filterXPath('//li[text()="Preserves legacy release prose."]'));
        $body = $crawler->filterXPath('//body')->text();
        self::assertStringNotContainsString('Compare only', $body);
        self::assertStringNotContainsString('Full Changelog**', $body);
    }

    /** @return iterable<string, array{string}> */
    public static function themes(): iterable
    {
        foreach (ThemeResolver::SUPPORTED_THEMES as $theme) {
            yield $theme => [$theme];
        }
    }

    #[DataProvider('themes')]
    public function testChangelogUsesTheConfiguredThemeAndLinksToDatedEntries(string $theme): void
    {
        $client = self::createClient();
        file_put_contents($this->workspace.'/core/CHANGELOG.md', "# Changelog\n\n## 2026-12-01 · Unveröffentlicht\n\n- Upcoming change.\n\n## 2026-11-30 · v1.4.0\n\n- Released change.\n");
        self::getContainer()->set(PanelChangelog::class, new PanelChangelog($this->workspace.'/core'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $site = $em->getRepository(Site::class)->findOneBy(['host' => 'localhost']);
        $settings = $em->getRepository(CmsSiteSettings::class)->findOneBy(['site' => $site]);
        $settings->setActiveTheme($theme);
        $em->flush();

        $crawler = $client->request('GET', '/changelog?lang=en');
        self::assertResponseIsSuccessful();
        if (in_array($theme, ['hosting', 'clan', 'private'], true)) {
            self::assertSame($theme, $crawler->filterXPath('//body')->attr('data-cms-theme'));
        } else {
            self::assertCount(1, $crawler->filterXPath('//link[starts-with(@href, "/themes/'.$theme.'/css/theme.css")]'));
        }
        self::assertCount(1, $crawler->filterXPath('//link[starts-with(@href, "/changelog.css")]'));
        self::assertSame('Changelog', $crawler->filterXPath('//*[@data-public-changelog]//h1')->text());
        self::assertSame('Unreleased Dec 1, 2026', $crawler->filterXPath('//nav[@aria-label="Changelog entries"]//a[@href="#changelog-entry-1"]')->text());
        self::assertSame('Unreleased', $crawler->filterXPath('//article[@id="changelog-entry-1"]//h2')->text());
        self::assertSame('2026-12-01', $crawler->filterXPath('//article[@id="changelog-entry-1"]//time')->attr('datetime'));
        self::assertSame('v1.4.0', $crawler->filterXPath('//article[@id="changelog-entry-2"]//h2')->text());
        self::assertContains('Cookie', $client->getResponse()->getVary());
    }

    public function testSignedInPanelCanReadChangelogWithCmsDisabledWithoutPublicCaching(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loginAsRole($client, 'admin');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $module = $em->getRepository(ModuleSetting::class)->findOneBy(['moduleKey' => 'cms']);
        $previousState = $module?->isEnabled();
        if ($module === null) {
            $module = new ModuleSetting('cms', '1', false);
            $em->persist($module);
        }
        $module->setEnabled(false);
        $em->flush();

        try {
            file_put_contents($this->workspace.'/core/CHANGELOG.md', "# Changelog\n\n## 2026-12-01 · v1.4.0\n\n- Included in the panel.\n");
            self::getContainer()->set(PanelChangelog::class, new PanelChangelog($this->workspace.'/core'));
            $crawler = $client->request('GET', '/changelog');
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Included in the panel.', $crawler->filterXPath('//*[@data-public-changelog]//article')->text());
            self::assertStringNotContainsString('href="/forum"', (string) $client->getResponse()->getContent());
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('private'));
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $module = $em->getRepository(ModuleSetting::class)->findOneBy(['moduleKey' => 'cms']);
            if ($previousState === null) {
                $em->remove($module);
            } else {
                $module->setEnabled($previousState);
            }
            $em->flush();
        }
    }
}
