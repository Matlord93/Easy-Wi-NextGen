<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Infrastructure\Config\JsonArray;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Application\SecretsCryptoInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class OpnsenseDnatClient
{
    public function __construct(
        private HttpClientInterface $http,
        private EncryptionServiceInterface $legacyEncryption,
        private SecretsCryptoInterface $crypto,
    ) {
    }

    /**
     * @param array{url: string, key: string, secret: string|array<array-key, mixed>} $config
     * @param array<array-key, mixed> $body
     * @return array<array-key, mixed>
     */
    public function request(array $config, string $action, array $body = []): array
    {
        try {
            $url = OpnsenseApiAddress::normalize($config['url']);
        } catch (\InvalidArgumentException $error) {
            throw new OpnsenseApiException($error->getMessage());
        }
        $directHttp = str_starts_with($url, 'http://');
        try {
            $encrypted = $config['secret'];
            $secret = is_array($encrypted)
                ? $this->legacyEncryption->decrypt($encrypted)
                : $this->crypto->decrypt($encrypted);
        } catch (\Exception) {
            throw new OpnsenseApiException('Das gespeicherte API-Secret konnte nicht entschlüsselt werden.');
        }
        try {
            $response = $this->http->request(
                'POST',
                $url.'/api/firewall/d_nat/'.$action,
                [
                    'auth_basic' => [$config['key'], $secret],
                    'max_redirects' => 0,
                    'verify_peer' => true,
                    'verify_host' => true,
                    'max_duration' => 10,
                    'json' => $body,
                ] + ($directHttp ? ['no_proxy' => '*'] : []),
            );
            $status = $response->getStatusCode();
            if ($status !== 200) {
                throw new OpnsenseApiException(match ($status) {
                    401 => 'OPNsense hat die API-Anmeldung abgelehnt (HTTP 401).',
                    403 => 'Der API-Benutzer hat keine Berechtigung für diese OPNsense-Aktion (HTTP 403).',
                    404 => 'Der OPNsense-Endpunkt für Destination NAT wurde nicht gefunden (HTTP 404).',
                    default => sprintf('Der OPNsense-Endpunkt antwortete mit HTTP %d.', $status),
                });
            }

            return $response->toArray(false);
        } catch (TransportExceptionInterface) {
            throw new OpnsenseApiException($directHttp
                ? 'Die HTTP-Verbindung zu OPNsense ist fehlgeschlagen. Prüfe VPN-Route, Adresse und Port.'
                : 'Die HTTPS-Verbindung zu OPNsense ist fehlgeschlagen. Prüfe Netzwerk, Adresse und TLS-Zertifikat.');
        } catch (\Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface) {
            throw new OpnsenseApiException('OPNsense hat keine gültige JSON-Antwort geliefert.');
        }
    }

    /**
     * @param array{url: string, key: string, secret: string|array<array-key, mixed>} $config
     * @return array<array-key, array<array-key, mixed>>
     */
    public function listRules(array $config, int $limit = -1): array
    {
        $response = $this->request($config, 'search_rule', ['current' => 1, 'rowCount' => $limit]);
        $rawRows = JsonArray::fromValue($response['rows'] ?? null);
        if ($rawRows === null || !is_numeric($response['total'] ?? null)) {
            throw new OpnsenseApiException('OPNsense hat keine gültige NAT-Regelliste geliefert.');
        }

        $expected = $limit < 0 ? (int) $response['total'] : min($limit, (int) $response['total']);
        if (count($rawRows) < $expected) {
            throw new OpnsenseApiException('OPNsense hat keine vollständige NAT-Regelliste geliefert.');
        }
        $rows = [];
        foreach (array_keys($rawRows) as $key) {
            $row = JsonArray::fromValue($rawRows[$key]);
            if ($row === null) {
                throw new OpnsenseApiException('OPNsense hat keine gültige NAT-Regel geliefert.');
            }
            $rows[$key] = $row;
        }

        return $rows;
    }

    /**
     * @param array{revision: string} $config
     * @return array{revision: string, at: string, ok: bool, duration_ms: int, message: string}
     */
    public function connectionStatus(array $config, int $started, ?OpnsenseApiException $error = null): array
    {
        return [
            'revision' => $config['revision'],
            'at' => (new \DateTimeImmutable())->format(DATE_ATOM),
            'ok' => $error === null,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            'message' => $error?->getMessage() ?? 'API-Anmeldung und Zugriff auf Destination NAT erfolgreich.',
        ];
    }
}
