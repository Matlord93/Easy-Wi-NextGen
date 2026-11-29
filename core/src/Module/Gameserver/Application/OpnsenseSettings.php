<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\AppSetting;
use Doctrine\ORM\EntityManagerInterface;

final readonly class OpnsenseSettings
{
    public function __construct(private EntityManagerInterface $entities)
    {
    }

    public function read(string $key = 'config'): array
    {
        $value = $this->entities->find(AppSetting::class, 'gameserver_opnsense_'.$key)?->getValue();

        return is_array($value) ? $value : [];
    }

    /**
     * @param list<array{event: string, message: string, rule?: array}> $events
     */
    public function recordDiagnostics(string $source, array $events, ?array $health = null, ?array $sync = null): void
    {
        $diagnostics = $this->read('diagnostics');
        if ($health !== null) {
            $diagnostics['health'] = $health;
        }
        if ($sync !== null) {
            $diagnostics['sync'] = $sync;
        }

        $history = $diagnostics['history'] ?? [];
        $time = (new \DateTimeImmutable())->format(DATE_ATOM);
        foreach ($events as $entry) {
            $last = $history[0] ?? [];
            if ($entry['event'] === 'sync_failed' && ($last['event'] ?? null) === $entry['event']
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
