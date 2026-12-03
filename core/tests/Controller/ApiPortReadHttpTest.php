<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class ApiPortReadHttpTest extends AbstractWebTestCase
{
    public function testPortReadsAreBoundedAndSeparatedByScopeAndOwner(): void
    {
        $this->seedSite();
        $instance = $this->seedInstance();
        $owner = $instance->getCustomer();
        $foreign = $this->createUser('foreign-ports@example.test', UserType::Customer);
        $admin = $this->createUser('admin-ports@example.test', UserType::Admin);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(AppSettingsService::class)->updateSettings([
            AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => false,
            AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => false,
        ]);

        $pool = new PortPool($instance->getNode(), 'Instance ports', 'game', 27000, 27099);
        $extraPool = new PortPool($instance->getNode(), 'Additional ports', 'extra', 27100, 27199);
        $em->persist($pool);
        $em->persist($extraPool);
        $firstOwned = new PortBlock($pool, $owner, 27000, 27009);
        $secondOwned = new PortBlock($pool, $owner, 27010, 27019);
        $foreignBlock = new PortBlock($pool, $foreign, 27020, 27029);
        foreach ([$firstOwned, $secondOwned, $foreignBlock] as $block) {
            $em->persist($block);
        }

        $customerToken = $this->token($em, $owner, 'customer.ports.read');
        $adminToken = $this->token($em, $admin, 'admin.ports.read');
        $metricsToken = $this->token($em, $admin, 'metrics.read');
        $em->flush();
        $ownedIds = [$firstOwned->getId(), $secondOwned->getId()];
        rsort($ownedIds, SORT_STRING);
        $allIds = [...$ownedIds, $foreignBlock->getId()];
        rsort($allIds, SORT_STRING);
        $poolIds = [$pool->getId(), $extraPool->getId()];
        rsort($poolIds, SORT_NUMERIC);
        $ownerId = $owner->getId();

        self::ensureKernelShutdown();
        $client = self::createClient();
        $customerBlocks = '/api/v1/customer/port-blocks';
        $adminBlocks = '/api/v1/admin/port-blocks';
        $adminPools = '/api/v1/admin/port-pools';
        foreach ([[$customerToken, $adminBlocks], [$customerToken, $adminPools], [$metricsToken, $adminBlocks], [$metricsToken, $adminPools], [$adminToken, $customerBlocks]] as [$token, $path]) {
            $client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
            self::assertResponseStatusCodeSame(403);
        }

        $page = $this->read($client, $customerBlocks.'?limit=1', $customerToken);
        self::assertSame([$ownedIds[0]], array_column($page['port_blocks'], 'id'));
        self::assertSame([$ownerId], array_column($page['port_blocks'], 'customer_id'));
        self::assertSame(1, $page['next_offset']);
        $page = $this->read($client, $customerBlocks.'?limit=1&offset=1', $customerToken);
        self::assertSame([$ownedIds[1]], array_column($page['port_blocks'], 'id'));
        self::assertSame([$ownerId], array_column($page['port_blocks'], 'customer_id'));
        self::assertNull($page['next_offset']);

        $page = $this->read($client, $adminBlocks.'?limit=2', $adminToken);
        self::assertSame(array_slice($allIds, 0, 2), array_column($page['port_blocks'], 'id'));
        self::assertSame(2, $page['next_offset']);
        $page = $this->read($client, $adminBlocks.'?limit=2&offset=2', $adminToken);
        self::assertSame([$allIds[2]], array_column($page['port_blocks'], 'id'));
        self::assertNull($page['next_offset']);

        $page = $this->read($client, $adminPools.'?limit=1', $adminToken);
        self::assertSame([$poolIds[0]], array_column($page['port_pools'], 'id'));
        self::assertSame(1, $page['next_offset']);
        $page = $this->read($client, $adminPools.'?limit=1&offset=1', $adminToken);
        self::assertSame([$poolIds[1]], array_column($page['port_pools'], 'id'));
        self::assertNull($page['next_offset']);

        foreach ([$adminBlocks, $adminPools] as $path) {
            $client->jsonRequest('POST', $path, [], ['HTTP_AUTHORIZATION' => 'Bearer '.$adminToken]);
            self::assertResponseStatusCodeSame(403);
        }
    }

    private function token(EntityManagerInterface $em, User $owner, string $scope): string
    {
        $value = 'ewi_'.bin2hex(random_bytes(32));
        $em->persist(new ApiToken($owner, $scope, [$scope], substr($value, 0, 12), hash('sha256', $value)));

        return $value;
    }

    private function read(KernelBrowser $client, string $path, string $token): array
    {
        $client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control', ''));

        return json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
