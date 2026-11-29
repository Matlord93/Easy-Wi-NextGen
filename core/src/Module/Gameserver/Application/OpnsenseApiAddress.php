<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use Symfony\Component\HttpFoundation\IpUtils;

final class OpnsenseApiAddress
{
    private const VPN_NETWORKS = [
        '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', 'fc00::/7',
    ];

    public static function sameHostAndPort(string $left, string $right): bool
    {
        $leftParts = parse_url($left);
        $rightParts = parse_url($right);
        if (!isset($leftParts['host'], $rightParts['host'])) {
            return false;
        }

        return strcasecmp($leftParts['host'], $rightParts['host']) === 0
            && ($leftParts['port'] ?? (strtolower($leftParts['scheme'] ?? '') === 'https' ? 443 : 80))
                === ($rightParts['port'] ?? (strtolower($rightParts['scheme'] ?? '') === 'https' ? 443 : 80));
    }

    public static function normalize(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!isset($parts['host']) || filter_var($url, FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('API-Basisadresse: Gib eine gültige HTTP- oder HTTPS-Adresse ein.');
        }
        $host = $parts['host'];
        $ip = trim($host, '[]');
        if ($scheme === 'http' && (!filter_var($ip, FILTER_VALIDATE_IP) || !IpUtils::checkIp($ip, self::VPN_NETWORKS))) {
            throw new \InvalidArgumentException('API-Basisadresse: HTTP ist nur mit einer privaten oder VPN-IP zulässig. Für öffentliche Adressen und DNS-Namen verwende HTTPS.');
        }
        $path = $parts['path'] ?? '';
        $guiUrl = str_starts_with($path, '/ui/');
        if (!$guiUrl && (!in_array($path, ['', '/'], true) || isset($parts['query']) || isset($parts['fragment']))) {
            throw new \InvalidArgumentException('API-Basisadresse: Verwende nur Servername oder IP mit optionalem Port.');
        }

        return $scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
