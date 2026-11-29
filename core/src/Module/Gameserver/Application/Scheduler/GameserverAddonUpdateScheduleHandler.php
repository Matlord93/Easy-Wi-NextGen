<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application\Scheduler;

use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Message\InstanceActionMessage;
use App\Module\Core\Application\DiskEnforcementService;
use App\Module\Core\Application\ModuleRegistry;
use App\Module\Core\Application\Scheduler\InternalSchedule;
use App\Module\Core\Application\Scheduler\ScheduleExecutionResult;
use App\Module\Core\Application\Scheduler\ScheduleHandlerInterface;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Gameserver\Application\InstanceAddonJobPayload;
use App\Module\Gameserver\Application\InstanceAddonResolver;
use App\Repository\InstanceRepositoryInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final readonly class GameserverAddonUpdateScheduleHandler implements ScheduleHandlerInterface
{
    private const BATCH_SIZE = 100;

    public function __construct(
        private InstanceRepositoryInterface $instances,
        private InstanceAddonResolver $addons,
        private InstanceAddonJobPayload $payloads,
        private DiskEnforcementService $disk,
        private MessageBusInterface $messages,
        private CacheInterface $cache,
        private ModuleRegistry $modules,
    ) {
    }

    #[\Override]
    public function type(): string
    {
        return 'gameserver.addons.update';
    }

    #[\Override]
    public function schedules(): array
    {
        return [new InternalSchedule('system', $this->type(), 'Gameserver-Plugins aktualisieren', $this->type(), 'game', '0 * * * *', true)];
    }

    #[\Override]
    public function runDue(?\DateTimeImmutable $now = null): ScheduleExecutionResult
    {
        $now ??= new \DateTimeImmutable();
        $executed = false;
        $result = $this->cache->get('gameserver.addons.update.'.intdiv($now->getTimestamp(), 3600), function (ItemInterface $item) use ($now, &$executed): ScheduleExecutionResult {
            $item->expiresAfter(7200);
            $executed = true;

            return $this->queueUpdates($now);
        });

        return $executed ? $result : ScheduleExecutionResult::skipped('Plugin updates already checked this hour.');
    }

    #[\Override]
    public function runNow(string $source, string $id, ?\DateTimeImmutable $now = null): ScheduleExecutionResult
    {
        if ($source !== 'system' || $id !== $this->type()) {
            return ScheduleExecutionResult::failed('Unknown addon update schedule.');
        }

        return $this->queueUpdates($now ?? new \DateTimeImmutable());
    }

    private function queueUpdates(\DateTimeImmutable $now): ScheduleExecutionResult
    {
        if (!$this->modules->isEnabled('game')) {
            return ScheduleExecutionResult::skipped('Gameserver module disabled.');
        }

        $jobIds = [];
        $afterId = 0;
        do {
            $instances = $this->instances->findStoppedWithAddonAutoUpdates($afterId, self::BATCH_SIZE);
            foreach ($instances as $instance) {
                $afterId = EntityIdentifier::require($instance->getId());
                if ($this->disk->guardInstanceAction($instance, $now) !== null) {
                    continue;
                }

                $jobId = $this->queueNextUpdate($instance, $afterId);
                if ($jobId !== null) {
                    $jobIds[] = $jobId;
                }
            }
        } while (count($instances) === self::BATCH_SIZE);

        return $jobIds === []
            ? ScheduleExecutionResult::skipped('No plugin updates due for opted-in stopped gameservers.')
            : ScheduleExecutionResult::success(sprintf('%d plugin update jobs queued.', count($jobIds)), $jobIds);
    }

    private function queueNextUpdate(Instance $instance, int $instanceId): ?string
    {
        foreach ($this->addons->resolve($instance) as $state) {
            if ($state['update_available'] !== true || $state['compatible'] !== true || !is_int($state['id'])) {
                continue;
            }
            $addon = $this->addons->findAddonForInstance($instance, $state['id']);
            if ($addon === null) {
                continue;
            }
            $payload = $this->payloads->build($instance, $addon, 'update');
            if ($payload === null || $payload['plugin_version'] !== $state['version']) {
                continue;
            }

            $result = $this->messages->dispatch(new InstanceActionMessage(
                'instance.addon.update',
                EntityIdentifier::require($instance->getCustomer()->getId()),
                $instanceId,
                $payload + ['automatic' => true],
            ));
            return JsonMap::strings($result->last(HandledStamp::class)?->getResult())['job_id'] ?? null;
        }

        return null;
    }
}
