<?php

declare(strict_types=1);

namespace App\Module\Core\Application\Webhook;

use Symfony\Component\HttpFoundation\IpUtils;

final class OutboundWebhookUrl
{
    /** Block local, special-use, multicast and IPv4-embedding networks. */
    public const array BLOCKED_NETWORKS = [
        ...IpUtils::PRIVATE_SUBNETS,
        '192.0.0.0/24', '192.88.99.0/24', '224.0.0.0/4',
        '::/3', '4000::/2', '8000::/1', '2001::/23', '3fff::/20',
    ];

    public static function valid(string $url): bool
    {
        if (strlen($url) > 2048 || 1 === preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || false === filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || 'https' !== strtolower($parts['scheme'] ?? '')
            || (isset($parts['port']) && 443 !== $parts['port'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isAllowedIp($host);
        }

        return str_contains($host, '.') && !str_ends_with($host, '.')
            && 1 !== preg_match('/(?:^|\.)(?:localhost|local|internal|home\.arpa)$/D', $host)
            && 1 !== preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))*$/iD', $host)
            && false !== filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);
    }

    public static function isAllowedIp(string $ip): bool
    {
        return false !== filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
            && !IpUtils::checkIp($ip, self::BLOCKED_NETWORKS);
    }
}
