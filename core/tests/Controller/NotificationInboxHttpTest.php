<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\NotificationService;
use App\Module\Core\Domain\Entity\Notification;
use App\Module\Core\Domain\Entity\NotificationPreference;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class NotificationInboxHttpTest extends AbstractWebTestCase
{
    /** @var list<int> */
    private array $recipients = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSite();
    }

    protected function tearDown(): void
    {
        if (self::$kernel !== null) {
            $db = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
            foreach ($this->recipients as $recipient) {
                $db->delete('notifications', ['recipient_id' => $recipient]);
                $db->delete('notification_preferences', ['recipient_id' => $recipient]);
            }
        }
        parent::tearDown();
    }

    public function testCustomerPreferencesAffectNewNoticesAndPreserveIndependentChannels(): void
    {
        $client = self::createClient();
        $customer = $this->loginForInbox($client, 'customer');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $service = self::getContainer()->get(NotificationService::class);
        $old = $service->notify($customer, 'fixture.old', 'Existing ticket', 'Still in the inbox', 'tickets', '/tickets');
        $em->flush();

        $inbox = $client->request('GET', '/notifications');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $inbox->filterXPath('//input[@name="rental_email" and @checked]'));
        $token = $inbox->filterXPath('//*[@id="notification-preferences"]//input[@name="_token"]')->attr('value');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $managedCustomer = $em->find(User::class, $customer->getId());
        $em->persist(new NotificationPreference($managedCustomer, 'billing', true, true, true));
        $em->flush();

        $client->request('POST', '/notifications/preferences', ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/notifications/preferences', [
            '_token' => $token, 'in_app' => ['billing', 'infrastructure', 'arbitrary'], 'rental_email' => '1',
        ]);
        self::assertResponseRedirects('/notifications?preferences=saved#notification-preferences', 303);
        $inbox = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $inbox->filterXPath('//*[@id="notification-'.$old->getId().'"]'));
        self::assertCount(0, $inbox->filterXPath('//input[@value="tickets" and @checked]'));
        self::assertCount(1, $inbox->filterXPath('//input[@name="rental_email" and @checked]'));

        $token = $inbox->filterXPath('//*[@id="notification-preferences"]//input[@name="_token"]')->attr('value');
        $client->request('POST', '/notifications/preferences', ['_token' => $token, 'in_app' => ['billing', 'infrastructure']]);
        self::assertResponseStatusCodeSame(303);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $managedCustomer = $em->find(User::class, $customer->getId());
        $repository = $em->getRepository(NotificationPreference::class);
        $billing = $repository->findFor($managedCustomer, 'billing');
        self::assertTrue($billing->isInAppEnabled());
        self::assertFalse($billing->isEmailEnabled());
        self::assertTrue($billing->isWebhookEnabled());
        self::assertNull($repository->findFor($managedCustomer, 'arbitrary'));
        $service = self::getContainer()->get(NotificationService::class);
        self::assertNull($service->notify($managedCustomer, 'fixture.new', 'New ticket', '', 'tickets'));
        self::assertNotNull($service->notify($managedCustomer, 'fixture.billing', 'New invoice', '', 'billing'));
    }

    /** @return iterable<array{string,string}> */
    public static function inboxes(): iterable
    {
        yield ['customer', '/notifications'];
        yield ['admin', '/admin/notifications'];
    }

    #[DataProvider('inboxes')]
    public function testReadActionsRequireCsrfAndOnlyAffectTheCurrentInbox(string $role, string $path): void
    {
        $client = self::createClient();
        $actor = $this->loginForInbox($client, $role);
        $other = $this->createUser('other-inbox@example.test', $actor->getType());
        $this->recipients[] = $other->getId();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $own = new Notification($actor, 'tickets', 'Own notice', 'Own message', 'test.own');
        $otherOwn = new Notification($actor, 'tickets', 'Second notice', 'Another message', 'test.own.second');
        $foreign = new Notification($other, 'tickets', 'Other notice', 'Other message', 'test.other');
        $em->persist($own);
        $em->persist($otherOwn);
        $em->persist($foreign);
        $em->flush();
        $ownUrl = $path.'/'.$own->getId().'/read';

        $inbox = $client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $inbox->filterXPath('//*[@id="notification-'.$own->getId().'"]'));
        self::assertCount(0, $inbox->filterXPath('//*[@id="notification-'.$foreign->getId().'"]'));
        self::assertCount(1, $inbox->filterXPath('//input[@value="tickets" and @checked]'));
        self::assertCount($role === 'admin' ? 1 : 0, $inbox->filterXPath('//input[@value="jobs" and @checked]'));
        $token = $inbox->filterXPath('//form[@action="'.$ownUrl.'"]//input[@name="_token"]')->attr('value');

        $client->request('POST', $ownUrl);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', $path.'/read-all');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', $path.'/'.$foreign->getId().'/read', ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);

        $item = $client->request('POST', $ownUrl, ['_token' => $token], server: ['HTTP_HX_REQUEST' => 'true']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $item->filterXPath('//*[@data-notification-state="read"]'));
        self::assertCount(1, $item->filterXPath('//*[@id="notification-badge" and @hx-swap-oob and @aria-label]'));
        $client->request('POST', $path.'/read-all', ['_token' => $token]);
        self::assertResponseRedirects($path, 303);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertTrue($em->find(Notification::class, $own->getId())->isRead());
        self::assertTrue($em->find(Notification::class, $otherOwn->getId())->isRead());
        self::assertFalse($em->find(Notification::class, $foreign->getId())->isRead());
        $inbox = $client->followRedirect();
        self::assertCount(1, $inbox->filterXPath('//*[@id="notification-badge" and @hidden]'));
    }

    private function loginForInbox(KernelBrowser $client, string $role): User
    {
        $id = $this->loginAsRole($client, $role)->getId();
        $this->recipients[] = $id;
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->find(User::class, $id);
        if ($user->getType() === UserType::Customer) {
            $user->setCustomerAccessEnabled(true);
            $em->flush();
        }

        return $user;
    }
}
