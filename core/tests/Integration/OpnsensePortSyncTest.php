<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Module\Core\Application\EncryptionService;
use App\Module\Core\Application\SecretsCryptoInterface;
use App\Module\Core\Application\Scheduler\ScheduleHandlerRegistry;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\OpnsenseDnatClient;
use App\Module\Gameserver\Application\OpnsenseEndpoints;
use App\Module\Gameserver\Application\OpnsenseInstancePorts;
use App\Module\Gameserver\Application\OpnsensePortSync;
use App\Module\Gameserver\Application\OpnsenseProvisioningSubscriber;
use App\Module\Gameserver\Application\OpnsenseScheduleHandler;
use App\Module\Gameserver\Application\OpnsenseSettings;
use App\Module\Gameserver\UI\Controller\Admin\AdminOpnsenseController;
use App\Module\Ports\Domain\Entity\PortAllocation;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class OpnsensePortSyncTest extends KernelTestCase
{
    private array $previousDatabase;

    protected function setUp(): void
    {
        $this->previousDatabase = [$_SERVER['DATABASE_URL'] ?? null, $_ENV['DATABASE_URL'] ?? null];
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = 'sqlite:///:memory:';
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        foreach (['SERVER', 'ENV'] as $index => $global) {
            if ($this->previousDatabase[$index] === null) {
                unset($GLOBALS['_'.$global]['DATABASE_URL']);
            } else {
                $GLOBALS['_'.$global]['DATABASE_URL'] = $this->previousDatabase[$index];
            }
        }
        parent::tearDown();
    }

    public function testConnectionTestRequiresItsOwnCsrfTokenAndLeavesRulesUntouched(): void
    {
        $container = self::getContainer();
        $crypto = $container->get(SecretsCryptoInterface::class);
        $legacyEncryption = new EncryptionService(null, null);
        $calls = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            self::assertSame('*', $options['no_proxy']);
            self::assertSame(0, $options['max_redirects']);
            $calls[] = [$method, $url, json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR)];

            return count($calls) === 1
                ? new MockResponse('{"rows":[],"total":0}')
                : new MockResponse('{"error":"fixture-secret"}', ['http_code' => 401]);
        });
        $container->set(OpnsenseDnatClient::class, new OpnsenseDnatClient($http, $legacyEncryption, $crypto));

        $em = $container->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $settings = new OpnsenseSettings($em);
        $settings->save([
            'enabled' => true,
            'url' => 'http://100.64.0.1:8443',
            'key' => 'fixture-key',
            'secret' => $crypto->encrypt('fixture-secret'),
            'revision' => 'fixture-revision',
        ]);
        $state = ['revision' => 'fixture-revision', 'rules' => []];
        $settings->save($state, 'state');
        $admin = new User('opnsense-admin@example.test', UserType::Admin);
        $admin->setPasswordHash('synthetic-hash');
        $em->persist($admin);
        $em->flush();

        $request = Request::create('/admin/gameservers/opnsense/test', 'POST');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $stack = $container->get(RequestStack::class);
        $stack->push($request);
        try {
            $controller = $container->get(AdminOpnsenseController::class);
            $csrf = $container->get(CsrfTokenManagerInterface::class);
            $request->attributes->set('current_user', new User('customer@example.test', UserType::Customer));
            $request->request->set('_token', $csrf->getToken('opnsense_test')->getValue());
            try {
                $controller->testConnection($request);
                self::fail('Customers must not test OPNsense credentials.');
            } catch (AccessDeniedHttpException) {
                self::assertSame([], $calls);
            }

            $request->attributes->set('current_user', $admin);
            $request->request->set('_token', $csrf->getToken('opnsense_settings')->getValue());
            try {
                $controller->testConnection($request);
                self::fail('The settings token must not authorize connection tests.');
            } catch (BadRequestHttpException) {
                self::assertSame([], $calls);
            }

            $request->request->set('_token', $csrf->getToken('opnsense_test')->getValue());
            $connectionRequest = ['POST', 'http://100.64.0.1:8443/api/firewall/d_nat/search_rule', ['current' => 1, 'rowCount' => 1]];
            self::assertSame(303, $controller->testConnection($request)->getStatusCode());
            self::assertSame([$connectionRequest], $calls);
            self::assertSame($state, $settings->read('state'));
            $diagnostics = $settings->read('diagnostics');
            self::assertTrue($diagnostics['health']['ok']);
            self::assertSame('fixture-revision', $diagnostics['health']['revision']);
            self::assertSame('connection_test', $diagnostics['history'][0]['event']);
            self::assertSame('manual', $diagnostics['history'][0]['source']);

            self::assertSame(303, $controller->testConnection($request)->getStatusCode());
            self::assertSame([$connectionRequest, $connectionRequest], $calls);
            self::assertSame($state, $settings->read('state'));
            $diagnostics = $settings->read('diagnostics');
            self::assertFalse($diagnostics['health']['ok']);
            self::assertStringContainsString('401', $diagnostics['health']['message']);
            self::assertStringNotContainsString('fixture-secret', json_encode($diagnostics, JSON_THROW_ON_ERROR));
        } finally {
            $stack->pop();
        }
    }

    #[TestWith([false, false], 'allocation removed')]
    #[TestWith([false, true], 'port block released')]
    #[TestWith([true, false], 'module disabled')]
    public function testAppliesOnlyEligiblePortsRetriesFailedApplyAndRemovesObsoleteRules(bool $disable, bool $useBlock): void
    {
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        self::assertInstanceOf(
            OpnsenseScheduleHandler::class,
            $container->get(ScheduleHandlerRegistry::class)->get('opnsense.gameserver.sync'),
        );

        $customer = new User('opnsense-test@example.test', UserType::Customer);
        $customer->setPasswordHash('synthetic-hash');
        $node = new Agent('opnsense-test', []);
        $requiredPorts = [['name' => 'game', 'protocol' => 'tcp']];
        if ($useBlock) {
            $requiredPorts[] = ['name' => 'rcon', 'protocol' => 'tcp'];
        }
        $template = new Template('test-game', 'Test game', null, null, null, $requiredPorts, '', [], [], [], [], '', '', [], []);
        foreach ([$customer, $node, $template] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        $instance = new Instance($customer, $template, $node, 100, 512, 1024, null, InstanceStatus::Stopped);
        $instance->setAssignedPort(25565);
        $crypto = new EncryptionService('test', 'test:'.base64_encode(random_bytes(32)));
        $settings = new OpnsenseSettings($em);
        $settings->save([
            'enabled' => true,
            'url' => 'https://firewall.example.test',
            'key' => 'synthetic-key',
            'secret' => $crypto->encrypt('synthetic-secret'),
            'owner' => 'test-owner',
            'revision' => 'test-revision',
            'interface' => 'wan',
            'public_ip' => '203.0.113.1',
            'destination' => '203.0.113.1',
            'start' => 25560,
            'end' => 25580,
            'roles' => ['game'],
            'nodes' => [$node->getId() => '192.168.10.20'],
        ]);

        $manualId = '11111111-1111-1111-1111-111111111111';
        $gameId = '22222222-2222-2222-2222-222222222222';
        $rows = [$manualId => [
            'uuid' => $manualId,
            'descr' => 'Manually configured rule',
            'interface' => 'wan',
            'destination.network' => '203.0.113.1',
            'destination.port' => '443',
        ]];
        $calls = [];
        $applyFails = true;
        $addFails = false;
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$rows, &$calls, &$applyFails, &$addFails, $gameId): MockResponse {
            self::assertStringStartsWith('https://firewall.example.test/api/firewall/d_nat/', $url);
            $action = substr($url, strlen('https://firewall.example.test/api/firewall/d_nat/'));
            $calls[] = $action;
            self::assertSame('POST', $method);

            switch ($action) {
                case 'search_rule':
                    $page = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
                    self::assertSame(['current' => 1, 'rowCount' => -1], $page);

                    return new MockResponse(json_encode(['rows' => array_values($rows), 'total' => count($rows)], JSON_THROW_ON_ERROR));
                case 'add_rule':
                    $rule = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR)['rule'];
                    self::assertSame('wan', $rule['interface']);
                    self::assertSame('inet', $rule['ipprotocol']);
                    self::assertSame('tcp', $rule['protocol']);
                    self::assertSame(['network' => '203.0.113.1', 'port' => '25565'], $rule['destination']);
                    self::assertSame('192.168.10.20', $rule['target']);
                    self::assertSame('25565', $rule['local-port']);
                    self::assertSame('rule', $rule['pass']);
                    self::assertSame('disable', $rule['natreflection']);
                    if ($addFails) {
                        return new MockResponse('{"result":"failed"}');
                    }
                    $rows[$gameId] = ['uuid' => $gameId] + $rule + [
                        'destination.network' => $rule['destination']['network'],
                        'destination.port' => $rule['destination']['port'],
                    ];

                    return new MockResponse('{"result":"saved"}');
                case 'apply':
                    return new MockResponse($applyFails ? '{"status":"failed"}' : '{"status":"OK"}');
                case 'del_rule/'.$gameId:
                    unset($rows[$gameId]);

                    return new MockResponse('{"result":"deleted"}');
                default:
                    self::fail('Unexpected OPNsense action '.$action);
            }
        });
        $sync = new OpnsensePortSync(
            $settings,
            new OpnsenseDnatClient($http, $crypto, $container->get(SecretsCryptoInterface::class)),
            $em->getRepository(Instance::class),
            $container->get(OpnsenseInstancePorts::class),
            new LockFactory(new InMemoryStore()),
        );

        $endpoints = $container->get(OpnsenseEndpoints::class);
        $pendingEndpoint = ['host' => null, 'port' => null];
        self::assertSame($pendingEndpoint, $endpoints->customerEndpoint($instance));
        self::assertSame('192.168.10.20:25565', $endpoints->internalEndpoint($instance));

        $trigger = new OpnsenseProvisioningSubscriber($sync, new NullLogger());
        $em->getEventManager()->addEventListener([Events::onFlush], $trigger);
        $em->getConnection()->beginTransaction();
        $em->persist($instance);
        if ($useBlock) {
            $pool = new PortPool($node, 'OPNsense test pool', 'game', 25560, 25580);
            $em->persist($pool);
            $assignment = new PortBlock($pool, $customer, 25565, 25566);
            $assignment->assignInstance($instance);
            $instance->setPortBlockId($assignment->getId());
        } else {
            $assignment = new PortAllocation($instance, $node, 'game', 'tcp', 25565, 'first-fit', true);
            $rcon = new PortAllocation($instance, $node, 'rcon', 'tcp', 25575, 'first-fit', true);
            $em->persist($rcon);
        }
        $em->persist($assignment);
        $em->flush();

        $trigger->synchronizeCommittedChanges();
        self::assertSame([], $calls);
        $em->getConnection()->commit();
        $trigger->synchronizeCommittedChanges();
        self::assertSame(['search_rule', 'add_rule', 'apply'], $calls);
        self::assertTrue($settings->read('state')['dirty']);
        self::assertEmpty($settings->read('state')['rules'] ?? []);
        self::assertSame($pendingEndpoint, $endpoints->customerEndpoint($instance));
        $diagnostics = $settings->read('diagnostics');
        self::assertSame('test-revision', $diagnostics['health']['revision']);
        self::assertTrue($diagnostics['health']['ok'], 'A successful rule search verifies connectivity even if apply fails.');
        self::assertGreaterThanOrEqual(0, $diagnostics['health']['duration_ms']);
        self::assertFalse($diagnostics['sync']['ok']);
        self::assertSame('sync_failed', $diagnostics['history'][0]['event']);
        self::assertSame('provisioning', $diagnostics['history'][0]['source']);

        $calls = [];
        $applyFails = false;
        self::assertTrue($sync->run());
        self::assertSame(['search_rule', 'apply'], $calls);
        $state = $settings->read('state');
        self::assertSame('test-revision', $state['revision']);
        self::assertCount(1, $state['rules']);
        self::assertSame($instance->getId(), $state['rules'][0]['instance']);
        self::assertSame(25565, $state['rules'][0]['port']);
        self::assertSame(['host' => '203.0.113.1', 'port' => 25565], $endpoints->customerEndpoint($instance));
        self::assertSame('192.168.10.20:25565', $endpoints->internalEndpoint($instance));
        $diagnostics = $settings->read('diagnostics');
        self::assertTrue($diagnostics['health']['ok']);
        self::assertTrue($diagnostics['sync']['ok']);
        self::assertSame('sync_succeeded', $diagnostics['history'][0]['event']);
        self::assertSame('scheduler', $diagnostics['history'][0]['source']);
        $events = array_column($diagnostics['history'], 'event');
        self::assertContains('applied', $events);
        self::assertContains('rule_added', $events);
        self::assertContains('sync_failed', $events);

        $calls = [];
        self::assertTrue($sync->run());
        self::assertSame(['search_rule'], $calls);

        if ($useBlock) {
            $calls = [];
            $replacement = new Template('control-only', 'Control only', null, null, null, [['name' => 'rcon', 'protocol' => 'tcp']], '', [], [], [], [], '', '', [], []);
            $em->persist($replacement);
            $instance->activateGame($replacement, '/srv/test-game');
            $em->flush();
            $trigger->synchronizeCommittedChanges();
            self::assertSame(['search_rule', 'del_rule/'.$gameId, 'apply'], $calls);
            self::assertSame([], $settings->read('state')['rules']);

            $calls = [];
            $instance->activateGame($template, '/srv/test-game');
            $em->flush();
            $trigger->synchronizeCommittedChanges();
            self::assertSame(['search_rule', 'add_rule', 'apply'], $calls);
            self::assertSame(25565, $settings->read('state')['rules'][0]['port']);
        }

        if ($disable) {
            $calls = [];
            $rows[$gameId]['target'] = '192.168.10.21';
            $addFails = true;
            try {
                $sync->run();
                self::fail('The replacement rule was rejected.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('abgelehnt', $error->getMessage());
            }
            self::assertSame(['search_rule', 'del_rule/'.$gameId, 'apply', 'add_rule'], $calls);
            self::assertSame($pendingEndpoint, $endpoints->customerEndpoint($instance));
            $addFails = false;
            self::assertTrue($sync->run());

            $calls = [];
            $rows[$manualId]['destination.network'] = '203.0.113.0/24';
            $rows[$manualId]['destination.port'] = '25565';
            try {
                $sync->run();
                self::fail('The manually configured CIDR overlaps the game port.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('25565', $error->getMessage());
            }
            self::assertSame(['search_rule', 'del_rule/'.$gameId, 'apply'], $calls);
            self::assertSame($pendingEndpoint, $endpoints->customerEndpoint($instance));
            $rows[$manualId]['destination.port'] = '443';
            self::assertTrue($sync->run());
        }

        $calls = [];
        if ($disable) {
            $config = $settings->read();
            $config['enabled'] = false;
            $settings->save($config);
        } elseif ($assignment instanceof PortBlock) {
            $assignment->releaseInstance();
            $instance->setPortBlockId(null);
        } else {
            $em->remove($assignment);
            $em->remove($rcon);
        }
        $em->flush();
        self::assertTrue($sync->run());
        self::assertSame(['search_rule', 'del_rule/'.$gameId, 'apply'], $calls);
        self::assertSame([$manualId], array_keys($rows));
        self::assertSame([], $settings->read('state')['rules']);
        self::assertSame($disable ? null : $pendingEndpoint, $endpoints->customerEndpoint($instance));
        $diagnostics = $settings->read('diagnostics');
        self::assertContains('rule_removed', array_column($diagnostics['history'], 'event'));
        self::assertStringNotContainsString('synthetic-secret', json_encode($diagnostics, JSON_THROW_ON_ERROR));

        if ($disable) {
            $calls = [];
            self::assertFalse($sync->run());
            self::assertSame([], $calls);
        }
    }
}
