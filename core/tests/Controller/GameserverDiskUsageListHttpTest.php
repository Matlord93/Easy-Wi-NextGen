<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;

final class GameserverDiskUsageListHttpTest extends AbstractWebTestCase
{
    public function testRefreshReturnsOnlyOwnedDiskCellsWithoutSchedulingScans(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $client->disableReboot();
        $owned = $this->seedInstance();
        $foreign = new Instance(
            $this->createUser('another-gameserver-owner@example.test', UserType::Customer),
            $owned->getTemplate(),
            $owned->getNode(),
            1,
            512,
            10,
            null,
            InstanceStatus::Stopped,
        );
        $foreign->setDiskUsedBytes(79691776);
        $foreign->setDiskLastScannedAt(new \DateTimeImmutable());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($foreign);
        $entityManager->flush();

        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => $owned->getCustomer()->getEmail(), 'password' => 'P@ssw0rd!']);
        $page = $client->request('GET', '/instances');
        self::assertResponseIsSuccessful();
        $refresh = $page->filterXPath('//*[@id="gs-instances-disk-refresh"]');
        self::assertSame('/instances/disk-usage', $refresh->attr('hx-get'));
        self::assertSame('every 60s, click from:#gs-instances-refresh', $refresh->attr('hx-trigger'));
        self::assertSame('none', $refresh->attr('hx-swap'));
        $ownedCell = '//*[@id="gs-instances-disk-'.$owned->getId().'"]';
        self::assertSame('unknown', $page->filterXPath($ownedCell)->attr('data-disk-measurement'));

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $measured = $entityManager->find(Instance::class, $owned->getId());
        self::assertInstanceOf(Instance::class, $measured);
        $measured->setDiskUsedBytes(2097152);
        $measured->setDiskLastScannedAt(new \DateTimeImmutable());
        $entityManager->flush();
        $jobs = $entityManager->getRepository(Job::class);
        $scans = $jobs->count(['type' => 'instance.disk.scan']);

        $fragment = $client->request('GET', '/instances/disk-usage', server: ['HTTP_HX_REQUEST' => 'true']);
        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertCount(1, $fragment->filterXPath('//dd[@hx-swap-oob]'));
        self::assertCount(0, $fragment->filterXPath('//*[@id="gs-instances-disk-'.$foreign->getId().'"]'));
        self::assertCount(0, $fragment->filterXPath('//*[@data-bulk-select-restart]'));
        $diskCell = $fragment->filterXPath($ownedCell);
        self::assertSame('outerHTML', $diskCell->attr('hx-swap-oob'));
        self::assertSame('current', $diskCell->attr('data-disk-measurement'));
        self::assertStringContainsString('2.0 MB', $diskCell->text());
        self::assertSame($scans, $jobs->count(['type' => 'instance.disk.scan']));
    }
}
