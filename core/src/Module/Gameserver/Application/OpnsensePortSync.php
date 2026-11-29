<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Repository\InstanceRepositoryInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\Lock\LockFactory;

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
            $config = $this->settings->read();
            $previous = $this->settings->read('state');
            if (!isset($config['url']) || (!($config['enabled'] ?? false) && empty($previous['dirty']) && empty($previous['rules']))) {
                return false;
            }
            $started = hrtime(true);
            $events = [];
            $health = null;
            $failure = null;
            try {
                $this->synchronize($config, $previous, $events, $health);
            } catch (\Throwable $error) {
                $failure = $error;
                if ($error instanceof OpnsenseApiException) {
                    $health = $this->client->connectionStatus($config, $started, $error);
                }
            }
            $message = match (true) {
                $failure instanceof OpnsenseApiException, $failure instanceof OpnsenseSyncException => $failure->getMessage(),
                $failure !== null => 'Interner Fehler bei der NAT-Synchronisierung.',
                $events !== [] => 'NAT-Abgleich abgeschlossen.',
                default => 'Die NAT-Regeln sind bereits aktuell.',
            };
            $diagnostics = $this->settings->read('diagnostics');
            $lastSync = $diagnostics['sync'] ?? [];
            if ($failure !== null || $events !== [] || ($lastSync['revision'] ?? null) !== $config['revision']
                || !($lastSync['ok'] ?? false)) {
                $events[] = ['event' => $failure === null ? 'sync_succeeded' : 'sync_failed', 'message' => $message];
            }
            $this->settings->recordDiagnostics($source, $events, $health, [
                'revision' => $config['revision'],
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

    private function synchronize(array $config, array $previous, array &$events, ?array &$health): void
    {
        $conflicts = [];
        $desired = $config['enabled'] ? $this->desiredRules($config, $conflicts) : [];
        $prefix = 'Gameserver '.$config['owner'].' ';
        $owned = [];
        $foreign = [];
        $started = hrtime(true);
        $rows = $this->client->listRules($config);
        $health = $this->client->connectionStatus($config, $started);
        foreach ($rows as $row) {
            $description = (string) ($row['descr'] ?? '');
            if (str_starts_with($description, $prefix)
                && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/Di', (string) ($row['uuid'] ?? ''))) {
                $owned[$description][] = $row;
            } else {
                $foreign[] = $row;
            }
        }

        foreach ($foreign as $row) {
            if (($row['disabled'] ?? '0') === '1' || !in_array($config['interface'], explode(',', (string) ($row['interface'] ?? '')), true)) {
                continue;
            }
            if (!$this->matchesDestination($row, $config)) {
                continue;
            }
            $range = (string) ($row['destination.port'] ?? '');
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
            foreach ($rows as $row) {
                $rule = $desired[$description] ?? null;
                if ($rule !== null && $this->matches($row, $config, $rule)) {
                    unset($desired[$description]);
                } else {
                    $remove[$row['uuid']] = $this->removedRule($description, $prefix, $row);
                }
            }
        }
        $add = $desired;
        $applyBeforeAdd = $remove !== [] || !empty($previous['dirty']);
        if ($applyBeforeAdd || $add !== []) {
            // A retry must reload the firewall even if an earlier run already saved every rule.
            $this->settings->save(['dirty' => true], 'state');
            foreach ($remove as $id => $rule) {
                $this->expectResult($this->client->request($config, 'del_rule/'.$id), 'deleted');
                $entry = ['event' => 'rule_removed', 'message' => 'OPNsense hat die Weiterleitung aus der Konfiguration entfernt.'];
                $events[] = $rule === null ? $entry : $entry + ['rule' => $rule];
            }
            if ($applyBeforeAdd) {
                // Apply revocations even if an unrelated new rule cannot be saved.
                $this->apply($config, $events);
            }
            foreach ($add as $description => $rule) {
                $this->expectResult($this->client->request($config, 'add_rule', ['rule' => [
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
                $this->apply($config, $events);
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

    private function desiredRules(array $config, array &$conflicts): array
    {
        if ($config['nodes'] === []) {
            return [];
        }
        $rules = [];
        $owners = [];
        foreach ($this->instances->findBy(['node' => array_keys($config['nodes'])], ['id' => 'ASC']) as $instance) {
            foreach ($this->instancePorts->forInstance($instance) as $definition) {
                $port = $definition['port'];
                $protocol = $definition['protocol'];
                if ($port < $config['start'] || $port > $config['end'] || !in_array($protocol, ['tcp', 'udp'], true)
                    || !in_array($definition['role'], $config['roles'], true)) {
                    continue;
                }
                $key = $protocol.':'.$port;
                $id = $instance->getId();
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
                    'target' => $config['nodes'][$instance->getNode()->getId()],
                ];
            }
        }

        return $rules;
    }

    private function matchesDestination(array $row, array $config): bool
    {
        $network = (string) ($row['destination.network'] ?? '');
        $negated = (string) ($row['destination.not'] ?? '0') === '1';
        if (in_array($network, ['', 'any', '(self)', $config['interface'].'ip'], true)) {
            return !$negated;
        }
        if (!filter_var(explode('/', $network, 2)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }

        return IpUtils::checkIp($config['destination'], $network) !== $negated;
    }

    private function overlaps(array $row, string $range, array $rule): bool
    {
        $protocol = strtolower((string) ($row['protocol'] ?? ''));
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

    private function matches(array $row, array $config, array $rule): bool
    {
        return ($row['interface'] ?? '') === $config['interface']
            && ($row['ipprotocol'] ?? '') === 'inet'
            && strtolower((string) ($row['protocol'] ?? '')) === $rule['protocol']
            && ($row['destination.network'] ?? '') === $config['destination']
            && (string) ($row['destination.port'] ?? '') === (string) $rule['port']
            && ($row['target'] ?? '') === $rule['target']
            && (string) ($row['local-port'] ?? '') === (string) $rule['port']
            && ($row['pass'] ?? '') === 'rule'
            && ($row['natreflection'] ?? '') === 'disable'
            && in_array($row['source.network'] ?? '', ['', 'any'], true)
            && in_array($row['source.port'] ?? '', ['', 'any'], true)
            && (string) ($row['source.not'] ?? '0') === '0'
            && (string) ($row['destination.not'] ?? '0') === '0'
            && (string) ($row['disabled'] ?? '0') === '0'
            && (string) ($row['nordr'] ?? '0') === '0';
    }

    private function removedRule(string $description, string $prefix, array $row): ?array
    {
        if (!preg_match('/^(\d+) (tcp|udp) (\d+)$/D', substr($description, strlen($prefix)), $fields)) {
            return null;
        }
        $target = $row['target'] ?? null;

        return [
            'instance' => (int) $fields[1],
            'protocol' => $fields[2],
            'port' => (int) $fields[3],
            'target' => filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $target : '—',
        ];
    }

    private function apply(array $config, array &$events): void
    {
        if (trim((string) ($this->client->request($config, 'apply')['status'] ?? '')) !== 'OK') {
            throw new OpnsenseSyncException('OPNsense konnte die NAT-Regeln nicht anwenden.');
        }
        $events[] = ['event' => 'applied', 'message' => 'OPNsense hat das Anwenden der NAT-Konfiguration bestätigt.'];
    }

    private function expectResult(array $response, string $result): void
    {
        if (($response['result'] ?? '') !== $result) {
            throw new OpnsenseSyncException('OPNsense hat eine Änderung an einer NAT-Regel abgelehnt.');
        }
    }
}
