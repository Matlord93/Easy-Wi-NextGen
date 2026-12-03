<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AgentSignatureVerifier;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\InstanceSftpCredential;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Module\Gameserver\Application\GameserverGameSwitcher;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use App\Repository\JobRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class GameserverGameSwitchHttpTest extends AbstractWebTestCase
{
    private const SECRET = 'game-switch-test-secret';
    private const NODE = 'smoke-node-01';

    public function testAnExistingSharedServerCannotSwitchToASmallBaseInstallation(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $client->disableReboot();
        $instance = $this->seedInstance();
        $instance->setStorageMode(GameserverStorageMode::Shared);
        $instance->getTemplate()->setSupportedOs(['linux']);
        $instance->getNode()->recordHeartbeat(['os' => 'linux'], 'test', null, metadata: ['gameserver_game_switch' => true, 'os' => 'linux']);
        $small = new Template('hl2dm', 'Half-Life 2: Deathmatch', null, 232370, 'steam', [], '', [], [], [], [], '', '', [], [], supportedOs: ['linux']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($small);
        $em->flush();
        $sourceId = $instance->getTemplate()->getId() ?? throw new \LogicException('The source template was not persisted.');
        $smallId = $small->getId() ?? throw new \LogicException('The target template was not persisted.');
        $instance->setAllowedGameTemplateIds([$sourceId, $smallId]);
        $em->flush();

        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => 'instance-customer@example.test', 'password' => 'P@ssw0rd!']);
        $id = $instance->getId();
        $editor = $client->request('GET', '/instances/'.$id.'/reinstall');
        self::assertResponseIsSuccessful();
        $csrf = $editor->filterXPath('//*[@id="gameserver-game-switch"]')->attr('data-csrf-token');
        self::assertNotEmpty($csrf);

        $url = '/api/v1/customer/instances/'.$id.'/game-switch';
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $options = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertFalse($options['available']);
        self::assertSame([$sourceId], array_column($options['games'], 'id'));
        $client->jsonRequest('POST', $url, ['template_id' => $smallId, 'confirm' => true, 'csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(409);
        $failure = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['error'];
        self::assertSame('customer_game_switch_shared_size', $failure['code']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $instance = $em->find(Instance::class, $id);
        self::assertInstanceOf(Instance::class, $instance);
        self::assertSame($sourceId, $instance->getTemplate()->getId());
        self::assertSame(GameserverStorageMode::Shared, $instance->getStorageMode());

        $instance->setStorageMode(GameserverStorageMode::Dedicated);
        $em->flush();
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $options = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertTrue($options['available'], $options['message'] ?? '');
        self::assertContains($smallId, array_column($options['games'], 'id'));
    }

    #[WithEnvironmentVariable('APP_ENCRYPTION_KEYS', 'v1:dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHQ=')]
    #[WithEnvironmentVariable('ACTIVE_ENCRYPTION_KEY_ID', 'v1')]
    public function testOnlyEntitledGamesCanSwitchAndReturningToOriginalGameInstallsItFresh(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $client->disableReboot();
        $instance = $this->seedInstance();
        $id = $instance->getId();
        $this->assertNotNull($id);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $original = $instance->getTemplate();
        $original->setSupportedOs(['linux']);
        $ports = [['name' => 'game', 'protocol' => 'udp']];
        $original->setRequiredPorts($ports);
        $targetPorts = [
            ...$ports,
            ['name' => 'query', 'protocol' => 'udp'],
            ['name' => 'rcon', 'protocol' => 'tcp'],
            ['name' => 'tv', 'protocol' => 'udp'],
        ];
        $target = new Template('csgo_legacy', 'Counter-Strike: Global Offensive (Legacy)', null, null, null, $targetPorts, './server', [], [], [], [], 'true', 'true', [], [], supportedOs: ['linux']);
        $forbidden = new Template('other-game', 'Unlicensed Game', null, null, null, $ports, './server', [], [], [], [], 'true', 'true', [], [], supportedOs: ['linux']);
        $node = $instance->getNode();
        $encryption = self::getContainer()->get(EncryptionServiceInterface::class);
        $node->setSecretPayload($encryption->encrypt(self::SECRET));
        $node->recordHeartbeat(['os' => 'linux'], 'test', null, metadata: ['gameserver_game_switch' => true, 'os' => 'linux']);
        $pool = new PortPool($node, 'General games', 'all', 27015, 27100);
        $block = new PortBlock($pool, $instance->getCustomer(), 27015, 27018);
        $block->assignInstance($instance);
        $instance->setAssignedPort(27015);
        $root = '/home/gs'.$instance->getCustomer()->getId().$id;
        $instance->setInstallPath($root);
        $instance->setSetupVar('SERVER_OPTION', 'original');
        $instance->setConfigOverride('server.cfg', 'original contents');
        $instance->recordAddonInstallation(5, '1.2.3');
        $instance->setLockedVersion('original-version');
        $instance->setCurrentSlots(12);
        $credential = new InstanceSftpCredential($instance, 'game-sftp-test', $encryption->encrypt('test-sftp-password'));
        $now = new \DateTimeImmutable();
        $credential->setRootPath($root);
        $credential->setBackend('PROFTPD_SFTP');
        $credential->markProvisioned($now);
        $credential->setRevealedAt($now);
        foreach ([$target, $forbidden, $pool, $block, $credential] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $originalId = $original->getId();
        $targetId = $target->getId();
        $this->assertNotNull($originalId);
        $this->assertNotNull($targetId);
        $instance->setAllowedGameTemplateIds([$originalId, $targetId]);
        $em->flush();

        $client->request('GET', '/');
        $client->request('POST', '/login', ['email' => 'instance-customer@example.test', 'password' => 'P@ssw0rd!']);
        $url = '/api/v1/customer/instances/'.$id.'/game-switch';
        $editor = $client->request('GET', '/instances/'.$id.'/reinstall');
        self::assertResponseIsSuccessful();
        $csrf = $editor->filterXPath('//*[@id="gameserver-game-switch"]')->attr('data-csrf-token');
        self::assertNotEmpty($csrf);

        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $options = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertTrue($options['available']);
        self::assertSame([$targetId, $originalId], array_column($options['games'], 'id'));
        $client->jsonRequest('POST', $url, ['template_id' => $targetId, 'confirm' => true, 'csrf_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('POST', $url, ['template_id' => $forbidden->getId(), 'confirm' => true, 'csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(409);

        $client->jsonRequest('POST', $url, ['template_id' => $targetId, 'confirm' => false, 'csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(422);
        $switch = ['template_id' => $targetId, 'confirm' => true, 'csrf_token' => $csrf];
        $client->jsonRequest('POST', $url, $switch);
        self::assertResponseStatusCodeSame(202);
        $jobs = self::getContainer()->get(JobRepositoryInterface::class);
        $job = $jobs->findActiveByTypeAndPayloadField(GameserverGameSwitcher::JOB_TYPE, 'instance_id', (string) $id);
        self::assertNotNull($job);
        $path = $root.'/.easywi-games/'.$targetId;
        self::assertSame($path, $job->getPayload()['install_path']);
        self::assertSame($root, $job->getPayload()['source_install_path']);
        self::assertTrue($job->getPayload()['delete_previous_game']);
        self::assertSame([27015, 27016, 27017, 27018], $job->getPayload()['ports']);
        self::assertSame('game,query,rcon,tv', $job->getPayload()['required_ports']);
        self::assertSame([
            ['role' => 'game', 'protocol' => 'udp', 'port' => 27015],
            ['role' => 'query', 'protocol' => 'udp', 'port' => 27016],
            ['role' => 'rcon', 'protocol' => 'tcp', 'port' => 27017],
            ['role' => 'tv', 'protocol' => 'udp', 'port' => 27018],
        ], $job->getPayload()['port_reservations']);
        self::assertSame($originalId, $instance->getTemplate()->getId());
        $client->jsonRequest('POST', $url, $switch);
        self::assertResponseStatusCodeSame(409);

        $this->complete($client, $job, 'failed', ['message' => 'Installation failed.']);
        $instance = self::getContainer()->get(EntityManagerInterface::class)->find(Instance::class, $id);
        self::assertNotNull($instance);
        self::assertSame($originalId, $instance->getTemplate()->getId());
        self::assertSame('original', $instance->getSetupVars()['SERVER_OPTION']);

        $client->jsonRequest('POST', $url, $switch);
        self::assertResponseStatusCodeSame(202);
        $retry = $jobs->findActiveByTypeAndPayloadField(GameserverGameSwitcher::JOB_TYPE, 'instance_id', (string) $id);
        self::assertNotNull($retry);
        $this->complete($client, $retry, 'succeeded', ['template_id' => (string) $targetId, 'install_path' => $path, 'cleanup_state' => 'complete']);
        $instance = self::getContainer()->get(EntityManagerInterface::class)->find(Instance::class, $id);
        self::assertNotNull($instance);
        self::assertSame($targetId, $instance->getTemplate()->getId());
        self::assertSame(InstanceStatus::Stopped, $instance->getStatus());
        self::assertSame(27015, $instance->getAssignedPort());
        self::assertSame(16, $instance->getMaxSlots());
        self::assertSame([], $instance->getSetupVars());
        self::assertSame([], $instance->getConfigOverrides());
        self::assertSame([], $instance->getAddonInstallations());
        self::assertNull($instance->getLockedVersion());
        self::assertSame($root, $instance->getGameSwitchRoot());
        $access = $jobs->findActiveByTypeAndPayloadField('instance.sftp.credentials.reset', 'instance_id', (string) $id);
        self::assertNotNull($access);
        self::assertSame($path, $access->getPayload()['root_path']);
        self::assertFalse($access->getPayload()['rotate']);
        $this->complete($client, $access, 'succeeded', ['root_path' => $path, 'backend' => 'PROFTPD_SFTP']);
        $rebound = self::getContainer()->get(EntityManagerInterface::class)->find(InstanceSftpCredential::class, $credential->getId());
        self::assertNotNull($rebound);
        self::assertSame($path, $rebound->getRootPath());
        self::assertSame($now->getTimestamp(), $rebound->getRevealedAt()?->getTimestamp());

        $client->jsonRequest('POST', $url, ['template_id' => $originalId, 'confirm' => true, 'csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(202);
        $return = $jobs->findActiveByTypeAndPayloadField(GameserverGameSwitcher::JOB_TYPE, 'instance_id', (string) $id);
        self::assertNotNull($return);
        $originalGamePath = $root.'/.easywi-games/'.$originalId;
        self::assertSame($originalGamePath, $return->getPayload()['install_path']);
        self::assertSame([27015], $return->getPayload()['ports']);
        self::assertSame([['role' => 'game', 'protocol' => 'udp', 'port' => 27015]], $return->getPayload()['port_reservations']);
        self::assertSame(27018, self::getContainer()->get(EntityManagerInterface::class)->find(PortBlock::class, $block->getId())?->getEndPort());
        $this->complete($client, $return, 'succeeded', ['template_id' => (string) $originalId, 'install_path' => $originalGamePath, 'cleanup_state' => 'failed']);
        $failedCleanup = self::getContainer()->get(EntityManagerInterface::class)->find(Job::class, $return->getId());
        self::assertSame(JobStatus::Failed, $failedCleanup?->getStatus());
        self::assertSame('GAME_SWITCH_CLEANUP_FAILED', $failedCleanup?->getLastErrorCode());
        $instance = self::getContainer()->get(EntityManagerInterface::class)->find(Instance::class, $id);
        self::assertNotNull($instance);
        self::assertSame($originalId, $instance->getTemplate()->getId());
        self::assertSame([], $instance->getSetupVars());
        self::assertSame([], $instance->getConfigOverrides());
        self::assertSame([], $instance->getAddonInstallations());
        self::assertNull($instance->getLockedVersion());
        self::assertSame(16, $instance->getCurrentSlots());
    }

    /** @param array<string, mixed> $output */
    private function complete(KernelBrowser $client, Job $job, string $status, array $output): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $job = $em->find(Job::class, $job->getId());
        self::assertNotNull($job);
        $now = new \DateTimeImmutable();
        $job->lock(self::NODE, 'switch-test-lock', $now->modify('+10 minutes'));
        $job->claim(self::NODE, $now);
        $job->transitionTo(JobStatus::Claimed);
        $job->transitionTo(JobStatus::Running);
        $em->flush();

        $path = '/api/v1/agent/jobs/'.$job->getId().'/result';
        $body = json_encode(['job_id' => $job->getId(), 'status' => $status, 'output' => $output, 'completed_at' => $now->format(DATE_RFC3339)], JSON_THROW_ON_ERROR);
        $nonce = bin2hex(random_bytes(16));
        $timestamp = $now->format(DATE_RFC3339);
        $signature = hash_hmac('sha256', AgentSignatureVerifier::buildSignaturePayload(self::NODE, 'POST', $path, $timestamp, $nonce, $body), self::SECRET);
        $encode = static fn (string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $container = self::getContainer();
        $claims = ['iss' => $container->getParameter('app.agent_jwt_issuer'), 'aud' => $container->getParameter('app.agent_jwt_audience'), 'sub' => self::NODE, 'iat' => $now->getTimestamp(), 'exp' => $now->getTimestamp() + 60, 'jti' => $nonce];
        $token = $encode('{"alg":"HS256"}').'.'.$encode(json_encode($claims, JSON_THROW_ON_ERROR));
        $token .= '.'.$encode(hash_hmac('sha256', $token, self::SECRET, true));
        $client->request('POST', $path, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_AGENT_ID' => self::NODE,
            'HTTP_X_TIMESTAMP' => $timestamp,
            'HTTP_X_NONCE' => $nonce,
            'HTTP_X_SIGNATURE' => $signature,
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ], content: $body);
        self::assertResponseIsSuccessful();
    }
}
