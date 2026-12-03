<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Extension\Event\JobAfterResultEvent;
use App\Module\Core\Application\Webhook\DeliverOutboundWebhooks;
use App\Module\Core\Application\Webhook\OutboundWebhookSettings;
use App\Module\Core\Application\Webhook\OutboundWebhookTransport;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\JobResult;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\JobResultStatus;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\PanelAdmin\UI\Controller\Admin\AdminWebhookController;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[WithEnvironmentVariable('DATABASE_URL', 'sqlite:///:memory:')]
#[WithEnvironmentVariable('APP_ENCRYPTION_KEYS', 'v1:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=')]
#[WithEnvironmentVariable('ACTIVE_ENCRYPTION_KEY_ID', 'v1')]
final class OutboundWebhookTest extends KernelTestCase
{
    private const string DESTINATION = 'https://93.184.216.34/callback?token=sample';
    private const string KEY = '3wZmWMbqgNQUkrrwVjd3QiH2esXZdEm6';

    public function testRecordedJobUsesStableIdentifierAndRetriesWithoutLeakingOutput(): void
    {
        $em = $this->bootDatabase();
        $connection = $em->getConnection();
        $settings = self::getContainer()->get(OutboundWebhookSettings::class);
        $settings->update(true, ['job.succeeded'], self::DESTINATION, self::KEY);
        $em->flush();
        $stored = (string) $connection->fetchOne("SELECT value FROM app_settings WHERE setting_key = 'outbound_webhook'");
        self::assertStringNotContainsString(self::DESTINATION, $stored);
        self::assertStringNotContainsString(self::KEY, $stored);

        $now = new \DateTimeImmutable();
        $job = $this->recordJob('sniper.install', JobResultStatus::Succeeded, $now);
        $this->recordJob('instance.disk.scan', JobResultStatus::Succeeded, $now);
        $this->recordJob('instance.create', JobResultStatus::Failed, $now);
        self::assertSame([], $connection->fetchFirstColumn('SELECT id FROM outbound_webhook_deliveries'));
        $em->flush();
        self::assertSame([$job->getId()], $connection->fetchFirstColumn('SELECT id FROM outbound_webhook_deliveries'));
        $now = $now->modify('+1 minute');

        $requests = 0;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, $job, $now): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame(self::DESTINATION, $url);
            self::assertSame(0, $options['max_redirects']);
            self::assertSame('*', $options['no_proxy']);
            self::assertTrue($options['verify_host']);
            self::assertTrue($options['verify_peer']);
            self::assertSame(3.0, $options['max_duration']);
            $body = $options['body'];
            self::assertIsString($body);
            $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['id', 'event', 'occurred_at', 'job'], array_keys($payload));
            self::assertSame('job.succeeded', $payload['event']);
            self::assertSame($job->getId(), $payload['id']);
            self::assertSame(['id' => $job->getId(), 'type' => $job->getType()], $payload['job']);
            self::assertStringNotContainsString('secret-value', $body);
            $timestamp = (string) (0 === $requests ? $now : $now->modify('+2 minutes'))->getTimestamp();
            $headers = array_map('strtolower', $options['headers']);
            self::assertContains('x-easywi-delivery: '.$job->getId(), $headers);
            self::assertContains('x-easywi-timestamp: '.$timestamp, $headers);
            self::assertContains('x-easywi-signature: sha256='.hash_hmac('sha256', $timestamp.'.'.$body, self::KEY), $headers);

            return new MockResponse('', ['http_code' => 1 === ++$requests ? 503 : 204]);
        });
        $clock = new MockClock($now);
        $worker = new DeliverOutboundWebhooks($connection, $settings, new OutboundWebhookTransport($client), $clock);

        self::assertSame('failed', $worker->runNow('system', $worker->type())->status);
        self::assertSame(0, $requests);
        self::assertSame('success', $worker->runDue()->status);
        self::assertSame('pending', $worker->recent()[0]['status']);
        self::assertSame('http_503', $worker->recent()[0]['outcome']);
        $clock->modify('+1 minute');
        self::assertSame('skipped', $worker->runDue()->status);
        self::assertSame(1, $requests);
        $clock->modify('+1 minute');
        self::assertSame('success', $worker->runDue()->status);
        self::assertSame('delivered', $worker->recent()[0]['status']);
        self::assertSame(2, (int) $worker->recent()[0]['attempts']);
        self::assertSame(2, $requests);

        $this->recordJob('instance.game.switch', JobResultStatus::Succeeded, $now);
        $em->flush();
        $settings->update(true, ['job.succeeded'], 'https://93.184.216.35/callback', '');
        $em->flush();
        $clock->modify('+1 minute');
        $worker->runDue();
        $statuses = $connection->fetchFirstColumn('SELECT status FROM outbound_webhook_deliveries ORDER BY status');
        self::assertSame(['delivered', 'skipped'], $statuses);
        self::assertSame(2, $requests);
        $clock->modify('+8 days');
        $worker->runDue();
        self::assertSame([], $worker->recent());
    }

    public function testSecretsAreNeverRenderedAndSuperadminMustPresentCsrf(): void
    {
        $em = $this->bootDatabase();
        $request = Request::create('/admin/webhooks', 'POST', [
            'enabled' => '1',
            'events' => ['job.failed'],
            'destination' => self::DESTINATION,
            'shared_secret' => self::KEY,
        ]);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $stack = self::getContainer()->get(RequestStack::class);
        $stack->push($request);
        try {
            $controller = self::getContainer()->get(AdminWebhookController::class);
            $request->attributes->set('current_user', new User('admin@example.test', UserType::Admin));
            try {
                $controller->save($request);
                self::fail('Ordinary admin could change installation settings.');
            } catch (AccessDeniedHttpException $exception) {
                self::assertSame(403, $exception->getStatusCode());
            }

            $superadmin = new User('superadmin@example.test', UserType::Superadmin);
            $superadmin->setPasswordHash('fixture-only');
            $em->persist($superadmin);
            $em->flush();
            $request->attributes->set('current_user', $superadmin);
            $denied = $controller->save($request);
            self::assertSame(403, $denied->getStatusCode());
            self::assertStringNotContainsString(self::KEY, (string) $denied->getContent());

            $token = self::getContainer()->get(CsrfTokenManagerInterface::class)->getToken('admin_webhook_settings');
            $request->request->set('_token', $token->getValue());
            self::assertSame(303, $controller->save($request)->getStatusCode());
            $page = $controller->index($request);
            self::assertSame(200, $page->getStatusCode());
            self::assertTrue($page->headers->hasCacheControlDirective('no-store'));
            self::assertStringNotContainsString(self::KEY, (string) $page->getContent());
            self::assertStringNotContainsString(self::DESTINATION, (string) $page->getContent());
        } finally {
            $stack->pop();
        }
    }

    /** @return iterable<string, array{bool, string}> */
    public static function settingsChanges(): iterable
    {
        yield 'disable' => [false, ''];
        yield 'rotate' => [true, 'https://93.184.216.35/callback'];
    }

    #[DataProvider('settingsChanges')]
    public function testSettingsChangesDuringDeliverySkipTheRestOfTheOldRevision(bool $enabled, string $destination): void
    {
        $em = $this->bootDatabase();
        $connection = $em->getConnection();
        $settings = self::getContainer()->get(OutboundWebhookSettings::class);
        $settings->update(true, ['job.succeeded'], self::DESTINATION, self::KEY);
        $em->flush();

        $now = new \DateTimeImmutable();
        $this->recordJob('instance.start', JobResultStatus::Succeeded, $now);
        $this->recordJob('instance.stop', JobResultStatus::Succeeded, $now);
        $em->flush();

        $requests = 0;
        $client = new MockHttpClient(static function (string $method, string $url) use ($settings, $em, $enabled, $destination, &$requests): MockResponse {
            ++$requests;
            self::assertSame(self::DESTINATION, $url);
            $settings->update($enabled, ['job.succeeded'], $destination, '');
            $em->flush();

            return new MockResponse('', ['http_code' => 204]);
        });
        $clock = new MockClock($now->modify('+1 minute'));
        $worker = new DeliverOutboundWebhooks($connection, $settings, new OutboundWebhookTransport($client), $clock);

        self::assertSame('success', $worker->runDue()->status);
        self::assertSame(1, $requests);
        self::assertSame(['delivered', 'skipped'], $connection->fetchFirstColumn('SELECT status FROM outbound_webhook_deliveries ORDER BY status'));
        $skipped = $connection->fetchAssociative("SELECT outcome, attempts FROM outbound_webhook_deliveries WHERE status = 'skipped'");
        self::assertIsArray($skipped);
        self::assertSame('settings_changed', $skipped['outcome']);
        self::assertSame(0, (int) $skipped['attempts']);
    }

    public function testTransportBlocksLocalTargetsAndDoesNotFollowRedirects(): void
    {
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://127.0.0.1/next']]);
        });
        $transport = new OutboundWebhookTransport($client);
        $now = new \DateTimeImmutable();
        foreach ([
            'http://example.test/endpoint', 'https://127.0.0.1/endpoint', 'https://169.254.169.254/endpoint',
            'https://[::ffff:127.0.0.1]/endpoint', 'https://service.internal/endpoint', 'https://example.test:444/endpoint',
            'https://sample@example.test/endpoint', 'https://example.test/bad\\path', "https://foo.example/line\nbreak",
        ] as $url) {
            self::assertSame(
                ['outcome' => 'invalid_destination', 'retry' => false],
                $transport->send($url, self::KEY, 'id', 'job.failed', 'instance.start', $now, $now),
                $url,
            );
        }
        self::assertSame(0, $requests);
        self::assertSame(
            ['outcome' => 'http_302', 'retry' => false],
            $transport->send(self::DESTINATION, self::KEY, 'id', 'job.failed', 'instance.start', $now, $now),
        );
        self::assertSame(1, $requests);
    }

    public function testTransportPinsTheCheckedAddressFromItsBoundedResolver(): void
    {
        $resolver = tempnam(sys_get_temp_dir(), 'easywi-webhook-resolver-');
        self::assertIsString($resolver);
        $previousPhp = getenv('PHP_BINARY');
        try {
            file_put_contents($resolver, <<<'SH'
                #!/bin/sh
                case "$4" in
                    public-hook.example.test) printf '93.184.216.34';;
                    blocked-hook.example.test) printf '93.184.216.34\n93.184.216.35\n93.184.216.36\n93.184.216.37\n93.184.216.38\n93.184.216.39\n127.0.0.1';;
                    fallback-hook.example.test) printf '93.184.216.34\n93.184.216.35\n2001:4860:4860::8888';;
                    retry-hook.example.test) printf '93.184.216.34\n2001:4860:4860::8888';;
                    changed-peer.example.test) printf '93.184.216.34';;
                    capped-hook.example.test) printf '93.184.216.34\n93.184.216.35\n93.184.216.36\n93.184.216.37\n93.184.216.38\n93.184.216.39\n93.184.216.40\n2001:4860:4860::8888';;
                    *) exit 1;;
                esac
                SH);
            self::assertTrue(chmod($resolver, 0700));
            putenv('PHP_BINARY='.$resolver);

            $requests = [];
            $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
                $host = parse_url($url, PHP_URL_HOST);
                self::assertIsString($host);
                self::assertSame('POST', $method);
                self::assertSame([$host], array_keys($options['resolve']));
                $ip = $options['resolve'][$host];
                $requests[$host][] = $options;
                self::assertSame(0, $options['max_redirects']);
                self::assertSame('*', $options['no_proxy']);
                self::assertTrue($options['verify_host']);
                self::assertTrue($options['verify_peer']);
                self::assertSame($options['timeout'], $options['max_duration']);
                self::assertGreaterThan(0.0, $options['max_duration']);
                self::assertLessThanOrEqual(3.0, $options['max_duration']);
                if ($host === 'capped-hook.example.test' || ($host === 'fallback-hook.example.test' && $ip === '93.184.216.34')) {
                    throw new TransportException('Connection failed in test fixture.');
                }

                return new MockResponse('', [
                    'http_code' => $host === 'retry-hook.example.test' ? 503 : 204,
                    'primary_ip' => $host === 'changed-peer.example.test' ? '93.184.216.35' : $ip,
                ]);
            });
            $transport = new OutboundWebhookTransport($client);
            $now = new \DateTimeImmutable();
            self::assertSame(
                ['outcome' => 'invalid_destination', 'retry' => false],
                $transport->send('https://blocked-hook.example.test/', self::KEY, 'id', 'job.failed', 'instance.start', $now, $now),
            );
            self::assertSame([], $requests);
            self::assertSame(
                ['outcome' => 'delivered', 'retry' => false],
                $transport->send('https://public-hook.example.test/', self::KEY, 'id', 'job.failed', 'instance.start', $now, $now),
            );
            self::assertSame(['public-hook.example.test' => '93.184.216.34'], $requests['public-hook.example.test'][0]['resolve']);

            self::assertSame(
                ['outcome' => 'delivered', 'retry' => false],
                $transport->send('https://fallback-hook.example.test/', self::KEY, 'id', 'job.failed', 'instance.start', $now, $now),
            );
            $fallback = $requests['fallback-hook.example.test'];
            self::assertCount(2, $fallback);
            self::assertSame(['fallback-hook.example.test' => '93.184.216.34'], $fallback[0]['resolve']);
            self::assertSame(['fallback-hook.example.test' => '2001:4860:4860::8888'], $fallback[1]['resolve']);
            self::assertLessThanOrEqual(1.0, $fallback[0]['max_duration']);
            self::assertSame($fallback[0]['body'], $fallback[1]['body']);
            self::assertSame($fallback[0]['headers'], $fallback[1]['headers']);

            self::assertSame(
                ['outcome' => 'http_503', 'retry' => true],
                $transport->send('https://retry-hook.example.test/', self::KEY, 'id', 'job.failed', 'instance.start', $now, $now),
            );
            self::assertCount(1, $requests['retry-hook.example.test']);

            self::assertSame(
                ['outcome' => 'transport_error', 'retry' => true],
                $transport->send('https://changed-peer.example.test/', self::KEY, 'id', 'job.failed', 'instance.start', $now, $now),
            );
            self::assertCount(1, $requests['changed-peer.example.test']);

            self::assertSame(
                ['outcome' => 'transport_error', 'retry' => true],
                $transport->send('https://capped-hook.example.test/', self::KEY, 'id', 'job.failed', 'instance.start', $now, $now),
            );
            self::assertCount(6, $requests['capped-hook.example.test']);
            self::assertSame(['capped-hook.example.test' => '2001:4860:4860::8888'], $requests['capped-hook.example.test'][1]['resolve']);
        } finally {
            putenv(false === $previousPhp ? 'PHP_BINARY' : 'PHP_BINARY='.$previousPhp);
            unlink($resolver);
        }
    }

    private function bootDatabase(): EntityManagerInterface
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        return $em;
    }

    private function recordJob(string $type, JobResultStatus $status, \DateTimeImmutable $completedAt): Job
    {
        $job = new Job($type, ['password' => 'secret-value']);
        $agent = new Agent('webhook-node', ['key_id' => 'v1', 'nonce' => 'nonce', 'ciphertext' => 'ciphertext']);
        $event = new JobAfterResultEvent($job, new JobResult($job, $status, ['password' => 'secret-value'], $completedAt), $agent);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch($event, 'extension.job.after_result');

        return $job;
    }
}
