<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Enum\UserType;
use App\Repository\ApiTokenRepository;
use App\Security\ApiTokenIdentity;
use App\Security\ApiTokenSubscriber;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ApiTokenUsageHttpTest extends AbstractWebTestCase
{
    public function testUsageIsRecordedOnlyForSuccessfulApiRequestsAndAtMostOnceEveryFiveMinutes(): void
    {
        $this->seedSite();
        $owner = $this->createUser('api-usage@example.test', UserType::Customer);
        $owner->setCustomerAccessEnabled(true);
        $owner->setTotpEnabled(true);

        $raw = 'ewi_'.bin2hex(random_bytes(32));
        $token = new ApiToken($owner, 'Usage test', ['support.read'], substr($raw, 0, 12), hash('sha256', $raw));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($token);
        $em->flush();
        $tokenId = EntityIdentifier::require($token->getId());
        static::ensureKernelShutdown();

        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$raw, 'HTTP_ACCEPT' => 'application/json'];
        $ticketsUrl = '/api/v1/customer/tickets';

        try {
            $client = static::createClient();
            $client->request('GET', $ticketsUrl.'/99999999/messages', server: $headers);
            self::assertResponseStatusCodeSame(404);
            self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
            self::assertNull($this->lastUsedAt($tokenId));

            $client->request('GET', $ticketsUrl, server: $headers);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
            self::assertIsString($this->lastUsedAt($tokenId));

            $recent = new \DateTimeImmutable('-2 minutes');
            $this->connection()->update('api_tokens', ['last_used_at' => $recent], ['id' => $tokenId], ['last_used_at' => Types::DATETIME_IMMUTABLE]);
            $client->request('GET', $ticketsUrl, server: $headers);
            self::assertResponseIsSuccessful();
            self::assertSame($recent->format('Y-m-d H:i:s'), $this->lastUsedAt($tokenId));

            $stale = new \DateTimeImmutable('-6 minutes');
            $this->connection()->update('api_tokens', ['last_used_at' => $stale], ['id' => $tokenId], ['last_used_at' => Types::DATETIME_IMMUTABLE]);
            $client->request('GET', $ticketsUrl, server: $headers);
            self::assertResponseIsSuccessful();
            self::assertGreaterThan($stale->format('Y-m-d H:i:s'), $this->lastUsedAt($tokenId));

            $repository = self::getContainer()->get(ApiTokenRepository::class);
            $stored = $repository->find($tokenId);
            self::assertInstanceOf(ApiToken::class, $stored);
            $request = Request::create($ticketsUrl);
            $request->attributes->set(ApiTokenIdentity::ATTRIBUTE, new ApiTokenIdentity($stored));
            $replacement = 'ewi_'.bin2hex(random_bytes(32));
            self::assertTrue($repository->rotateActive($stored, substr($replacement, 0, 12), hash('sha256', $replacement), new \DateTimeImmutable()));

            // The original request reports its success after the replacement is stored.
            $response = new Response(status: Response::HTTP_NO_CONTENT);
            self::getContainer()->get(ApiTokenSubscriber::class)->onResponse(new ResponseEvent(
                $client->getKernel(),
                $request,
                HttpKernelInterface::MAIN_REQUEST,
                $response,
            ));
            self::assertNull($this->lastUsedAt($tokenId));
        } finally {
            $db = $this->connection();
            $db->delete('api_tokens', ['id' => $tokenId]);
            $db->delete('users', ['id' => $owner->getId()]);
        }
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }

    private function lastUsedAt(int $tokenId): mixed
    {
        return $this->connection()->fetchOne('SELECT last_used_at FROM api_tokens WHERE id = ?', [$tokenId]);
    }
}
