<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\Ticket;
use App\Module\Core\Domain\Entity\TicketAttachment;
use App\Module\Core\Domain\Entity\TicketMessage;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\TicketCategory;
use App\Module\Core\Domain\Enum\TicketPriority;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\PanelCustomer\Application\CustomerSubaccountPermission;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class CustomerSubaccountTicketAccessHttpTest extends AbstractWebTestCase
{
    public function testTicketPermissionKeepsBrowserAndApiActionsBoundToTheSubaccount(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $owner = $this->createUser('ticket-owner@example.test', UserType::Customer);
        $owner->setCustomerAccessEnabled(true);
        $member = $this->createTicketMember($owner, 'ticket-member@example.test', true);
        $sibling = $this->createTicketMember($owner, 'ticket-sibling@example.test', true);
        $ownerTicket = $this->createTicket($owner, 'Private owner ticket');
        $siblingTicket = $this->createTicket($sibling, 'Private sibling ticket');
        $ownerTicketUrl = '/tickets/'.$ownerTicket->getId();
        $siblingTicketUrl = '/tickets/'.$siblingTicket->getId();

        $storage = self::getContainer()->get('default.storage');
        self::assertInstanceOf(FilesystemOperator::class, $storage);
        $attachmentPath = 'ticket-attachments/tests/'.bin2hex(random_bytes(12)).'.txt';
        $attachmentBody = 'Ticket attachment test data.';
        $storage->write($attachmentPath, $attachmentBody);

        try {
            $ownerAttachment = $this->addAttachment($ownerTicket, $attachmentPath, $attachmentBody);
            $this->loginAsTicketMember($client, $member);
            $page = $client->request('GET', '/tickets?lang=de');
            self::assertResponseIsSuccessful();
            $token = $page->filterXPath('//*[@id="ticket-form"]//input[@name="_token"]')->attr('value');

            $form = [
                '_token' => $token,
                'subject' => 'Ticket from the subaccount',
                'category' => 'technical',
                'priority' => 'normal',
                'message' => 'Opening message from the subaccount.',
                'customer_id' => $owner->getId(),
            ];
            $client->request('POST', '/tickets', $form);
            self::assertResponseRedirects('/tickets', 303);
            $manager = self::getContainer()->get(EntityManagerInterface::class);
            $ticket = $manager->getRepository(Ticket::class)->findOneBy(['subject' => $form['subject']]);
            self::assertInstanceOf(Ticket::class, $ticket);
            self::assertSame($member->getId(), $ticket->getCustomer()->getId());
            $openingMessage = $manager->getRepository(TicketMessage::class)->findOneBy(['ticket' => $ticket, 'body' => $form['message']]);
            self::assertInstanceOf(TicketMessage::class, $openingMessage);
            self::assertSame($member->getId(), $openingMessage->getAuthor()->getId());
            $ownTicketUrl = '/tickets/'.$ticket->getId();
            $ownAttachment = $this->addAttachment($ticket, $attachmentPath, $attachmentBody);

            $client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Dein Ticket #'.$ticket->getId().' wurde erfolgreich erstellt.', $client->getResponse()->getContent());
            $table = $client->request('GET', '/tickets/table');
            self::assertResponseIsSuccessful();
            self::assertStringContainsString($form['subject'], $table->text());
            self::assertStringNotContainsString($ownerTicket->getSubject(), $table->text());
            self::assertStringNotContainsString($siblingTicket->getSubject(), $table->text());

            $page = $client->request('GET', $ownTicketUrl);
            self::assertResponseIsSuccessful();
            $replyToken = $page->filterXPath('//form[@data-ticket-reply]//input[@name="_token"]')->attr('value');
            $client->request('POST', $ownTicketUrl.'/messages', ['_token' => $replyToken, 'message' => 'Follow-up from the subaccount.']);
            self::assertResponseRedirects($ownTicketUrl, 303);
            $client->request('GET', '/tickets/attachments/'.$ownAttachment->getId().'/download');
            self::assertResponseIsSuccessful();
            self::assertSame($attachmentBody, $client->getInternalResponse()->getContent());

            foreach ([$ownerTicketUrl, $siblingTicketUrl, '/tickets/attachments/'.$ownerAttachment->getId().'/download'] as $url) {
                $client->request('GET', $url);
                self::assertResponseStatusCodeSame(404);
            }

            $client->jsonRequest('GET', '/api/v1/customer/tickets');
            self::assertResponseIsSuccessful();
            $list = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([$ticket->getId()], array_column($list['tickets'], 'id'));

            $client->jsonRequest('GET', '/api/v1/customer'.$ownTicketUrl.'/messages');
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Follow-up from the subaccount.', $client->getResponse()->getContent());
            $client->jsonRequest('POST', '/api/v1/customer'.$ownTicketUrl.'/messages', ['message' => 'Reply from the ticket API.']);
            self::assertResponseIsSuccessful();
            $reply = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($member->getId(), $reply['message']['author']['id']);
            $client->jsonRequest('PATCH', '/api/v1/customer'.$ownTicketUrl.'/status', ['status' => 'closed']);
            self::assertResponseStatusCodeSame(403);

            $client->jsonRequest('POST', '/api/v1/customer/tickets', [
                'subject' => 'API ticket from the subaccount',
                'category' => 'technical',
                'priority' => 'normal',
                'message' => 'Opening message from the API.',
                'customer_id' => $owner->getId(),
            ]);
            self::assertResponseStatusCodeSame(201);
            $result = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($member->getId(), $result['ticket']['customer']['id']);

            foreach ([$ownerTicketUrl, $siblingTicketUrl] as $foreignTicketUrl) {
                $messageUrl = '/api/v1/customer'.$foreignTicketUrl.'/messages';
                $client->jsonRequest('GET', $messageUrl);
                self::assertResponseStatusCodeSame(404);
                $client->jsonRequest('POST', $messageUrl, ['message' => 'Cross-account reply must fail.']);
                self::assertResponseStatusCodeSame(404);
            }
        } finally {
            $storage->delete($attachmentPath);
        }
    }

    public function testSubaccountWithoutTicketPermissionCannotOpenTheFormOrCreateTickets(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $owner = $this->createUser('ticket-permission-owner@example.test', UserType::Customer);
        $owner->setCustomerAccessEnabled(true);
        $member = $this->createTicketMember($owner, 'ticket-no-permission@example.test', false);
        $this->loginAsTicketMember($client, $member);

        $client->request('GET', '/tickets/form');
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('POST', '/api/v1/customer/tickets', [
            'subject' => 'Ticket without subaccount permission',
            'category' => 'technical',
            'priority' => 'normal',
            'message' => 'This ticket should not be created.',
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Ticket::class)->count(['customer' => $member->getId()]));
    }

    private function createTicketMember(User $owner, string $email, bool $canCreateTickets): User
    {
        $member = User::createCustomerSubaccount($email, $owner);
        $member->setCustomerSubaccountEnabled(true);
        $member->setCustomerSubaccountPermissions($canCreateTickets ? [CustomerSubaccountPermission::TicketCreate->value] : []);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $member->setPasswordHash($hasher->hashPassword($member, 'P@ssw0rd!'));
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($member);
        $manager->flush();

        return $member;
    }

    private function createTicket(User $customer, string $subject): Ticket
    {
        $ticket = new Ticket($customer, $subject, TicketCategory::Technical, TicketPriority::Normal);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($ticket);
        $manager->flush();

        return $ticket;
    }

    private function addAttachment(Ticket $ticket, string $storagePath, string $body): TicketAttachment
    {
        $owner = $ticket->getCustomer();
        $message = new TicketMessage($ticket, $owner, 'Attachment test message.');
        $attachment = new TicketAttachment($ticket, $message, $owner, 'test.txt', $storagePath, 'text/plain', strlen($body));
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($message);
        $manager->persist($attachment);
        $manager->flush();

        return $attachment;
    }

    private function loginAsTicketMember(KernelBrowser $client, User $member): void
    {
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);
        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => $member->getEmail(), 'password' => 'P@ssw0rd!']);
        self::assertNotNull($client->getCookieJar()->get('easywi_customer_session') ?? $client->getCookieJar()->get('easywi_session'));
    }
}
