<?php

declare(strict_types=1);

namespace App\Module\Gameserver\UI\Controller\Admin;

use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\ScalarValue;
use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\SecretsCryptoInterface;
use App\Module\Gameserver\Application\OpnsenseApiAddress;
use App\Module\Gameserver\Application\OpnsenseApiException;
use App\Module\Gameserver\Application\OpnsenseDnatClient;
use App\Module\Gameserver\Application\OpnsensePortSync;
use App\Module\Gameserver\Application\OpnsenseSettings;
use App\Repository\AgentRepository;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

/**
 * @psalm-import-type Config from OpnsenseSettings
 * @psalm-type FormValues = array{url?: string, key?: string, public_ip?: string, destination?: string,
 * interface?: string, start?: string, end?: string, roles?: string, nodes?: array<array-key, string>}
 */
final readonly class AdminOpnsenseController
{
    public function __construct(
        private OpnsenseSettings $settings,
        private SecretsCryptoInterface $crypto,
        private AuditLoggerInterface $audit,
        private AgentRepository $agents,
        private LockFactory $locks,
        private CsrfTokenManagerInterface $csrf,
        private Environment $twig,
        private OpnsenseDnatClient $client,
    ) {
    }

    #[Route('/admin/modules/internal/opnsense', name: 'admin_opnsense_activation', methods: ['GET', 'POST'])]
    #[Route('/admin/gameservers/opnsense', name: 'admin_opnsense_settings', methods: ['GET', 'POST'])]
    public function page(Request $request): Response
    {
        $actor = RequestActor::user($request);
        if ($actor === null || !$actor->isAdmin()) {
            throw new AccessDeniedHttpException();
        }
        $activation = $request->attributes->get('_route') === 'admin_opnsense_activation';
        if (!$request->isMethod('POST')) {
            return $this->render($activation, $this->settings->readConfig(), notice: match ($request->query->getString('notice')) {
                'test' => 'Der Verbindungstest ist abgeschlossen. Das Ergebnis steht unter API-Verbindung.',
                'saved' => 'Die OPNsense-Einstellungen wurden gespeichert.',
                default => null,
            });
        }

        if (!$this->csrf->isTokenValid(new CsrfToken($activation ? 'opnsense_activation' : 'opnsense_settings', $request->request->getString('_token')))) {
            throw new BadRequestHttpException('Ungültiges CSRF-Token.');
        }
        $values = $activation ? [] : $this->submittedValues($request);
        $lock = $this->locks->createLock(OpnsensePortSync::LOCK, null);
        if (!$lock->acquire()) {
            return $this->render(
                $activation,
                $this->settings->readConfig(),
                'Der NAT-Abgleich läuft gerade. Speichere gleich erneut. Das API-Secret muss bei Bedarf erneut eingegeben werden.',
                values: $values,
                status: Response::HTTP_CONFLICT,
            );
        }
        try {
            $config = $this->settings->readConfig();
            if ($activation) {
                $config['enabled'] = $request->request->getBoolean('enabled');
            } else {
                if (!($config['enabled'] ?? false)) {
                    throw new NotFoundHttpException();
                }
                try {
                    $config = $this->parseSettings($values, $request->request->getString('secret'), $config);
                } catch (\InvalidArgumentException $error) {
                    return $this->render(false, $config, $error->getMessage(), values: $values);
                }
            }
            $config['revision'] = bin2hex(random_bytes(16));
            $this->audit->log($actor, $activation ? 'opnsense.module.toggled' : 'opnsense.settings.updated', ['enabled' => $config['enabled'] ?? false]);
            $this->settings->save($config);
            [$event, $message] = match (true) {
                !$activation => ['settings_saved', 'Die OPNsense-Einstellungen wurden gespeichert.'],
                ($config['enabled'] ?? false) => ['module_enabled', 'Das OPNsense-Modul wurde aktiviert.'],
                default => ['module_disabled', 'Das OPNsense-Modul wurde deaktiviert. Der Zeitplan räumt verwaltete Regeln auf.'],
            };
            $this->settings->recordDiagnostics('settings', [['event' => $event, 'message' => $message]]);
        } finally {
            $lock->release();
        }

        return new RedirectResponse($request->getPathInfo().($activation ? '' : '?notice=saved'), Response::HTTP_SEE_OTHER);
    }

    #[Route('/admin/gameservers/opnsense/test', name: 'admin_opnsense_test', methods: ['POST'])]
    public function testConnection(Request $request): Response
    {
        if (RequestActor::user($request)?->isAdmin() !== true) {
            throw new AccessDeniedHttpException();
        }
        if (!$this->csrf->isTokenValid(new CsrfToken('opnsense_test', $request->request->getString('_token')))) {
            throw new BadRequestHttpException('Ungültiges CSRF-Token.');
        }
        $lock = $this->locks->createLock(OpnsensePortSync::LOCK, null);
        if (!$lock->acquire()) {
            throw new ConflictHttpException('Die NAT-Synchronisierung läuft gerade. Starte den Verbindungstest erneut.');
        }
        try {
            $config = $this->settings->readConfig();
            if (!($config['enabled'] ?? false)) {
                throw new NotFoundHttpException();
            }
            if (!isset($config['url'], $config['key'], $config['secret'], $config['revision'])) {
                return $this->render(false, $config, 'Speichere die API-Einstellungen vor dem Verbindungstest.');
            }

            $started = hrtime(true);
            $failure = null;
            try {
                $this->client->listRules(['url' => $config['url'], 'key' => $config['key'], 'secret' => $config['secret']], 1);
            } catch (OpnsenseApiException $error) {
                $failure = $error;
            }
            $health = $this->client->connectionStatus(['revision' => $config['revision']], $started, $failure);
            $this->settings->recordDiagnostics('manual', [[
                'event' => $health['ok'] ? 'connection_test' : 'connection_failed',
                'message' => $health['message'],
            ]], $health);
        } finally {
            $lock->release();
        }

        return new RedirectResponse('/admin/gameservers/opnsense?notice=test', Response::HTTP_SEE_OTHER);
    }

    /**
     * @param Config $config
     * @param FormValues|null $values
     */
    private function render(
        bool $activation,
        array $config,
        ?string $error = null,
        ?string $notice = null,
        ?array $values = null,
        ?int $status = null,
    ): Response {
        if (!$activation && !($config['enabled'] ?? false)) {
            throw new NotFoundHttpException();
        }

        $state = $this->settings->readState();
        $diagnostics = $this->settings->readDiagnostics();
        $health = $diagnostics['health'] ?? null;
        $sync = $diagnostics['sync'] ?? null;
        $revision = $config['revision'] ?? null;

        return new Response($this->twig->render('admin/opnsense/index.html.twig', [
            'activation' => $activation,
            'activeNav' => 'opnsense',
            'enabled' => $config['enabled'] ?? false,
            'config' => array_diff_key($config, ['secret' => true]),
            'values' => $values ?? array_diff_key($config, ['secret' => true]),
            'agents' => $activation ? [] : $this->agents->findAll(),
            'state' => $state,
            'rules' => $state['rules'] ?? [],
            'health' => ($health['revision'] ?? null) === $revision ? $health : null,
            'sync' => ($sync['revision'] ?? null) === $revision ? $sync : null,
            'history' => $diagnostics['history'] ?? [],
            'notice' => $notice,
            'error' => $error,
        ]), $status ?? ($error === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** @return FormValues */
    private function submittedValues(Request $request): array
    {
        $values = $request->request->all();
        $fields = [];
        foreach (['url', 'key', 'public_ip', 'destination', 'interface', 'start', 'end', 'roles'] as $key) {
            if (array_key_exists($key, $values)) {
                $fields[$key] = trim(ScalarValue::text($values[$key]));
            }
        }
        $nodes = JsonArray::orEmpty($values['nodes'] ?? null);
        $fields['nodes'] = array_map(static fn (mixed $value): string => trim(ScalarValue::text($value)), $nodes);

        return $fields;
    }

    /**
     * @param FormValues $values
     * @param Config $previous
     * @return Config
     */
    private function parseSettings(array $values, #[\SensitiveParameter] string $secret, array $previous): array
    {
        $url = OpnsenseApiAddress::normalize($values['url'] ?? '');
        $state = $this->settings->read('state');
        $sameFirewall = isset($previous['url']) && OpnsenseApiAddress::sameHostAndPort($previous['url'], $url);
        if (isset($previous['url']) && !$sameFirewall && (!empty($state['rules']) || !empty($state['dirty']))) {
            throw new \InvalidArgumentException('Deaktiviere das Modul und warte auf die Entfernung der bisherigen Regeln, bevor du die API-Adresse änderst.');
        }

        $publicIp = $values['public_ip'] ?? '';
        $destination = $values['destination'] ?? '';
        $destination = $destination === '' || $destination === '0' ? $publicIp : $destination;
        $interface = strtolower($values['interface'] ?? '');
        if (!$this->ipv4($publicIp)) {
            throw new \InvalidArgumentException('Öffentliche IPv4 für Spieler: Gib die öffentliche IPv4-Adresse des Rechenzentrums ein.');
        }
        if (!$this->ipv4($destination)) {
            throw new \InvalidArgumentException('Abweichende Ziel-IPv4 am WAN: Gib eine IPv4-Adresse ein oder lass das Feld leer.');
        }
        if (!preg_match('/^[a-z][a-z0-9_]*$/D', $interface)) {
            throw new \InvalidArgumentException('WAN-Interface: Gib die interne OPNsense-Kennung ein, z. B. wan oder opt1.');
        }

        $start = filter_var($values['start'] ?? '', FILTER_VALIDATE_INT);
        $end = filter_var($values['end'] ?? '', FILTER_VALIDATE_INT);
        if ($start === false || $end === false || $start < 1 || $end < $start || $end > 65535) {
            throw new \InvalidArgumentException('Gib einen gültigen, reservierten Portbereich an.');
        }
        $splitRoles = preg_split('/[\s,]+/', $values['roles'] ?? '', -1, PREG_SPLIT_NO_EMPTY);
        $roles = array_values(array_unique($splitRoles === false ? [] : $splitRoles));
        if ($roles === [] || preg_grep('/^[a-zA-Z0-9_-]{1,80}$/D', $roles, PREG_GREP_INVERT)) {
            throw new \InvalidArgumentException('Gib die Port-Rollen aus den Gameserver-Vorlagen an.');
        }

        $targets = $values['nodes'] ?? [];
        $nodes = [];
        foreach ($this->agents->findAll() as $agent) {
            $ip = $targets[$agent->getId()] ?? '';
            if ($ip === '') {
                continue;
            }
            if (!$this->ipv4($ip)) {
                throw new \InvalidArgumentException('Jedes konfigurierte Node-Ziel benötigt eine gültige IPv4-Adresse.');
            }
            $nodes[$agent->getId()] = $ip;
        }

        $key = $values['key'] ?? '';
        $newSecret = trim($secret);
        if ($key === '' || ($newSecret === '' && (!isset($previous['secret']) || $key !== ($previous['key'] ?? null) || !$sameFirewall))) {
            throw new \InvalidArgumentException('Gib API-Schlüssel und API-Secret für diese OPNsense an.');
        }

        $encrypted = $previous['secret'] ?? '';
        if ($newSecret !== '') {
            try {
                $encrypted = $this->crypto->encrypt($newSecret);
            } catch (\RuntimeException|\SodiumException) {
                throw new \InvalidArgumentException('API-Secret: Das Panel konnte das Secret nicht verschlüsseln. Prüfe die Verschlüsselungskonfiguration des Panels.');
            }
        }

        return [
            'enabled' => true,
            'owner' => $previous['owner'] ?? bin2hex(random_bytes(12)),
            'url' => $url,
            'key' => $key,
            'secret' => $encrypted,
            'public_ip' => $publicIp,
            'destination' => $destination,
            'interface' => $interface,
            'start' => $start,
            'end' => $end,
            'roles' => $roles,
            'nodes' => $nodes,
        ];
    }

    private function ipv4(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }
}
