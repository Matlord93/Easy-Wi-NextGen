<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Domain\Entity\Job;
use Doctrine\ORM\EntityManagerInterface;

final class CustomerInstanceReinstallHttpTest extends AbstractWebTestCase
{
    public function testGenericReinstallOnlyAcceptsCustomerReinstallOptions(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $instance = $this->seedInstance();
        $instanceId = $instance->getId();
        self::assertNotNull($instanceId);

        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => $instance->getCustomer()->getEmail(), 'password' => 'P@ssw0rd!']);
        $client->jsonRequest('POST', '/api/v1/customer/instances/'.$instanceId.'/actions', [
            'action' => 'reinstall',
            'payload' => [
                'backup_old' => 'true',
                'autostart' => 'false',
                'use_shared_storage' => 'true',
                'shared_paths' => [['source' => 'bin', 'target' => 'bin', 'mode' => 'bind', 'readonly' => true]],
                'shared_server_dir' => '/ignored/shared/build',
                'game_depot_cache' => ['steam_app_id' => '730', 'platforms' => ['linux']],
            ],
        ]);
        self::assertResponseStatusCodeSame(202);

        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $job = $em->find(Job::class, $data['job_id']);
        self::assertInstanceOf(Job::class, $job);
        self::assertSame('instance.reinstall', $job->getType());
        $payload = $job->getPayload();
        self::assertSame('true', $payload['backup_old'] ?? null);
        self::assertSame('false', $payload['autostart'] ?? null);
        self::assertArrayNotHasKey('use_shared_storage', $payload);
        self::assertArrayNotHasKey('shared_paths', $payload);
        self::assertArrayNotHasKey('shared_server_dir', $payload);
        self::assertArrayNotHasKey('game_depot_cache', $payload);

        $em->remove($job);
        $em->flush();
    }
}
