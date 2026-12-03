<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\Ticket;
use App\Module\Core\Domain\Entity\TicketMessage;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\TicketCategory;
use App\Module\Core\Domain\Enum\TicketPriority;
use App\Module\Core\Domain\Enum\TicketStatus;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;

final class AdminStaffTicketAccessHttpTest extends AbstractWebTestCase
{
    public function testDelegatedReplyUsesTheSupportQueueAndRequiresItsOwnPermissionAndCsrfToken(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $admin = $this->createUser('staff-ticket-admin@example.test', UserType::Admin);
        $customer = $this->createUser('staff-ticket-customer@example.test', UserType::Customer);
        $staff = $this->createUser('staff-ticket-owner@example.test', UserType::AdminStaff);
        $otherStaff = $this->createUser('staff-ticket-other@example.test', UserType::AdminStaff);
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $group = new AccessRole(0, 'Ticket reply access', [Permission::TicketsReply]);
        $em->persist($group);
        $em->persist(new AccessRoleAssignment($group, $staff));

        $unassigned = new Ticket($customer, 'Available support request', TicketCategory::Technical, TicketPriority::Normal);
        $own = new Ticket($customer, 'Assigned support request', TicketCategory::Technical, TicketPriority::Normal);
        $foreign = new Ticket($customer, 'Different queue support request', TicketCategory::Technical, TicketPriority::Normal);
        $foreign->assignTo($otherStaff);
        $em->persist($unassigned);
        $em->persist($own);
        $em->persist($foreign);
        $em->flush();
        $groupId = $group->getId();
        $ownId = $own->getId();
        $unassignedId = $unassigned->getId();
        $foreignId = $foreign->getId();
        $staffId = $staff->getId();
        $otherStaffId = $otherStaff->getId();
        self::assertNotNull($groupId);
        self::assertNotNull($ownId);
        self::assertNotNull($unassignedId);
        self::assertNotNull($foreignId);
        self::assertNotNull($staffId);
        self::assertNotNull($otherStaffId);
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);

        $showUrl = '/admin/tickets/'.$ownId;
        $metadataUrl = $showUrl.'/metadata';
        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => $admin->getEmail(), 'password' => 'P@ssw0rd!']);
        $assignment = $client->request('GET', $showUrl);
        self::assertResponseIsSuccessful();
        $metadataForm = $assignment->filterXPath('//form[@action="'.$metadataUrl.'"]');
        $assignmentToken = $metadataForm->filterXPath('//input[@name="_token"]')->attr('value');
        $assignees = $metadataForm->filterXPath('//select[@name="assigned_to_id"]');
        self::assertCount(1, $assignees->filterXPath('//option[@value="'.$staffId.'"]'));
        self::assertCount(0, $assignees->filterXPath('//option[@value="'.$otherStaffId.'"]'));

        $client->request('POST', $metadataUrl, ['_token' => $assignmentToken, 'assigned_to_id' => (string) $otherStaffId]);
        self::assertResponseStatusCodeSame(400);
        $client->request('POST', $metadataUrl, ['_token' => $assignmentToken, 'assigned_to_id' => (string) $staffId]);
        self::assertResponseRedirects($showUrl, 303);
        $client->restart();
        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
        self::assertResponseRedirects('/admin/staff');

        $queue = $client->request('GET', '/admin/tickets/table');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Available support request', $queue->text());
        self::assertStringContainsString('Assigned support request', $queue->text());
        self::assertStringNotContainsString('Different queue support request', $queue->text());

        $client->request('GET', '/admin/tickets/'.$foreignId);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/admin/tickets/'.$unassignedId);
        self::assertResponseIsSuccessful();

        $page = $client->request('GET', $showUrl);
        self::assertResponseIsSuccessful();
        $replyForm = '//form[@class="tkt-reply-form"]';
        $statusForm = '//form[@action="'.$showUrl.'/status"]';
        $metadataForm = '//form[@action="'.$metadataUrl.'"]';
        $replyToken = $page->filterXPath($replyForm.'//input[@name="_token"]')->attr('value');
        self::assertCount(0, $page->filterXPath($statusForm.' | '.$metadataForm));

        $client->request('POST', $showUrl.'/status', ['status' => 'resolved']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', $showUrl.'/messages', ['_token' => 'incorrect', 'message' => 'Blocked reply']);
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', $showUrl.'/messages', ['_token' => $replyToken, 'message' => 'Reply from delegated support']);
        self::assertResponseRedirects($showUrl, 303);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $messages = $em->getRepository(TicketMessage::class)->findBy(['ticket' => $ownId]);
        self::assertCount(1, $messages);
        self::assertSame('Reply from delegated support', $messages[0]->getBody());
        self::assertSame($staffId, $messages[0]->getAuthor()->getId());

        $storedGroup = $em->find(AccessRole::class, $groupId);
        self::assertInstanceOf(AccessRole::class, $storedGroup);
        $storedGroup->setPermissions([Permission::TicketsStatus]);
        $em->flush();

        $page = $client->request('GET', $showUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filterXPath($replyForm.' | '.$metadataForm));
        $statusToken = $page->filterXPath($statusForm.'//input[@name="_token"]')->first()->attr('value');
        $client->request('POST', $showUrl.'/status', ['_token' => $statusToken, 'status' => 'resolved']);
        self::assertResponseRedirects($showUrl, 303);
        $updated = self::getContainer()->get(EntityManagerInterface::class)->find(Ticket::class, $ownId);
        self::assertInstanceOf(Ticket::class, $updated);
        self::assertSame(TicketStatus::Resolved, $updated->getStatus());
    }
}
