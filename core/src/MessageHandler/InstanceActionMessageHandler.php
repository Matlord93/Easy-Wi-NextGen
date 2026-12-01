<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Module\Gameserver\Application\GameserverGameSwitcher;
use App\Message\InstanceActionMessage;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\JobLogger;
use App\Module\Core\Domain\Entity\Backup;
use App\Module\Core\Domain\Entity\BackupDefinition;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\InstanceSchedule;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\JobResult;
use App\Module\Core\Domain\Enum\BackupStatus;
use App\Module\Core\Domain\Enum\InstanceScheduleAction;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\JobResultStatus;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Repository\BackupDefinitionRepository;
use App\Repository\BackupRepository;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\InstanceScheduleRepository;
use App\Repository\JobRepositoryInterface;
use App\Repository\UserRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class InstanceActionMessageHandler
{
    public function __construct(
        private readonly InstanceRepositoryInterface $instanceRepository,
        private readonly InstanceScheduleRepository $instanceScheduleRepository,
        private readonly BackupDefinitionRepository $backupDefinitionRepository,
        private readonly BackupRepository $backupRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly JobLogger $jobLogger,
        private readonly EntityManagerInterface $entityManager,
        private readonly JobRepositoryInterface $jobRepository,
        private readonly LockFactory $locks,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(InstanceActionMessage $message): array
    {
        $action = $message->getAction();
        $payload = $message->getPayload();
        $actor = $this->userRepository->find($message->getActorId());
        $instance = $this->instanceRepository->find($message->getInstanceId());

        if ($instance === null) {
            throw new \RuntimeException('Instance not found.');
        }

        return match ($action) {
            'instance.settings.update' => $this->handleSettingsUpdate($instance, $actor, $payload),
            'instance.schedule.update' => $this->handleScheduleUpdate($instance, $actor, $payload),
            'instance.backup.create' => $this->handleBackupCreate($instance, $actor, $payload),
            'instance.backup.restore' => $this->handleBackupRestore($instance, $actor, $payload),
            'instance.addon.install', 'instance.addon.update', 'instance.addon.remove' => $this->handleAddonJob($instance, $actor, $action, $payload),
            default => $this->handleAgentJob($instance, $actor, $action, $payload),
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{job_id: string}|array{conflict: true}
     */
    private function handleAddonJob(Instance $instance, ?\App\Module\Core\Domain\Entity\User $actor, string $action, array $payload): array
    {
        $id = $instance->getId() ?? 0;
        $lock = $this->locks->createLock('gameserver.addon.'.$id);
        if (!$lock->acquire()) {
            return ['conflict' => true];
        }

        try {
            if (($payload['automatic'] ?? false) === true) {
                $this->entityManager->refresh($instance);
                if (!$instance->isAddonAutoUpdate() || $instance->getStatus() !== \App\Module\Core\Domain\Enum\InstanceStatus::Stopped) {
                    return ['conflict' => true];
                }
            }

            $blocking = $this->jobRepository->findLatestForInstance($id, 1, [
                'instance.addon.install', 'instance.addon.update', 'instance.addon.remove',
                'instance.start', 'instance.stop', 'instance.restart', 'instance.reinstall',
                GameserverGameSwitcher::JOB_TYPE,
                'sniper.install', 'sniper.update', 'instance.backup.create', 'instance.backup.restore',
            ], [JobStatus::Queued, JobStatus::Claimed, JobStatus::Running]);
            if ($blocking !== []) {
                return ['conflict' => true];
            }

            return $this->handleAgentJob($instance, $actor, $action, $payload);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{job_id: string}
     */
    private function handleSettingsUpdate(Instance $instance, ?\App\Module\Core\Domain\Entity\User $actor, array $payload): array
    {
        $policyValue = (string) ($payload['update_policy'] ?? InstanceUpdatePolicy::Manual->value);
        $policy = InstanceUpdatePolicy::tryFrom($policyValue) ?? throw new \InvalidArgumentException(sprintf('Invalid update_policy: %s', $policyValue));
        $lockedBuildId = $this->stringOrNull($payload['locked_build_id'] ?? null);
        $lockedVersion = $this->stringOrNull($payload['locked_version'] ?? null);
        $cronExpression = (string) ($payload['cron_expression'] ?? '');
        $timeZone = (string) ($payload['time_zone'] ?? 'UTC');

        $instance->setUpdatePolicy($policy);
        $instance->setLockedBuildId($lockedBuildId);
        $instance->setLockedVersion($lockedVersion);
        $this->entityManager->persist($instance);

        $schedule = $this->instanceScheduleRepository->findOneByInstanceAndAction($instance, InstanceScheduleAction::Update);
        if ($policy === InstanceUpdatePolicy::Auto) {
            if ($schedule === null) {
                $schedule = new InstanceSchedule(
                    $instance,
                    $instance->getCustomer(),
                    InstanceScheduleAction::Update,
                    $cronExpression,
                    $timeZone,
                    true,
                );
            } else {
                $schedule->update(InstanceScheduleAction::Update, $cronExpression, $timeZone, true);
            }
            $this->entityManager->persist($schedule);
        } elseif ($schedule !== null) {
            $schedule->update(InstanceScheduleAction::Update, $schedule->getCronExpression(), $schedule->getTimeZone(), false);
            $this->entityManager->persist($schedule);
        }

        $job = new Job('instance.settings.update', $payload);
        $this->entityManager->persist($job);
        $this->jobLogger->log($job, 'Settings update queued.', 0);
        $this->completeJob($job, ['message' => 'Settings updated.']);

        $this->auditLogger->log($actor, 'instance.update.settings_updated', [
            'instance_id' => $instance->getId(),
            'customer_id' => $instance->getCustomer()->getId(),
            'policy' => $policy->value,
            'locked_build_id' => $instance->getLockedBuildId(),
            'locked_version' => $instance->getLockedVersion(),
            'cron_expression' => $schedule?->getCronExpression(),
            'time_zone' => $schedule?->getTimeZone(),
            'schedule_enabled' => $schedule?->isEnabled(),
            'job_id' => $job->getId(),
        ]);

        $this->entityManager->flush();

        return [
            'job_id' => $job->getId(),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{job_id: string, schedule_id: int|null}
     */
    private function handleScheduleUpdate(Instance $instance, ?\App\Module\Core\Domain\Entity\User $actor, array $payload): array
    {
        $actionValue = (string) ($payload['action'] ?? '');
        $action = InstanceScheduleAction::tryFrom($actionValue) ?? throw new \InvalidArgumentException(sprintf('Invalid schedule action: %s', $actionValue));
        $cronExpression = (string) ($payload['cron_expression'] ?? '');
        $timeZone = (string) ($payload['time_zone'] ?? 'UTC');
        $enabled = (bool) ($payload['enabled'] ?? true);

        $schedule = $this->instanceScheduleRepository->findOneByInstanceAndAction($instance, $action);
        if ($enabled) {
            if ($schedule === null) {
                $schedule = new InstanceSchedule(
                    $instance,
                    $instance->getCustomer(),
                    $action,
                    $cronExpression,
                    $timeZone,
                    true,
                );
            } else {
                $schedule->update($action, $cronExpression, $timeZone, true);
            }
            $this->entityManager->persist($schedule);
        } elseif ($schedule !== null) {
            $schedule->update($action, $schedule->getCronExpression(), $schedule->getTimeZone(), false);
            $this->entityManager->persist($schedule);
        }

        $job = new Job('instance.schedule.update', $payload);
        $this->entityManager->persist($job);
        $this->jobLogger->log($job, 'Schedule update queued.', 0);
        $this->completeJob($job, ['message' => 'Schedule updated.']);

        $this->auditLogger->log($actor, 'instance.schedule.updated', [
            'instance_id' => $instance->getId(),
            'customer_id' => $instance->getCustomer()->getId(),
            'action' => $action->value,
            'cron_expression' => $schedule?->getCronExpression(),
            'time_zone' => $schedule?->getTimeZone(),
            'enabled' => $schedule?->isEnabled(),
            'job_id' => $job->getId(),
        ]);

        $this->entityManager->flush();

        return [
            'job_id' => $job->getId(),
            'schedule_id' => $schedule?->getId(),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{job_id: string, backup_id: ?int}
     */
    private function handleBackupCreate(Instance $instance, ?\App\Module\Core\Domain\Entity\User $actor, array $payload): array
    {
        $definitionId = $payload['definition_id'] ?? null;
        if (!is_int($definitionId) && !is_string($definitionId)) {
            throw new \RuntimeException('Backup definition is required.');
        }

        $definition = $this->backupDefinitionRepository->find((int) $definitionId);
        if (!$definition instanceof BackupDefinition) {
            throw new \RuntimeException('Backup definition not found.');
        }

        $activeBackup = $this->findActiveBackupForDefinition($definition);
        $activeJob = $activeBackup?->getJob();
        if ($activeBackup !== null && $activeJob !== null) {
            return [
                'job_id' => $activeJob->getId(),
                'backup_id' => $activeBackup->getId(),
            ];
        }

        $backup = new Backup($definition, BackupStatus::Queued);
        $backup->setGameTemplateId($instance->getTemplate()->getId());
        $this->entityManager->persist($backup);
        $this->entityManager->flush();

        $jobPayload = array_merge($payload, [
            'backup_id' => $backup->getId(),
            'template_id' => $instance->getTemplate()->getId(),
            'install_path' => $instance->getInstallPath(),
        ]);

        $job = new Job('instance.backup.create', $jobPayload);
        $this->entityManager->persist($job);
        $backup->setJob($job);
        $this->entityManager->persist($backup);
        $this->jobLogger->log($job, 'Backup queued.', 0);

        $this->auditLogger->log($actor, 'instance.backup.queued', [
            'instance_id' => $instance->getId(),
            'customer_id' => $instance->getCustomer()->getId(),
            'backup_id' => $backup->getId(),
            'definition_id' => $definition->getId(),
            'job_id' => $job->getId(),
        ]);

        $this->entityManager->flush();

        return [
            'job_id' => $job->getId(),
            'backup_id' => $backup->getId(),
        ];
    }


    private function findActiveBackupForDefinition(BackupDefinition $definition): ?Backup
    {
        foreach ($this->backupRepository->findByDefinition($definition) as $backup) {
            if (!in_array($backup->getStatus(), [BackupStatus::Queued, BackupStatus::Running], true)) {
                continue;
            }

            $job = $backup->getJob();
            if (!$job instanceof Job || $job->getStatus()->isTerminal()) {
                continue;
            }

            return $backup;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{job_id: string, backup_id: int|null, pre_backup_job_id: null|string}
     */
    private function handleBackupRestore(Instance $instance, ?\App\Module\Core\Domain\Entity\User $actor, array $payload): array
    {
        $backupId = $payload['backup_id'] ?? null;
        if (!is_int($backupId) && !is_string($backupId)) {
            throw new \RuntimeException('Backup id is required.');
        }

        if (!((string) ($payload['confirm'] ?? 'false') === 'true')) {
            throw new \RuntimeException('Restore confirmation is required.');
        }

        $backup = $this->backupRepository->find((int) $backupId);
        if (!$backup instanceof Backup) {
            throw new \RuntimeException('Backup not found.');
        }

        if (!$backup->matchesGameTemplate($instance)) {
            throw new \RuntimeException('backup_game_template_mismatch');
        }

        if (($backup->getArchivePath() ?? '') === '') {
            throw new \RuntimeException('Backup archive path is missing.');
        }

        $preBackupJob = null;
        if ((string) ($payload['pre_backup'] ?? 'false') === 'true') {
            $preBackupPayload = $payload;
            $preBackupPayload['definition_id'] = $backup->getDefinition()->getId();
            $preBackupResult = $this->handleBackupCreate($instance, $actor, $preBackupPayload);
            $preBackupJobId = $preBackupResult['job_id'] ?? null;
            if (is_string($preBackupJobId) && $preBackupJobId !== '') {
                $preBackupJob = $preBackupJobId;
            }
        }

        $jobPayload = array_merge($payload, [
            'backup_path' => $backup->getArchivePath(),
            'backup_sha256' => $backup->getChecksumSha256(),
            'template_id' => $instance->getTemplate()->getId(),
            'install_path' => $instance->getInstallPath(),
        ]);

        $job = new Job('instance.backup.restore', $jobPayload);
        $this->entityManager->persist($job);
        $this->jobLogger->log($job, 'Restore queued.', 0);

        $this->auditLogger->log($actor, 'instance.backup.restore_queued', [
            'instance_id' => $instance->getId(),
            'customer_id' => $instance->getCustomer()->getId(),
            'backup_id' => $backup->getId(),
            'job_id' => $job->getId(),
            'pre_backup_job_id' => $preBackupJob,
        ]);

        $this->entityManager->flush();

        return [
            'job_id' => $job->getId(),
            'backup_id' => $backup->getId(),
            'pre_backup_job_id' => $preBackupJob,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{job_id: string}
     */
    private function handleAgentJob(Instance $instance, ?\App\Module\Core\Domain\Entity\User $actor, string $action, array $payload): array
    {
        $job = new Job($action, $payload);
        $this->entityManager->persist($job);
        $this->jobLogger->log($job, 'Job queued.', 0);

        $this->auditLogger->log($actor, sprintf('%s.queued', $action), [
            'instance_id' => $instance->getId(),
            'customer_id' => $instance->getCustomer()->getId(),
            'job_id' => $job->getId(),
        ]);

        $this->entityManager->flush();

        return [
            'job_id' => $job->getId(),
        ];
    }

    private function completeJob(Job $job, array $output): void
    {
        $job->transitionTo(JobStatus::Running);
        $jobResult = new JobResult($job, JobResultStatus::Succeeded, $output, new \DateTimeImmutable());
        $job->transitionTo(JobStatus::Succeeded);
        $job->attachResult($jobResult);
        $this->entityManager->persist($jobResult);
        $this->jobLogger->log($job, 'Completed.', 100);
    }

    private function stringOrNull(mixed $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }
}
