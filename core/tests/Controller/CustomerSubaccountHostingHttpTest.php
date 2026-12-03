<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\AuditLog;
use App\Module\Core\Domain\Entity\Domain;
use App\Module\Core\Domain\Entity\Webspace;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\PanelCustomer\Application\CustomerSubaccounts;
use Doctrine\ORM\EntityManagerInterface;

final class CustomerSubaccountHostingHttpTest extends AbstractWebTestCase
{
    public function testDelegatedHostingActionRequiresCsrfAndUsesTheOwnerTenant(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $settings = self::getContainer()->get(AppSettingsService::class);
        $settings->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => false,
            AppSettingsService::KEY_ACTIVITY_LOG_MODE => 'all',
        ]);
        $owner = $this->createUser('hosting-owner@example.test', UserType::Customer);
        $owner->setCustomerAccessEnabled(true);
        $other = $this->createUser('other-hosting-owner@example.test', UserType::Customer);
        $node = new Agent('hosting-node', []);
        $webspace = new Webspace($owner, $node, '/srv/site/owner', '/srv/site/owner/public', 'initial.example.test', '8.4', 100);
        $foreign = new Webspace($other, $node, '/srv/site/other', '/srv/site/other/public', 'foreign.example.test', '8.4', 100);
        $selected = new Domain($owner, $webspace, 'replacement.example.test', 'active');
        $foreignDomain = new Domain($other, $foreign, 'foreign.example.test', 'active');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([$node, $webspace, $foreign, $selected, $foreignDomain] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $delegate = self::getContainer()->get(CustomerSubaccounts::class)->create($owner, 'hosting-delegate@example.test', null, 'Hosting-test-password!', ['hosting.manage']);
        $delegateId = $delegate->getId();

        $client->request('POST', '/login', ['email' => $delegate->getEmail(), 'password' => 'Hosting-test-password!']);
        self::assertResponseRedirects('/customer');
        $client->request('GET', '/webspace/'.$foreign->getId());
        self::assertResponseStatusCodeSame(404);
        $page = $client->request('GET', '/webspace/manage?domain_id='.$selected->getId());
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('foreign.example.test', $page->text());
        self::assertCount(0, $page->filterXPath('//form[@action="/webspace/manage/restore" or @action="/webspace/manage/cron"]'));

        $action = '/webspace/manage/homepage';
        $token = $page->filterXPath('//form[@action="'.$action.'"]//input[@name="_token"]')->attr('value');
        self::assertNotNull($token);
        $client->request('POST', $action, ['domain_id' => $selected->getId()]);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', $action, ['domain_id' => $foreignDomain->getId(), '_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', $action, ['domain_id' => $selected->getId(), '_token' => $token]);
        self::assertResponseRedirects('/webspace/manage?domain_id='.$selected->getId(), 303);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame('replacement.example.test', $em->find(Webspace::class, $webspace->getId())?->getDomain());
        self::assertSame('foreign.example.test', $em->find(Webspace::class, $foreign->getId())?->getDomain());
        $audit = $em->getRepository(AuditLog::class)->findOneBy(['action' => 'webspace.homepage_updated']);
        self::assertSame($delegateId, $audit?->getActor()?->getId());
    }
}
