<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Application\Scheduler\InternalSchedule;
use App\Module\Core\Application\Scheduler\ScheduleExecutionResult;
use App\Module\Core\Application\Scheduler\ScheduleHandlerInterface;

final readonly class OpnsenseScheduleHandler implements ScheduleHandlerInterface
{
    public function __construct(
        private OpnsensePortSync $sync,
        private OpnsenseSettings $settings,
    ) {
    }

    #[\Override]
    public function type(): string
    {
        return 'opnsense.gameserver.sync';
    }

    #[\Override]
    public function schedules(): array
    {
        $config = $this->settings->read();
        $state = $this->settings->read('state');
        if (!($config['enabled'] ?? false) && empty($state['dirty']) && empty($state['rules'])) {
            return [];
        }

        return [new InternalSchedule('system', $this->type(), 'OPNsense Gameserver-NAT', $this->type(), 'game', '* * * * *', true)];
    }

    #[\Override]
    public function runDue(?\DateTimeImmutable $now = null): ScheduleExecutionResult
    {
        return $this->execute();
    }

    private function execute(string $source = 'scheduler'): ScheduleExecutionResult
    {
        try {
            return $this->sync->run($source)
                ? ScheduleExecutionResult::success('OPNsense Gameserver-NAT synchronisiert.')
                : ScheduleExecutionResult::skipped('Keine OPNsense-Synchronisierung erforderlich.');
        } catch (\RuntimeException $error) {
            return ScheduleExecutionResult::failed($error->getMessage());
        }
    }

    #[\Override]
    public function runNow(string $source, string $id, ?\DateTimeImmutable $now = null): ScheduleExecutionResult
    {
        return $source === 'system' && $id === $this->type()
            ? $this->execute('manual')
            : ScheduleExecutionResult::failed('Unbekannter OPNsense-Zeitplan.');
    }
}
