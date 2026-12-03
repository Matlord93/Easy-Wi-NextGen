<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\Ticket;
use App\Module\Core\Domain\Entity\TicketMessage;
use App\Module\Core\Domain\Enum\TicketCategory;
use App\Module\Core\Domain\Enum\TicketPriority;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class ApiSupportReadHttpTest extends AbstractWebTestCase
{
    public function testSupportCredentialOnlyReadsItsOwnersPublicThreadWithPagination(): void
    {
        $this->seedSite();
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => false,
        ]);
        $owner = $this->createUser('support-api-owner@example.test', UserType::Customer);
        $owner->setCustomerAccessEnabled(true);
        $foreign = $this->createUser('support-api-foreign@example.test', UserType::Customer);
        $operator = $this->createUser('support-api-operator@example.test', UserType::Admin);
        $firstTicket = new Ticket($owner, 'First owned ticket', TicketCategory::Technical, TicketPriority::Normal);
        $thread = new Ticket($owner, 'Owned thread', TicketCategory::Technical, TicketPriority::Normal);
        $foreignTicket = new Ticket($foreign, 'Foreign ticket', TicketCategory::Technical, TicketPriority::Normal);
        $reply = new TicketMessage($thread, $operator, 'Public reply');
        $note = new TicketMessage($thread, $operator, 'Internal support note', internal: true);
        $followUp = new TicketMessage($thread, $owner, 'Customer follow-up');
        $raw = 'ewi_'.bin2hex(random_bytes(32));
        $token = new ApiToken($owner, 'Support read', ['support.read'], substr($raw, 0, 12), hash('sha256', $raw));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([$firstTicket, $thread, $foreignTicket, $reply, $note, $followUp, $token] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $ticketIds = [$firstTicket->getId(), $thread->getId(), $foreignTicket->getId()];
        $tokenId = $token->getId();

        $sameTime = new \DateTimeImmutable('2026-01-01T10:00:00+00:00');
        foreach ($ticketIds as $id) {
            $em->getConnection()->update('tickets', ['last_message_at' => $sameTime], ['id' => $id], ['last_message_at' => Types::DATETIME_IMMUTABLE]);
        }
        foreach ([$reply, $note, $followUp] as $message) {
            $em->getConnection()->update('ticket_messages', ['created_at' => $sameTime], ['id' => $message->getId()], ['created_at' => Types::DATETIME_IMMUTABLE]);
        }
        static::ensureKernelShutdown();
        $client = static::createClient();
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$raw, 'HTTP_ACCEPT' => 'application/json'];
        $ticketsUrl = '/api/v1/customer/tickets';
        $threadUrl = $ticketsUrl.'/'.$thread->getId().'/messages';

        try {
            $client->request('GET', $ticketsUrl.'?limit=1', server: $headers);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
            $page = $this->payload($client);
            self::assertSame([$thread->getId()], array_column($page['tickets'], 'id'));
            self::assertArrayNotHasKey('customer', $page['tickets'][0]);
            self::assertSame(1, $page['next_offset']);

            $client->request('GET', $ticketsUrl.'?limit=1&offset=1', server: $headers);
            self::assertResponseIsSuccessful();
            $page = $this->payload($client);
            self::assertSame([$firstTicket->getId()], array_column($page['tickets'], 'id'));
            self::assertNull($page['next_offset']);

            $client->request('GET', $threadUrl.'?limit=1', server: $headers);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
            $page = $this->payload($client);
            self::assertSame($thread->getId(), $page['ticket']['id']);
            self::assertArrayNotHasKey('customer', $page['ticket']);
            self::assertSame([$reply->getId()], array_column($page['messages'], 'id'));
            self::assertSame('Public reply', $page['messages'][0]['body']);
            self::assertSame(['type' => UserType::Admin->value], $page['messages'][0]['author']);
            self::assertSame(1, $page['next_offset']);

            $client->request('GET', $threadUrl.'?limit=1&offset=1', server: $headers);
            self::assertResponseIsSuccessful();
            $page = $this->payload($client);
            self::assertSame([$followUp->getId()], array_column($page['messages'], 'id'));
            self::assertSame(['type' => UserType::Customer->value], $page['messages'][0]['author']);
            self::assertNull($page['next_offset']);

            $client->request('GET', $ticketsUrl.'/'.$foreignTicket->getId().'/messages', server: $headers);
            self::assertResponseStatusCodeSame(404);
            $client->jsonRequest('POST', $threadUrl, ['message' => 'Do not write'], $headers);
            self::assertResponseStatusCodeSame(403);
            $em = self::getContainer()->get(EntityManagerInterface::class);
            self::assertSame(3, $em->getRepository(TicketMessage::class)->count(['ticket' => $thread->getId()]));
        } finally {
            $db = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
            $db->delete('api_tokens', ['id' => $tokenId]);
            foreach ($ticketIds as $id) {
                $db->delete('ticket_messages', ['ticket_id' => $id]);
                $db->delete('tickets', ['id' => $id]);
            }
        }
    }

    /** @return array<string,mixed> */
    private function payload(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
