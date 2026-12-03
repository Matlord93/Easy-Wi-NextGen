<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\AuditLog;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\UserSession;
use App\Module\Core\Domain\Enum\UserType;
use App\Security\SessionAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;

final class ApiAccessRotationHttpTest extends AbstractWebTestCase
{
    /** @var list<User|ApiToken|AuditLog|UserSession> */
    private array $fixtures = [];

    #[\Override]
    protected function tearDown(): void
    {
        try {
            if ($this->fixtures !== []) {
                $em = self::getContainer()->get(EntityManagerInterface::class);
                foreach (array_reverse($this->fixtures) as $fixture) {
                    if ($fixture->getId() !== null && ($entity = $em->find($fixture::class, $fixture->getId())) !== null) {
                        $em->remove($entity);
                    }
                }
                $em->flush();
            }
        } finally {
            parent::tearDown();
        }
    }

    /** @return iterable<string, array{UserType, string, string, string}> */
    public static function roles(): iterable
    {
        yield 'customer' => [UserType::Customer, '/customer/api-access', 'customer.ports.read', '/api/v1/customer/port-blocks'];
        yield 'admin' => [UserType::Admin, '/admin/api-access', 'admin.ports.read', '/api/v1/admin/port-pools'];
    }

    #[DataProvider('roles')]
    public function testRotationReplacesTheCredentialAndRevealsTheNewSecretOnce(UserType $type, string $portal, string $scope, string $resource): void
    {
        $this->seedSite();
        $owner = $this->owner('rotation-owner@example.test', $type);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        [$token, $old] = $this->key($owner, 'Integration', $scope);
        $token->setLastUsedAt(new \DateTimeImmutable('-1 hour'));
        $em->flush();
        $id = EntityIdentifier::require($token->getId());
        $ownerId = EntityIdentifier::require($owner->getId());
        $expiry = $token->getExpiresAt()?->format(DATE_ATOM);
        $path = $portal.'/'.$id.'/rotate';

        $client = $this->browser($owner);
        $client->request('GET', $resource, server: self::authorization($old));
        self::assertResponseIsSuccessful();
        $page = $client->request('GET', $portal);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($old, (string) $client->getResponse()->getContent());
        $csrf = self::csrf($page, $path);

        $client->request('POST', $path, ['_token' => $csrf], server: self::authorization($old));
        self::assertResponseStatusCodeSame(403);
        $page = $client->request('POST', $path, ['_token' => $csrf]);
        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('private'));
        $raw = $page->filterXPath('//input[@id="api-access-new-token"]')->attr('value');
        self::assertIsString($raw);
        self::assertMatchesRegularExpression('/^ewi_[a-f0-9]{64}$/D', $raw);
        self::assertNotSame($old, $raw);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $rotated = $em->find(ApiToken::class, $id);
        self::assertNotNull($rotated);
        self::assertSame($ownerId, $rotated->getCustomer()->getId());
        self::assertSame('Integration', $rotated->getName());
        self::assertSame([$scope], $rotated->getScopes());
        self::assertSame($expiry, $rotated->getExpiresAt()?->format(DATE_ATOM));
        self::assertSame(substr($raw, 0, 12), $rotated->getTokenPrefix());
        self::assertSame(hash('sha256', $raw), $rotated->getTokenHash());
        self::assertNull($rotated->getEncryptedToken());
        self::assertNull($rotated->getLastUsedAt());
        self::assertNotNull($rotated->getRotatedAt());

        $audit = $em->getRepository(AuditLog::class)->findOneBy(['actor' => $rotated->getCustomer(), 'action' => 'api_token.rotated'], ['id' => 'DESC']);
        self::assertNotNull($audit);
        $this->fixtures[] = $audit;
        self::assertSame($id, $audit->getPayload()['token_id'] ?? null);
        $auditJson = json_encode($audit->getPayload(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($old, $auditJson);
        self::assertStringNotContainsString($raw, $auditJson);
        self::assertStringNotContainsString(hash('sha256', $raw), $auditJson);

        $client->request('POST', $path, ['_token' => $csrf]);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', $resource, server: self::authorization($old));
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Bearer', $client->getResponse()->headers->get('WWW-Authenticate'));
        $client->request('GET', $resource, server: self::authorization($raw));
        self::assertResponseIsSuccessful();
        $page = $client->request('GET', $portal);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filterXPath('//input[@id="api-access-new-token"]'));
        self::assertStringNotContainsString($raw, (string) $client->getResponse()->getContent());
    }

    public function testRotationRejectsForeignKeysBadCsrfAndKeysThatBecameInactive(): void
    {
        $this->seedSite();
        $owner = $this->owner('rotation-inactive@example.test', UserType::Customer);
        $foreign = $this->owner('rotation-foreign@example.test', UserType::Customer);
        [$foreignKey] = $this->key($foreign, 'Foreign', 'customer.ports.read');
        $targets = [];
        foreach (['expired', 'revoked', 'invalidated'] as $state) {
            [$key, $raw] = $this->key($owner, $state, 'customer.ports.read');
            $targets[$state] = [$key, $raw];
        }
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $foreignId = EntityIdentifier::require($foreignKey->getId());
        $ids = array_map(static fn (array $target): int => EntityIdentifier::require($target[0]->getId()), $targets);
        $portal = '/customer/api-access';

        $client = $this->browser($owner);
        $page = $client->request('GET', $portal);
        self::assertResponseIsSuccessful();
        $csrf = [];
        foreach ($ids as $state => $id) {
            $csrf[$state] = self::csrf($page, $portal.'/'.$id.'/rotate');
        }

        $client->request('POST', $portal.'/'.$ids['expired'].'/rotate');
        self::assertResponseStatusCodeSame(403);
        foreach ([$foreignId, max($ids) + 1] as $id) {
            $client->request('POST', $portal.'/'.$id.'/rotate', ['_token' => $csrf['expired']]);
            self::assertResponseStatusCodeSame(404);
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $expired = $em->find(ApiToken::class, $ids['expired']);
        $revoked = $em->find(ApiToken::class, $ids['revoked']);
        self::assertNotNull($expired);
        self::assertNotNull($revoked);
        $expired->setExpiresAt(new \DateTimeImmutable('-1 minute'));
        $revoked->revoke();
        $em->flush();
        $em->getConnection()->update('api_tokens', ['credentials_version' => null], ['id' => $ids['invalidated']]);

        foreach ($ids as $state => $id) {
            $page = $client->request('POST', $portal.'/'.$id.'/rotate', ['_token' => $csrf[$state]]);
            self::assertResponseStatusCodeSame(409);
            self::assertCount(0, $page->filterXPath('//input[@id="api-access-new-token"]'));
            $stored = self::getContainer()->get(EntityManagerInterface::class)->find(ApiToken::class, $id);
            self::assertNotNull($stored);
            self::assertSame(hash('sha256', $targets[$state][1]), $stored->getTokenHash());
            self::assertNull($stored->getRotatedAt());
        }
    }

    private function owner(string $email, UserType $type): User
    {
        $owner = $this->createUser($email, $type);
        $owner->setCustomerAccessEnabled(true);
        $owner->setTotpEnabled(true);
        $this->fixtures[] = $owner;

        return $owner;
    }

    /** @return array{ApiToken, string} */
    private function key(User $owner, string $name, string $scope): array
    {
        $raw = 'ewi_'.bin2hex(random_bytes(32));
        $token = new ApiToken(
            $owner,
            $name,
            [$scope],
            substr($raw, 0, 12),
            hash('sha256', $raw),
            ['key_id' => 'legacy', 'nonce' => 'legacy-nonce', 'ciphertext' => 'legacy-encrypted-token'],
            new \DateTimeImmutable('+10 days'),
        );
        self::getContainer()->get(EntityManagerInterface::class)->persist($token);
        $this->fixtures[] = $token;

        return [$token, $raw];
    }

    private function browser(User $owner): KernelBrowser
    {
        $raw = bin2hex(random_bytes(32));
        $session = new UserSession($owner, hash('sha256', $raw));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($session);
        $em->flush();
        $this->fixtures[] = $session;
        $cookie = $owner->isAdmin() ? SessionAuthenticator::ADMIN_SESSION_COOKIE : SessionAuthenticator::CUSTOMER_SESSION_COOKIE;

        self::ensureKernelShutdown();
        $client = self::createClient();
        $client->getCookieJar()->set(new Cookie($cookie, $raw));

        return $client;
    }

    private static function csrf(Crawler $page, string $path): string
    {
        $csrf = $page->filterXPath('//form[@action="'.$path.'"]//input[@name="_token"]')->attr('value');
        self::assertIsString($csrf);

        return $csrf;
    }

    /** @return array<string, string> */
    private static function authorization(string $token): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
    }
}
