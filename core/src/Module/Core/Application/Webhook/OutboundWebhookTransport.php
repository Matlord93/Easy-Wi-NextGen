<?php

declare(strict_types=1);

namespace App\Module\Core\Application\Webhook;

use App\Infrastructure\Config\ScalarValue;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class OutboundWebhookTransport
{
    private const float HTTP_SECONDS = 3.0;
    private const int MAX_ADDRESS_ATTEMPTS = 6;

    private const string DNS_LOOKUP = <<<'PHP'
        $host = $argv[1];
        $ipv4 = @gethostbynamel($host) ?: [];
        $ipv6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');
        echo implode("\n", [...$ipv4, ...$ipv6]);
        PHP;

    public function __construct(private ?HttpClientInterface $client = null)
    {
    }

    /** @return array{outcome: string, retry: bool} */
    public function send(
        #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] string $secret,
        string $id,
        string $eventName,
        string $jobType,
        \DateTimeImmutable $occurredAt,
        \DateTimeImmutable $now,
    ): array {
        if (!OutboundWebhookUrl::valid($url)) {
            return ['outcome' => 'invalid_destination', 'retry' => false];
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host)) {
            return ['outcome' => 'invalid_destination', 'retry' => false];
        }
        $host = strtolower($host);
        $address = trim($host, '[]');
        $literal = false !== filter_var($address, FILTER_VALIDATE_IP);
        $addresses = $literal ? [$address] : self::resolve($host);
        foreach ($addresses as $candidate) {
            if (!OutboundWebhookUrl::isAllowedIp($candidate)) {
                return ['outcome' => 'invalid_destination', 'retry' => false];
            }
        }
        if ($addresses === []) {
            return ['outcome' => 'transport_error', 'retry' => true];
        }
        $addresses = self::attemptAddresses($addresses);

        $body = json_encode([
            'id' => $id,
            'event' => $eventName,
            'occurred_at' => $occurredAt->format(\DateTimeInterface::ATOM),
            'job' => ['id' => $id, 'type' => $jobType],
        ], JSON_THROW_ON_ERROR);
        $timestamp = (string) $now->getTimestamp();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        // Pin only one vetted address for each request and keep Symfony's private network checks.
        $client = new NoPrivateNetworkHttpClient($this->client ?? HttpClient::create(), OutboundWebhookUrl::BLOCKED_NETWORKS);
        $headers = [
            'Content-Type' => 'application/json',
            'X-EasyWi-Delivery' => $id,
            'X-EasyWi-Event' => $eventName,
            'X-EasyWi-Timestamp' => $timestamp,
            'X-EasyWi-Signature' => 'sha256='.$signature,
        ];
        $count = count($addresses);
        $deadline = (float) hrtime(true) / 1e9 + self::HTTP_SECONDS;
        foreach ($addresses as $index => $ip) {
            // Share one deadline so a timed-out connection still leaves time for another address.
            $remaining = $deadline - (float) hrtime(true) / 1e9;
            $timeout = $count === 1 ? self::HTTP_SECONDS : $remaining / (float) ($count - $index);
            if ($timeout < 0.001) {
                break;
            }
            $expectedAddress = inet_pton($ip);
            $response = null;
            try {
                $response = $client->request('POST', $url, [
                    'headers' => $headers,
                    'body' => $body,
                    'timeout' => $timeout,
                    'max_duration' => $timeout,
                    'max_redirects' => 0,
                    'verify_host' => true,
                    'verify_peer' => true,
                    'no_proxy' => '*',
                    'resolve' => $literal ? [] : [$host => $ip],
                    'buffer' => false,
                    'extra' => ['trace_content' => false],
                    'on_progress' => static function (int $downloaded, int $size, array $info) use ($expectedAddress): void {
                        $actual = ScalarValue::text($info['primary_ip'] ?? null);
                        if ($actual !== '' && inet_pton($actual) !== $expectedAddress) {
                            throw new TransportException('Webhook connection did not use the checked address.');
                        }
                    },
                ]);
                $status = $response->getStatusCode();
            } catch (TransportExceptionInterface) {
                continue;
            } catch (ExceptionInterface) {
                break;
            } finally {
                $response?->cancel();
            }

            return [
                'outcome' => $status >= 200 && $status <= 299 ? 'delivered' : 'http_'.$status,
                'retry' => 408 === $status || 429 === $status || ($status >= 500 && $status <= 599),
            ];
        }

        return ['outcome' => 'transport_error', 'retry' => true];
    }

    /**
     * @param list<string> $addresses Resolver order puts IPv4 addresses before IPv6.
     * @return list<string>
     */
    private static function attemptAddresses(array $addresses): array
    {
        $firstIpv6 = array_find_key($addresses, static fn (string $ip): bool => str_contains($ip, ':'));
        if ($firstIpv6 !== null && $firstIpv6 > 1) {
            $ipv6 = array_splice($addresses, $firstIpv6, 1);
            array_splice($addresses, 1, 0, $ipv6);
        }

        return array_slice($addresses, 0, self::MAX_ADDRESS_ATTEMPTS);
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $php = (new PhpExecutableFinder())->find(false);
        if (false === $php) {
            return [];
        }
        try {
            // Before the HTTP timeout starts, libc DNS lookups can otherwise block the scheduler.
            $lookup = new Process([$php, '-r', self::DNS_LOOKUP, '--', $host], timeout: 2);
            if ($lookup->run() !== 0) {
                return [];
            }

            $output = trim($lookup->getOutput());

            return $output === '' ? [] : array_values(array_unique(explode("\n", $output)));
        } catch (ProcessException) {
            return [];
        }
    }
}
