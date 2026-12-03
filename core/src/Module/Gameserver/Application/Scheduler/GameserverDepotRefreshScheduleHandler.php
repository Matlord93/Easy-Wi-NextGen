<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application\Scheduler;

use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\ScalarValue;
use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\ModuleRegistry;
use App\Module\Core\Application\Scheduler\InternalSchedule;
use App\Module\Core\Application\Scheduler\ScheduleExecutionResult;
use App\Module\Core\Application\Scheduler\ScheduleHandlerInterface;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Gameserver\Application\InstanceJobPayloadBuilder;
use App\Repository\AgentRepositoryInterface;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\JobRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class GameserverDepotRefreshScheduleHandler implements ScheduleHandlerInterface
{
    public const string TYPE = 'gameserver.depot.refresh';
    public const string JOB_TYPE = 'sniper.depot.refresh';
    private const int BATCH_SIZE = 100;

    public function __construct(
        private AppSettingsServiceInterface $settings,
        private ModuleRegistry $modules,
        private AgentRepositoryInterface $agents,
        private InstanceRepositoryInterface $instances,
        private JobRepositoryInterface $jobs,
        private InstanceJobPayloadBuilder $payloads,
        private EntityManagerInterface $entityManager,
        private LockFactory $locks,
        private CacheItemPoolInterface $cache,
        private TranslatorInterface $translator,
    ) {
    }

    #[\Override]
    public function type(): string
    {
        return self::TYPE;
    }

    #[\Override]
    public function schedules(): array
    {
        $settings = $this->configuration();
        $hour = (int) substr($settings['time'], 0, 2);
        $minute = (int) substr($settings['time'], 3, 2);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $next = $now->setTime($hour, $minute);
        if ($next < $now) {
            $next = $next->modify('+1 day');
        }

        return [new InternalSchedule(
            'system',
            self::TYPE,
            $this->translator->trans('admin_settings_gameserver_depot_title', domain: 'portal'),
            self::TYPE,
            'game',
            sprintf('%d %d * * *', $minute, $hour),
            $settings['enabled'],
            nextRunAt: $settings['enabled'] ? $next : null,
        )];
    }

    #[\Override]
    public function runDue(?\DateTimeImmutable $now = null): ScheduleExecutionResult
    {
        $utc = ($now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'));
        $settings = $this->configuration();
        if (!$settings['enabled'] || $utc->format('H:i') < $settings['time']) {
            return ScheduleExecutionResult::skipped($this->translator->trans('admin_schedules_gameserver_depot_not_due', domain: 'portal'));
        }

        return $this->run($utc, $settings['autoApply'], self::TYPE.'.'.$utc->format('Y-m-d'));
    }

    #[\Override]
    public function runNow(string $source, string $id, ?\DateTimeImmutable $now = null): ScheduleExecutionResult
    {
        if ($source !== 'system' || $id !== self::TYPE) {
            return ScheduleExecutionResult::failed($this->translator->trans('admin_schedules_gameserver_depot_unknown', domain: 'portal'));
        }

        return $this->run($now ?? new \DateTimeImmutable(), $this->configuration()['autoApply']);
    }

    /** @return array{enabled:bool,time:string,autoApply:bool} */
    private function configuration(): array
    {
        $settings = $this->settings->getSettings();

        return [
            'enabled' => ($settings[AppSettingsService::KEY_GAMESERVER_DEPOT_CHECK_ENABLED] ?? true) === true,
            'time' => ScalarValue::text($settings[AppSettingsService::KEY_GAMESERVER_DEPOT_CHECK_TIME] ?? null, AppSettingsService::DEFAULT_GAMESERVER_DEPOT_CHECK_TIME),
            'autoApply' => ($settings[AppSettingsService::KEY_GAMESERVER_DEPOT_AUTO_APPLY] ?? false) === true,
        ];
    }

    private function run(\DateTimeImmutable $now, bool $autoApply, ?string $dailyKey = null): ScheduleExecutionResult
    {
        if (!$this->modules->isEnabled('game')) {
            return ScheduleExecutionResult::skipped($this->translator->trans('admin_schedules_gameserver_depot_disabled', domain: 'portal'));
        }
        $lock = $this->locks->createLock(self::TYPE);
        if (!$lock->acquire()) {
            return ScheduleExecutionResult::skipped($this->translator->trans('admin_schedules_gameserver_depot_busy', domain: 'portal'));
        }
        try {
            $nodeIds = $this->agents->findIdsWithActiveHeartbeat($now);
            if ($nodeIds === []) {
                return ScheduleExecutionResult::skipped($this->translator->trans('admin_schedules_gameserver_depot_no_candidates', domain: 'portal'));
            }
            $daily = $dailyKey === null ? null : $this->cache->getItem($dailyKey);
            $checked = array_filter(JsonArray::orEmpty($daily?->get()), 'is_string');
            $unchecked = array_values(array_diff($nodeIds, $checked));
            if ($unchecked === []) {
                return ScheduleExecutionResult::skipped($this->translator->trans('admin_schedules_gameserver_depot_already_queued', domain: 'portal'));
            }
            $ids = $this->queueChecks($unchecked, $autoApply);
            if ($daily !== null) {
                $this->cache->save($daily->set([...$checked, ...$unchecked])->expiresAfter(172800));
            }

            return $ids === []
                ? ScheduleExecutionResult::skipped($this->translator->trans('admin_schedules_gameserver_depot_no_candidates', domain: 'portal'))
                : ScheduleExecutionResult::success($this->translator->trans('admin_schedules_gameserver_depot_queued', ['%count%' => count($ids)], 'portal'), $ids);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param non-empty-list<string> $nodeIds
     * @return list<string>
     */
    private function queueChecks(array $nodeIds, bool $autoApply): array
    {
        $active = $this->jobs->findActivePayloadValues(self::JOB_TYPE, 'instance_id');
        $ids = [];
        $afterId = 0;
        do {
            $instances = $this->instances->findSharedDepotCheckCandidates($nodeIds, $afterId, self::BATCH_SIZE);
            foreach ($instances as $instance) {
                $afterId = EntityIdentifier::require($instance->getId());
                if (isset($active[(string) $afterId])) {
                    continue;
                }
                $payload = $this->payloads->buildDepotRefreshPayload($instance);
                if ($payload === null) {
                    continue;
                }
                $job = new Job(self::JOB_TYPE, $payload + ['game_depot_auto_apply' => $autoApply]);
                $this->entityManager->persist($job);
                $ids[] = $job->getId();
            }
        } while (count($instances) === self::BATCH_SIZE);

        if ($ids !== []) {
            $this->entityManager->flush();
        }

        return $ids;
    }
}
