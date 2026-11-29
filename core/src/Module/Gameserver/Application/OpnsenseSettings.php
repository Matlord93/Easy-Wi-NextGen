<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Module\Core\Domain\Entity\AppSetting;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @psalm-type Config = array{enabled?: bool, owner?: string, url?: string, key?: string, secret?: string|array<array-key, mixed>, public_ip?: string, destination?: string, interface?: string, start?: int, end?: int, roles?: list<string>, nodes?: array<array-key, string>, revision?: string}
 * @psalm-type Rule = array{instance: int, protocol: string, port: int, target: string, public_ip?: string}
 * @psalm-type State = array{dirty?: bool, revision?: string, rules?: list<Rule>, conflicts?: list<string>}
 * @psalm-type Health = array{revision: string, at: string, ok: bool, duration_ms: int, message: string}
 * @psalm-type Sync = array{revision: string, at: string, ok: bool, message: string, source: string}
 * @psalm-type DiagnosticEvent = array{event: string, message: string, rule?: array<array-key, mixed>}
 * @psalm-type HistoryEntry = array{event: string, message: string, source: string, at: string, repeat?: int, rule?: array<array-key, mixed>}
 * @psalm-type Diagnostics = array{health?: Health, sync?: Sync, history?: list<HistoryEntry>}
 */
final readonly class OpnsenseSettings
{
    public function __construct(private EntityManagerInterface $entities)
    {
    }

    /** @return array<array-key, mixed> */
    public function read(string $key = 'config'): array
    {
        return JsonArray::orEmpty($this->entities->find(AppSetting::class, 'gameserver_opnsense_'.$key)?->getValue());
    }

    /** @return Config */
    public function readConfig(): array
    {
        $stored = $this->read();
        $text = JsonMap::strings($stored);
        $config = [];
        if (isset($stored['enabled']) && is_bool($stored['enabled'])) {
            $config['enabled'] = $stored['enabled'];
        }
        if (isset($text['owner'])) {
            $config['owner'] = $text['owner'];
        }
        if (isset($text['url'])) {
            $config['url'] = $text['url'];
        }
        if (isset($text['key'])) {
            $config['key'] = $text['key'];
        }
        $secret = $text['secret'] ?? JsonArray::fromValue($stored['secret'] ?? null);
        if ($secret !== null) {
            $config['secret'] = $secret;
        }
        if (isset($text['public_ip'])) {
            $config['public_ip'] = $text['public_ip'];
        }
        if (isset($text['destination'])) {
            $config['destination'] = $text['destination'];
        }
        if (isset($text['interface'])) {
            $config['interface'] = $text['interface'];
        }
        if (isset($stored['start']) && is_int($stored['start'])) {
            $config['start'] = $stored['start'];
        }
        if (isset($stored['end']) && is_int($stored['end'])) {
            $config['end'] = $stored['end'];
        }
        if (isset($stored['roles'])) {
            $config['roles'] = array_values(array_filter(JsonArray::orEmpty($stored['roles']), 'is_string'));
        }
        if (isset($stored['nodes'])) {
            $config['nodes'] = array_filter(JsonArray::orEmpty($stored['nodes']), 'is_string');
        }
        if (isset($text['revision'])) {
            $config['revision'] = $text['revision'];
        }

        return $config;
    }

    /** @return State */
    public function readState(): array
    {
        $stored = $this->read('state');
        $text = JsonMap::strings($stored);
        $state = [];
        if (isset($text['revision'])) {
            $state['revision'] = $text['revision'];
        }
        if (isset($stored['rules'])) {
            $storedRules = JsonArray::orEmpty($stored['rules']);
            $rules = [];
            foreach (array_keys($storedRules) as $key) {
                $rule = $this->readRule($storedRules[$key]);
                if ($rule !== null) {
                    $rules[] = $rule;
                }
            }
            $state['rules'] = $rules;
        }
        if (isset($stored['dirty']) && is_bool($stored['dirty'])) {
            $state['dirty'] = $stored['dirty'];
        }
        if (isset($stored['conflicts'])) {
            $state['conflicts'] = array_values(array_filter(JsonArray::orEmpty($stored['conflicts']), 'is_string'));
        }

        return $state;
    }

    /** @return Rule|null */
    private function readRule(mixed $value): ?array
    {
        $rule = JsonArray::orEmpty($value);
        $text = JsonMap::strings($rule);
        if (!isset($text['protocol'], $text['target'], $rule['instance'], $rule['port']) || !is_int($rule['instance']) || !is_int($rule['port'])) {
            return null;
        }

        $data = [
            'instance' => $rule['instance'],
            'protocol' => $text['protocol'],
            'port' => $rule['port'],
            'target' => $text['target'],
        ];
        if (isset($text['public_ip'])) {
            $data['public_ip'] = $text['public_ip'];
        }

        return $data;
    }

    /** @return Diagnostics */
    public function readDiagnostics(): array
    {
        $stored = $this->read('diagnostics');
        $diagnostics = [];
        $health = JsonArray::orEmpty($stored['health'] ?? null);
        $text = JsonMap::strings($health);
        if (isset($text['revision'], $text['at'], $text['message'], $health['ok'], $health['duration_ms'])
            && is_bool($health['ok']) && is_int($health['duration_ms'])) {
            $diagnostics['health'] = [
                'revision' => $text['revision'], 'at' => $text['at'], 'message' => $text['message'],
                'ok' => $health['ok'], 'duration_ms' => $health['duration_ms'],
            ];
        }

        $sync = JsonArray::orEmpty($stored['sync'] ?? null);
        $text = JsonMap::strings($sync);
        if (isset($text['revision'], $text['at'], $text['message'], $text['source'], $sync['ok']) && is_bool($sync['ok'])) {
            $diagnostics['sync'] = [
                'revision' => $text['revision'], 'at' => $text['at'], 'message' => $text['message'],
                'ok' => $sync['ok'], 'source' => $text['source'],
            ];
        }

        if (isset($stored['history'])) {
            $diagnostics['history'] = $this->readHistory($stored['history']);
        }

        return $diagnostics;
    }

    /** @return list<HistoryEntry> */
    private function readHistory(mixed $value): array
    {
        $history = [];
        $stored = JsonArray::orEmpty($value);
        foreach (array_keys($stored) as $key) {
            $entry = JsonArray::orEmpty($stored[$key]);
            $text = JsonMap::strings($entry);
            if (!isset($text['event'], $text['message'], $text['source'], $text['at'])) {
                continue;
            }
            $item = ['event' => $text['event'], 'message' => $text['message'], 'source' => $text['source'], 'at' => $text['at']];
            if (isset($entry['repeat']) && is_int($entry['repeat'])) {
                $item['repeat'] = $entry['repeat'];
            }
            if (isset($entry['rule']) && is_array($entry['rule'])) {
                $item['rule'] = $entry['rule'];
            }
            $history[] = $item;
        }

        return $history;
    }

    /**
     * @param list<DiagnosticEvent> $events
     * @param Health|null $health
     * @param Sync|null $sync
     */
    public function recordDiagnostics(string $source, array $events, ?array $health = null, ?array $sync = null): void
    {
        $diagnostics = $this->readDiagnostics();
        if ($health !== null) {
            $diagnostics['health'] = $health;
        }
        if ($sync !== null) {
            $diagnostics['sync'] = $sync;
        }

        $history = $diagnostics['history'] ?? [];
        $time = (new \DateTimeImmutable())->format(DATE_ATOM);
        foreach ($events as $entry) {
            $last = $history[0] ?? null;
            if ($entry['event'] === 'sync_failed' && $last !== null && $last['event'] === $entry['event']
                && $last['source'] === $source && $last['message'] === $entry['message']) {
                $history[0]['at'] = $time;
                $history[0]['repeat'] = ($last['repeat'] ?? 1) + 1;
                continue;
            }
            array_unshift($history, $entry + ['source' => $source, 'at' => $time]);
        }
        $diagnostics['history'] = array_slice($history, 0, 120);
        $this->save($diagnostics, 'diagnostics');
    }

    /** @param array<array-key, mixed> $value */
    public function save(array $value, string $key = 'config'): void
    {
        $id = 'gameserver_opnsense_'.$key;
        $setting = $this->entities->find(AppSetting::class, $id);
        if ($setting === null) {
            $this->entities->persist(new AppSetting($id, $value));
        } else {
            $setting->setValue($value);
        }
        $this->entities->flush();
    }
}
