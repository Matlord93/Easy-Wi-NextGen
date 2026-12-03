<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\Database;
use App\Module\Core\Domain\Entity\Domain;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\ModuleSetting;
use App\Module\Core\Domain\Entity\Webspace;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;

final class ApiHostingReadHttpTest extends AbstractWebTestCase
{
    private const string WEBSPACES = '/api/v1/customer/webspaces';
    private const string DATABASES = '/api/v1/customer/databases';
    private const string OWNER_EMAIL = 'hosting-read-owner@example.test';

    public function testListsOnlyOwnedHostingDataFromBoundedPages(): void
    {
        $fixture = $this->fixture();
        try {
            $client = self::createClient();
            $web = $fixture['tokens']['web'];
            $database = $fixture['tokens']['database'];
            $webspaces = $this->read($client, self::WEBSPACES.'?limit=1', $web);
            self::assertSame([$fixture['webspaces'][1]], array_column($webspaces['webspaces'], 'id'));
            self::assertSame(1, $webspaces['next_offset']);
            self::assertSame([
                'id', 'domain', 'php_version', 'quota', 'disk_limit_bytes', 'ftp_enabled', 'sftp_enabled',
                'status', 'apply_status', 'apply_required', 'last_applied_at',
            ], array_keys($webspaces['webspaces'][0]));
            self::assertSame('php8.4', $webspaces['webspaces'][0]['php_version']);
            $last = $this->read($client, self::WEBSPACES.'?limit=1&offset=1', $web);
            self::assertSame([$fixture['webspaces'][0]], array_column($last['webspaces'], 'id'));
            self::assertNull($last['next_offset']);

            $domainsUrl = self::WEBSPACES.'/'.$fixture['webspaces'][0].'/domains';
            $domains = $this->read($client, $domainsUrl.'?limit=1', $web);
            self::assertSame([$fixture['domains'][1]], array_column($domains['domains'], 'id'));
            self::assertSame(1, $domains['next_offset']);
            self::assertSame([
                'id', 'fqdn', 'type', 'status', 'apply_status', 'redirect_https', 'redirect_www', 'last_applied_at',
            ], array_keys($domains['domains'][0]));
            self::assertTrue($domains['domains'][0]['redirect_https']);
            $last = $this->read($client, $domainsUrl.'?limit=1&offset=1', $web);
            self::assertSame([$fixture['domains'][0]], array_column($last['domains'], 'id'));
            self::assertNull($last['next_offset']);

            $databases = $this->read($client, self::DATABASES.'?limit=1', $database);
            self::assertSame([$fixture['databases'][1]], array_column($databases['databases'], 'id'));
            self::assertSame(1, $databases['next_offset']);
            self::assertSame(['id', 'engine', 'name', 'status', 'rotated_at', 'updated_at'], array_keys($databases['databases'][0]));
            self::assertSame('mysql', $databases['databases'][0]['engine']);
            $last = $this->read($client, self::DATABASES.'?limit=1&offset=1', $database);
            self::assertSame([$fixture['databases'][0]], array_column($last['databases'], 'id'));
            self::assertNull($last['next_offset']);
            self::assertSame($fixture['job_count'], self::getContainer()->get(EntityManagerInterface::class)->getRepository(Job::class)->count([]));
        } finally {
            $this->restoreFixture($fixture);
        }
    }

    public function testSeparatesScopesAndPreservesLegacyPortalResponses(): void
    {
        $fixture = $this->fixture();
        try {
            $client = self::createClient();
            $web = $fixture['tokens']['web'];
            $database = $fixture['tokens']['database'];
            $domainsUrl = self::WEBSPACES.'/'.$fixture['webspaces'][0].'/domains';
            $this->read($client, self::WEBSPACES, $database, 403);
            $this->read($client, self::DATABASES, $web, 403);
            $foreign = $this->read($client, self::WEBSPACES.'/'.$fixture['foreign_webspace'].'/domains', $web, 404);
            $deleted = $this->read($client, self::WEBSPACES.'/'.$fixture['deleted_webspace'].'/domains', $web, 404);
            $missing = $this->read($client, self::WEBSPACES.'/'.($fixture['foreign_webspace'] + 100).'/domains', $web, 404);
            foreach ([$foreign, $deleted] as $denied) {
                self::assertSame($missing['error_code'], $denied['error_code']);
                self::assertSame($missing['message'], $denied['message']);
            }

            $client->request('GET', '/');
            $client->request('POST', '/login', ['email' => self::OWNER_EMAIL, 'password' => 'P@ssw0rd!']);
            $normalWeb = $this->read($client, self::WEBSPACES, null);
            self::assertArrayNotHasKey('next_offset', $normalWeb);
            self::assertArrayHasKey('docroot', $normalWeb['webspaces'][0]);
            $normalDomains = $this->read($client, $domainsUrl, null);
            self::assertArrayNotHasKey('next_offset', $normalDomains);
            self::assertArrayHasKey('target_path', $normalDomains['domains'][0]);
            $normalDatabases = $this->read($client, self::DATABASES, null);
            self::assertArrayNotHasKey('next_offset', $normalDatabases);
            self::assertArrayHasKey('host', $normalDatabases['databases'][0]);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $setting = $em->find(ModuleSetting::class, 'web');
            self::assertInstanceOf(ModuleSetting::class, $setting);
            $setting->setEnabled(false);
            $em->flush();
            $denied = $this->read($client, self::WEBSPACES, $web, 403);
            self::assertSame('MODULE_DISABLED', $denied['error_code']);
            $this->read($client, self::DATABASES, $database);
        } finally {
            $this->restoreFixture($fixture);
        }
    }

    /**
     * @return array{
     *     tokens: array{web: string, database: string},
     *     webspaces: list<int>, domains: list<int>, databases: list<int>,
     *     deleted_webspace: int, foreign_webspace: int, job_count: int,
     *     previous_modules: array<string, ?bool>, previous_two_factor: array<string, mixed>,
     *     rows_to_remove: array<class-string, list<int>>
     * }
     */
    private function fixture(): array
    {
        $this->seedSite();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $previousModules = [];
        foreach (['web' => true, 'dns' => false] as $module => $enabled) {
            $setting = $em->find(ModuleSetting::class, $module);
            $previousModules[$module] = $setting?->isEnabled();
            $setting ??= new ModuleSetting($module, '1', $enabled);
            $setting->setEnabled($enabled);
            $em->persist($setting);
        }
        $settings = self::getContainer()->get(AppSettingsService::class);
        $twoFactorPolicy = [
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => false,
        ];
        $previousTwoFactor = array_intersect_key($settings->getSettings(), $twoFactorPolicy);
        $settings->updateSettings($twoFactorPolicy);
        $owner = $this->createUser(self::OWNER_EMAIL, UserType::Customer);
        $owner->setCustomerAccessEnabled(true);
        $other = $this->createUser('hosting-read-foreign@example.test', UserType::Customer);
        $other->setCustomerAccessEnabled(true);
        $node = new Agent(Uuid::v4()->toRfc4122(), ['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'c']);
        $em->persist($node);

        $webspaces = [];
        foreach (['first', 'second', 'deleted', 'foreign'] as $kind) {
            $webspace = new Webspace(
                $kind === 'foreign' ? $other : $owner,
                $node,
                '/SYNTHETIC-PRIVATE-HOSTING/webspace',
                '/SYNTHETIC-PRIVATE-HOSTING/public',
                $kind.'.hosting-read.example.test',
                'php8.4',
                500,
                status: $kind === 'deleted' ? Webspace::STATUS_DELETED : Webspace::STATUS_ACTIVE,
                diskLimitBytes: 2_000_000,
                ftpEnabled: true,
            );
            $webspace->setApplyError('failed', 'SYNTHETIC-PRIVATE-HOSTING agent message');
            $webspaces[$kind] = $webspace;
            $em->persist($webspace);
        }

        $domains = [];
        foreach (['first', 'second', 'foreign'] as $kind) {
            // Confirm the domain owner filter even if an old association points at the wrong webspace.
            $domain = new Domain($kind === 'foreign' ? $other : $owner, $webspaces['first'], $kind.'.domain-read.example.test');
            $domain->setTargetPath('SYNTHETIC-PRIVATE-HOSTING');
            $domain->setApplyError('failed', 'SYNTHETIC-PRIVATE-HOSTING agent message');
            $domain->setRedirectHttps(true);
            $domains[$kind] = $domain;
            $em->persist($domain);
        }

        $databases = [];
        foreach (['first', 'second', 'foreign'] as $kind) {
            $database = new Database(
                $kind === 'foreign' ? $other : $owner,
                'mysql',
                'SYNTHETIC-PRIVATE-HOSTING.example.test',
                3306,
                'hosting_read_'.$kind,
                'SYNTHETIC-PRIVATE-HOSTING-'.$kind,
                ['key_id' => 'v1', 'nonce' => 'n', 'ciphertext' => 'SYNTHETIC-PRIVATE-HOSTING'],
            );
            $database->setLastError('failed', 'SYNTHETIC-PRIVATE-HOSTING agent message');
            $databases[$kind] = $database;
            $em->persist($database);
        }

        $rawTokens = [];
        $tokens = [];
        foreach (['web', 'database'] as $kind) {
            $rawToken = 'ewi_'.bin2hex(random_bytes(32));
            $token = new ApiToken($owner, 'Hosting read test', [$kind.'.read'], substr($rawToken, 0, 12), hash('sha256', $rawToken));
            $em->persist($token);
            $tokens[] = $token;
            $rawTokens[$kind] = $rawToken;
        }
        $em->flush();
        $ids = [
            Webspace::class => array_map(static fn (Webspace $row): int => EntityIdentifier::require($row->getId()), $webspaces),
            Domain::class => array_map(static fn (Domain $row): int => EntityIdentifier::require($row->getId()), $domains),
            Database::class => array_map(static fn (Database $row): int => EntityIdentifier::require($row->getId()), $databases),
            ApiToken::class => array_map(static fn (ApiToken $row): int => EntityIdentifier::require($row->getId()), $tokens),
        ];
        $jobCount = $em->getRepository(Job::class)->count([]);
        self::ensureKernelShutdown();

        return [
            'tokens' => ['web' => $rawTokens['web'], 'database' => $rawTokens['database']],
            'webspaces' => [$ids[Webspace::class]['first'], $ids[Webspace::class]['second']],
            'domains' => [$ids[Domain::class]['first'], $ids[Domain::class]['second']],
            'databases' => [$ids[Database::class]['first'], $ids[Database::class]['second']],
            'deleted_webspace' => $ids[Webspace::class]['deleted'],
            'foreign_webspace' => $ids[Webspace::class]['foreign'],
            'job_count' => $jobCount,
            'previous_modules' => $previousModules,
            'previous_two_factor' => $previousTwoFactor,
            'rows_to_remove' => [
                Domain::class => array_values($ids[Domain::class]),
                Webspace::class => array_values($ids[Webspace::class]),
                Database::class => array_values($ids[Database::class]),
                ApiToken::class => $ids[ApiToken::class],
            ],
        ];
    }

    /**
     * @param array{
     *     previous_modules: array<string, ?bool>, previous_two_factor: array<string, mixed>,
     *     rows_to_remove: array<class-string, list<int>>
     * } $fixture
     */
    private function restoreFixture(array $fixture): void
    {
        self::ensureKernelShutdown();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach ($fixture['rows_to_remove'] as $class => $ids) {
            foreach ($ids as $id) {
                $row = $em->find($class, $id);
                if ($row !== null) {
                    $em->remove($row);
                }
            }
        }
        foreach ($fixture['previous_modules'] as $module => $enabled) {
            $setting = $em->find(ModuleSetting::class, $module);
            if ($setting instanceof ModuleSetting) {
                if ($enabled === null) {
                    $em->remove($setting);
                } else {
                    $setting->setEnabled($enabled);
                }
            }
        }
        $em->flush();
        self::getContainer()->get(AppSettingsService::class)->updateSettings($fixture['previous_two_factor']);
    }

    /** @return array<string, mixed> */
    private function read(KernelBrowser $client, string $url, ?string $token, int $status = 200): array
    {
        $client->request('GET', $url, server: $token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame($status);
        $body = (string) $client->getResponse()->getContent();
        if ($token !== null && $status === 200) {
            self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
            self::assertStringNotContainsString('SYNTHETIC-PRIVATE-HOSTING', $body);
        }
        $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }
}
