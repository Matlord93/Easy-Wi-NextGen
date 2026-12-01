<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Module\Gameserver\Application\GameserverGameSwitcher;
use Doctrine\ORM\EntityManagerInterface;

final class GameSwitchLifecycleHttpTest extends AbstractWebTestCase
{
    public function testRunningSwitchBlocksReinstallationAndCancellation(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $instance = $this->seedInstance();
        $id = $instance->getId();
        self::assertNotNull($id);
        $job = new Job(GameserverGameSwitcher::JOB_TYPE, [
            'instance_id' => (string) $id,
            'customer_id' => (string) $instance->getCustomer()->getId(),
            'agent_id' => $instance->getNode()->getId(),
        ]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($job);
        $em->flush();

        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => $instance->getCustomer()->getEmail(), 'password' => 'P@ssw0rd!']);
        $client->request('POST', '/instances/'.$id.'/reinstall', ['confirm' => '1']);
        self::assertResponseRedirects('/instances/'.$id.'?tab=reinstall&error=customer_game_switch_busy');

        foreach ([
            ['/api/v1/customer/instances/'.$id.'/reinstall', ['confirm' => true], 'REINSTALL_CONFLICT'],
            ['/api/v1/customer/instances/'.$id.'/actions', ['action' => 'reinstall'], 'GAME_SWITCH_BUSY'],
            ['/api/v1/customer/instances/'.$id.'/tasks/'.$job->getId().'/cancel', [], 'GAME_SWITCH_CANNOT_CANCEL'],
            ['/api/v1/customer/jobs/'.$job->getId().'/cancel', [], 'GAME_SWITCH_CANNOT_CANCEL'],
        ] as [$path, $input, $errorCode]) {
            $client->jsonRequest('POST', $path, $input);
            self::assertResponseStatusCodeSame(409);
            self::assertStringContainsString($errorCode, (string) $client->getResponse()->getContent());
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $retained = $em->find(Job::class, $job->getId());
        self::assertInstanceOf(Job::class, $retained);
        self::assertSame(JobStatus::Queued, $retained->getStatus());
        self::assertSame(0, $em->getRepository(Job::class)->count(['type' => 'instance.reinstall']));
        $em->remove($retained);
        $em->flush();
    }
}
