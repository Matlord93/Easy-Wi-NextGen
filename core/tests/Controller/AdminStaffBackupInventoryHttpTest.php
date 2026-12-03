<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\Backup;
use App\Module\Core\Domain\Entity\BackupDefinition;
use App\Module\Core\Domain\Entity\BackupTarget;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\BackupDestinationType;
use App\Module\Core\Domain\Enum\BackupStatus;
use App\Module\Core\Domain\Enum\BackupTargetType;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;

final class AdminStaffBackupInventoryHttpTest extends AbstractWebTestCase
{
    private const string PATH = '/admin/backups';
    private const string PRIVATE_MARKER = 'staff-backup-hidden';

    public function testBackupInventoryShowsOnlySavedMetadataAndKeepsOperationsRestricted(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $owner = $this->createUser(self::PRIVATE_MARKER.'-owner@example.test', UserType::Customer);
        $staff = $this->createUser('staff-backup-reader@example.test', UserType::AdminStaff);
        $target = new BackupTarget(
            $owner,
            BackupDestinationType::Webdav,
            self::PRIVATE_MARKER.'-target',
            ['base_path' => '/'.self::PRIVATE_MARKER.'-destination'],
            ['password' => ['key_id' => 'fixture', 'nonce' => 'fixture', 'ciphertext' => self::PRIVATE_MARKER.'-credential']],
        );
        $olderDefinition = new BackupDefinition($owner, BackupTargetType::Webspace, self::PRIVATE_MARKER.'-resource', null);
        $recentDefinition = new BackupDefinition($owner, BackupTargetType::Game, self::PRIVATE_MARKER.'-instance', null, $target);
        $older = new Backup($olderDefinition, BackupStatus::Queued);
        $older->setArchivePath('/'.self::PRIVATE_MARKER.'-archive');
        $recent = new Backup($recentDefinition, BackupStatus::Failed);
        $completedAt = $recent->getCreatedAt()->modify('+1 second');
        $recent->markStatus(BackupStatus::Failed, $completedAt);
        $recent->setSizeBytes(512);
        $recent->setChecksumSha256(self::PRIVATE_MARKER.'-checksum');
        $recent->setError('backup_failure', self::PRIVATE_MARKER.'-error');
        foreach ([$target, $olderDefinition, $recentDefinition, $older, $recent] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $staffId = EntityIdentifier::require($staff->getId());
        $targetId = EntityIdentifier::require($target->getId());
        $olderId = EntityIdentifier::require($older->getId());
        $recentId = EntityIdentifier::require($recent->getId());
        $olderDefinitionId = EntityIdentifier::require($olderDefinition->getId());
        $recentDefinitionId = EntityIdentifier::require($recentDefinition->getId());
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        ]);

        try {
            $client->request('GET', '/');
            $client->request('POST', '/login', ['email' => $staff->getEmail(), 'password' => 'P@ssw0rd!']);
            self::assertResponseRedirects('/admin/staff');
            $client->request('GET', self::PATH);
            self::assertResponseStatusCodeSame(403);

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $staff = $em->find(User::class, $staffId);
            self::assertNotNull($staff);
            $group = new AccessRole(0, 'Backup inventory staff', [Permission::BackupInventoryRead]);
            $em->persist($group);
            $em->persist(new AccessRoleAssignment($group, $staff));
            $em->flush();

            $page = $client->request('GET', self::PATH.'?limit=1');
            self::assertResponseIsSuccessful();
            self::assertSame('Sicherungsläufe', $page->filterXPath('//h1')->text());
            $rows = '//table[@data-staff-inventory="admin_backups_overview"]/tbody/tr';
            $row = $page->filterXPath($rows);
            self::assertCount(1, $row);
            $cells = $row->filterXPath('//td')->each(static fn (Crawler $cell): string => $cell->text());
            self::assertSame([
                (string) $recentId,
                'Gameserver',
                'Fehlgeschlagen',
                '512 B',
                $recent->getCreatedAt()->format('Y-m-d H:i:s'),
                $completedAt->format('Y-m-d H:i:s'),
            ], $cells);
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            self::assertStringNotContainsString(self::PRIVATE_MARKER, (string) $client->getResponse()->getContent());
            self::assertCount(0, $page->filterXPath('//a[starts-with(@href, "/admin/backups/")]'));
            self::assertCount(0, $page->filterXPath('//form[starts-with(@action, "/admin/backups")]'));

            $page = $client->click($page->filterXPath('//nav//a[@rel="next"]')->link());
            self::assertResponseIsSuccessful();
            $row = $page->filterXPath($rows);
            self::assertCount(1, $row);
            $cells = $row->filterXPath('//td')->each(static fn (Crawler $cell): string => $cell->text());
            self::assertSame([
                (string) $olderId,
                'Webspace',
                'Eingereiht',
                '—',
                $older->getCreatedAt()->format('Y-m-d H:i:s'),
                '—',
            ], $cells);
            self::assertCount(1, $page->filterXPath('//nav//a[@rel="prev"]'));
            self::assertStringNotContainsString(self::PRIVATE_MARKER, (string) $client->getResponse()->getContent());

            foreach ([
                ['GET', self::PATH.'/targets'],
                ['GET', self::PATH.'/settings'],
                ['POST', self::PATH.'/api/targets'],
                ['POST', self::PATH.'/targets/'.$targetId.'/test'],
                ['POST', self::PATH.'/api/settings'],
                ['POST', self::PATH.'/api/instances/1/backup-create'],
                ['POST', self::PATH.'/api/instances/1/backup-restore'],
            ] as [$method, $url]) {
                $client->request($method, $url);
                self::assertResponseStatusCodeSame(403);
            }

            $client->restart();
            $this->loginAsRole($client, 'admin');
            $client->request('GET', self::PATH);
            self::assertResponseIsSuccessful();
            $body = (string) $client->getResponse()->getContent();
            self::assertStringContainsString(self::PRIVATE_MARKER.'-archive', $body);
            self::assertStringContainsString(self::PRIVATE_MARKER.'-destination', $body);
            self::assertStringContainsString(self::PRIVATE_MARKER.'-error', $body);
        } finally {
            $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
            $connection->delete('backups', ['id' => $recentId]);
            $connection->delete('backups', ['id' => $olderId]);
            $connection->delete('backup_definitions', ['id' => $recentDefinitionId]);
            $connection->delete('backup_definitions', ['id' => $olderDefinitionId]);
            $connection->delete('backup_targets', ['id' => $targetId]);
        }
    }
}
