<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Infrastructure\Config\ScalarValue;
use App\Repository\InstanceRepositoryInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\Lock\LockFactory;

/**
 * @psalm-import-type Config from OpnsenseSettings
 * @psalm-import-type State from OpnsenseSettings
 * @psalm-import-type Rule from OpnsenseSettings
 * @psalm-import-type DiagnosticEvent from OpnsenseSettings
 * @psalm-import-type Health from OpnsenseSettings
 */
final readonly class OpnsensePortSync
{
    public const LOCK = 'gameserver-opnsense';

    public function __construct(
        private OpnsenseSettings $settings,
        private OpnsenseDnatClient $client,
        private InstanceRepositoryInterface $instances,
        private OpnsenseInstancePorts $instancePorts,
        private LockFactory $locks,
    ) {
    }

    public function run(string $source = 'scheduler'): bool
    {
        $lock = $this->locks->createLock(self::LOCK, null);
        if (!$lock->acquire()) {
            return false;
        }
        try {
            $config = $this->settings->readConfig();
            $previous = $this->settings->readState();
            if (!isset($config['url']) || (!($config['enabled'] ?? false) && !($previous['dirty'] ?? false) && ($previous['rules'] ?? []) === [])) {
                return false;
            }
            $started = hrtime(true);
            $events = [];
            $health = null;
            $failure = null;
            $revision = $config['revision'] ?? '';
            try {
                $this->synchronize($config, $previous, $events, $health);
            } catch (\Throwable $error) {
                $failure = $error;
                if ($error instanceof OpnsenseApiException) {
                    $health = $this->client->connectionStatus(['revision' => $revision], $started, $error);
                }
            }
            $message = match (true) {
                $failure instanceof OpnsenseApiException, $failure instanceof OpnsenseSyncException => $failure->getMessage(),
                $failure !== null => 'Interner Fehler bei der NAT-Synchronisierung.',
                $events !== [] => 'NAT-Abgleich abgeschlossen.',
                default => 'Die NAT-Regeln sind bereits aktuell.',
            };
            $lastSync = $this->settings->readDiagnostics()['sync'] ?? null;
            if ($failure !== null || $events !== [] || ($lastSync['revision'] ?? null) !== $revision
                || !($lastSync['ok'] ?? false)) {
                $events[] = ['event' => $failure === null ? 'sync_succeeded' : 'sync_failed', 'message' => $message];
            }
            $this->settings->recordDiagnostics($source, $events, $health, [
                'revision' => $revision,
                'at' => (new \DateTimeImmutable())->format(DATE_ATOM),
                'ok' => $failure === null,
                'message' => $message,
                'source' => $source,
            ]);
            if ($failure !== null) {
                throw $failure;
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param Config $config
     * @param State $previous
     * @param list<DiagnosticEvent> $events
     * @param Health|null $health
     * @param-out list<DiagnosticEvent> $events
     * @param-out Health|null $health
     */
    private function synchronize(array $config, array $previous, array &$events, ?array &$health): void
    {
        if (!isset($config['url'], $config['key'], $config['secret'], $config['owner'], $config['revision'], $config['interface'], $config['destination'])
            || $config['owner'] === '') {
            throw new OpnsenseSyncException('Die OPNsense-Konfiguration für den NAT-Abgleich ist unvollständig.');
        }

        $conflicts = [];
        $desired = [];
        if ($config['enabled'] ?? false) {
            if (!isset($config['start'], $config['end'], $config['roles'], $config['nodes'])) {
                throw new OpnsenseSyncException('Der OPNsense-Portbereich oder die Portzuordnung ist unvollständig.');
            }
            $desired = $this->desiredRules($config, $conflicts);
        }
        $prefix = 'Gameserver '.$config['owner'].' ';
        $owned = [];
        $foreign = [];
        $apiConfig = ['url' => $config['url'], 'key' => $config['key'], 'secret' => $config['secret']];
        $started = hrtime(true);
        $rows = $this->client->listRules($apiConfig);
        $health = $this->client->connectionStatus(['revision' => $config['revision']], $started);
        foreach ($rows as $row) {
            $description = ScalarValue::text($row['descr'] ?? null);
            $id = ScalarValue::text($row['uuid'] ?? null);
            if (str_starts_with($description, $prefix)
                && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/Di', $id) === 1) {
                $owned[$description][] = ['uuid' => $id, 'row' => $row];
            } else {
                $foreign[] = $row;
            }
        }

        foreach ($foreign as $row) {
            if (($row['disabled'] ?? '0') === '1' || !in_array($config['interface'], explode(',', ScalarValue::text($row['interface'] ?? null)), true)) {
                continue;
            }
            if (!$this->matchesDestination($row, $config['interface'], $config['destination'])) {
                continue;
            }
            $range = ScalarValue::text($row['destination.port'] ?? '', 'invalid');
            foreach ($desired as $description => $rule) {
                if ($this->overlaps($row, $range, $rule)) {
                    $conflicts[] = $rule['protocol'].':'.$rule['port'].' ist durch eine vorhandene NAT-Regel belegt';
                    unset($desired[$description]);
                }
            }
        }

        $confirmed = array_values($desired);
        $remove = [];
        foreach ($owned as $description => $rows) {
            foreach ($rows as ['uuid' => $id, 'row' => $row]) {
                $rule = $desired[$description] ?? null;
                if ($rule !== null && $this->matches($row, $config['interface'], $config['destination'], $rule)) {
                    unset($desired[$description]);
                } else {
                    $remove[$id] = $this->removedRule($description, $prefix, $row);
                }
            }
        }
        $add = $desired;
        $applyBeforeAdd = $remove !== [] || !empty($previous['dirty']);
        if ($applyBeforeAdd || $add !== []) {
            // A retry must reload the firewall even if an earlier run already saved every rule.
            $this->settings->save(['dirty' => true], 'state');
            foreach ($remove as $id => $rule) {
                $this->expectResult($this->client->request($apiConfig, 'del_rule/'.$id), 'deleted');
                $entry = ['event' => 'rule_removed', 'message' => 'OPNsense hat die Weiterleitung aus der Konfiguration entfernt.'];
                $events[] = $rule === null ? $entry : $entry + ['rule' => $rule];
            }
            if ($applyBeforeAdd) {
                // Apply revocations even if an unrelated new rule cannot be saved.
                $this->apply($apiConfig, $events);
            }
            foreach ($add as $description => $rule) {
                $this->expectResult($this->client->request($apiConfig, 'add_rule', ['rule' => [
                    'interface' => $config['interface'],
                    'ipprotocol' => 'inet',
                    'protocol' => $rule['protocol'],
                    'destination' => ['network' => $config['destination'], 'port' => (string) $rule['port']],
                    'target' => $rule['target'],
                    'local-port' => (string) $rule['port'],
                    'pass' => 'rule',
                    'natreflection' => 'disable',
                    'descr' => $description,
                ]]), 'saved');
                $events[] = [
                    'event' => 'rule_added',
                    'message' => 'OPNsense hat die Weiterleitung in der Konfiguration gespeichert.',
                    'rule' => $rule,
                ];
            }
            if ($add !== []) {
                $this->apply($apiConfig, $events);
            }
        }
        $state = ['revision' => $config['revision'], 'rules' => $confirmed];
        if ($conflicts !== []) {
            $state['conflicts'] = array_slice($conflicts, 0, 5);
        }
        if ($state !== $previous) {
            $this->settings->save($state, 'state');
        }
        if ($conflicts !== []) {
            throw new OpnsenseSyncException(implode('. ', array_slice($conflicts, 0, 5)).'.');
        }
    }

    /**
     * @param array{nodes: array<array-key, string>, roles: list<string>, start: int, end: int, owner: string, ...} $config
     * @param list<string> $conflicts
     * @param-out list<string> $conflicts
     * @return array<string, Rule>
     */
    private function desiredRules(array $config, array &$conflicts): array
    {
        if ($config['nodes'] === []) {
            return [];
        }
        $rules = [];
        $owners = [];
        foreach ($this->instances->findBy(['node' => array_keys($config['nodes'])], ['id' => 'ASC']) as $instance) {
            $id = $instance->getId();
            $target = $config['nodes'][$instance->getNode()->getId()] ?? null;
            if ($id === null || $target === null) {
                continue;
            }
            foreach ($this->instancePorts->forInstance($instance) as $definition) {
                $port = $definition['port'];
                $protocol = $definition['protocol'];
                if ($port < $config['start'] || $port > $config['end'] || !in_array($protocol, ['tcp', 'udp'], true)
                    || !in_array($definition['role'], $config['roles'], true)) {
                    continue;
                }
                $key = $protocol.':'.$port;
                $description = sprintf('Gameserver %s %d %s %d', $config['owner'], $id, $protocol, $port);
                if (array_key_exists($key, $owners)) {
                    if ($owners[$key] !== null && $owners[$key] !== $description) {
                        unset($rules[$owners[$key]]);
                        $owners[$key] = null;
                        $conflicts[] = $key.' ist mehreren Gameservern zugewiesen';
                    }
                    continue;
                }
                $owners[$key] = $description;
                $rules[$description] = [
                    'instance' => $id,
                    'protocol' => $protocol,
                    'port' => $port,
                    'target' => $target,
                ];
            }
        }

        return $rules;
    }

    /** @param array<array-key, mixed> $row */
    private function matchesDestination(array $row, string $interface, string $destination): bool
    {
        $network = ScalarValue::text($row['destination.network'] ?? '', 'invalid');
        $negated = ScalarValue::text($row['destination.not'] ?? null) === '1';
        if (in_array($network, ['', 'any', '(self)', $interface.'ip'], true)) {
            return !$negated;
        }
        if (!filter_var(explode('/', $network, 2)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }

        return IpUtils::checkIp($destination, $network) !== $negated;
    }

    /**
     * @param array<array-key, mixed> $row
     * @param Rule $rule
     */
    private function overlaps(array $row, string $range, array $rule): bool
    {
        $protocol = strtolower(ScalarValue::text($row['protocol'] ?? '', 'invalid'));
        if (!in_array($protocol, ['', 'any', 'tcp/udp', $rule['protocol']], true) || ($row['ipprotocol'] ?? '') === 'inet6') {
            return false;
        }
        if ($range === '' || $range === 'any') {
            return true;
        }
        if (preg_match('/^(\d+)(?:[:-](\d+))?$/D', $range, $match)) {
            return $rule['port'] >= (int) $match[1] && $rule['port'] <= (int) ($match[2] ?? $match[1]);
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $row
     * @param Rule $rule
     */
    private function matches(array $row, string $interface, string $destination, array $rule): bool
    {
        return ($row['interface'] ?? '') === $interface
            && ($row['ipprotocol'] ?? '') === 'inet'
            && strtolower(ScalarValue::text($row['protocol'] ?? null)) === $rule['protocol']
            && ($row['destination.network'] ?? '') === $destination
            && ScalarValue::text($row['destination.port'] ?? null) === (string) $rule['port']
            && ($row['target'] ?? '') === $rule['target']
            && ScalarValue::text($row['local-port'] ?? null) === (string) $rule['port']
            && ($row['pass'] ?? '') === 'rule'
            && ($row['natreflection'] ?? '') === 'disable'
            && in_array($row['source.network'] ?? '', ['', 'any'], true)
            && in_array($row['source.port'] ?? '', ['', 'any'], true)
            && ScalarValue::text($row['source.not'] ?? '0') === '0'
            && ScalarValue::text($row['destination.not'] ?? '0') === '0'
            && ScalarValue::text($row['disabled'] ?? '0') === '0'
            && ScalarValue::text($row['nordr'] ?? '0') === '0';
    }

    /**
     * @param array<array-key, mixed> $row
     * @return Rule|null
     */
    private function removedRule(string $description, string $prefix, array $row): ?array
    {
        if (!preg_match('/^(\d+) (tcp|udp) (\d+)$/D', substr($description, strlen($prefix)), $fields)) {
            return null;
        }
        $target = ScalarValue::text($row['target'] ?? null);

        return [
            'instance' => (int) $fields[1],
            'protocol' => $fields[2],
            'port' => (int) $fields[3],
            'target' => filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $target : '—',
        ];
    }

    /**
     * @param array{url: string, key: string, secret: string|array<array-key, mixed>} $apiConfig
     * @param list<DiagnosticEvent> $events
     * @param-out list<DiagnosticEvent> $events
     */
    private function apply(array $apiConfig, array &$events): void
    {
        if (trim(ScalarValue::text($this->client->request($apiConfig, 'apply')['status'] ?? null)) !== 'OK') {
            throw new OpnsenseSyncException('OPNsense konnte die NAT-Regeln nicht anwenden.');
        }
        $events[] = ['event' => 'applied', 'message' => 'OPNsense hat das Anwenden der NAT-Konfiguration bestätigt.'];
    }

    /** @param array<array-key, mixed> $response */
    private function expectResult(array $response, string $result): void
    {
        if (($response['result'] ?? '') !== $result) {
            throw new OpnsenseSyncException('OPNsense hat eine Änderung an einer NAT-Regel abgelehnt.');
        }
    }
}
