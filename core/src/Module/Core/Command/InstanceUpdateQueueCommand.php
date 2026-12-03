<?php

declare(strict_types=1);

namespace App\Module\Core\Command;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\DiskEnforcementService;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Enum\InstanceScheduleAction;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Gameserver\Application\InstanceJobPayloadBuilder;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Repository\InstanceScheduleRepository;
use Cron\CronExpression;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'instance:update:queue',
    description: 'Queue scheduled instance updates for auto-update policies.',
)]
final class InstanceUpdateQueueCommand extends Command
{
    private const DEFAULT_BATCH_SIZE = 100;

    public function __construct(
        private readonly InstanceScheduleRepository $instanceScheduleRepository,
        private readonly InstanceJobPayloadBuilder $instanceJobPayloadBuilder,
        private readonly DiskEnforcementService $diskEnforcementService,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $now = new \DateTimeImmutable();
        $schedules = $this->instanceScheduleRepository->findBy(['action' => InstanceScheduleAction::Update], ['id' => 'ASC'], self::DEFAULT_BATCH_SIZE);
        $queued = 0;

        foreach ($schedules as $schedule) {
            if (!$schedule->isEnabled()) {
                continue;
            }

            $instance = $schedule->getInstance();
            if ($instance->getUpdatePolicy() !== InstanceUpdatePolicy::Auto || $instance->getStorageMode() === GameserverStorageMode::Shared) {
                continue;
            }

            if ($instance->getStatus() === InstanceStatus::Suspended) {
                continue;
            }

            $cronExpression = $schedule->getCronExpression();
            if (!CronExpression::isValidExpression($cronExpression)) {
                continue;
            }

            $timeZone = $schedule->getTimeZone() ?? 'UTC';
            if ($timeZone === '') {
                $timeZone = 'UTC';
            }
            $timeZoneObj = new \DateTimeZone($timeZone);
            $nowLocal = $now->setTimezone($timeZoneObj);
            $cron = new CronExpression($cronExpression);
            $previousRun = $cron->getPreviousRunDate($nowLocal, 0, true);

            $lastQueuedAt = $instance->getLastUpdateQueuedAt();
            if ($lastQueuedAt !== null && $lastQueuedAt->setTimezone($timeZoneObj) >= $previousRun) {
                continue;
            }

            if ($this->diskEnforcementService->guardInstanceAction($instance, $now) !== null) {
                continue;
            }

            $job = new Job('sniper.update', $this->instanceJobPayloadBuilder->buildSniperUpdatePayload(
                $instance,
                $instance->getLockedBuildId(),
                $instance->getLockedVersion(),
            ));
            $this->entityManager->persist($job);
            $instance->setLastUpdateQueuedAt($now);
            $instance->setStatus(InstanceStatus::Provisioning);
            $this->entityManager->persist($instance);
            $schedule->setLastQueuedAt($now);
            $this->entityManager->persist($schedule);

            $this->auditLogger->log(null, 'instance.update.queued', [
                'instance_id' => $instance->getId(),
                'job_id' => $job->getId(),
                'policy' => $instance->getUpdatePolicy()->value,
                'cron_expression' => $cronExpression,
                'time_zone' => $timeZone,
                'source' => 'auto.schedule',
            ]);

            $queued++;
        }

        $this->entityManager->flush();

        $output->writeln(sprintf('Queued %d instance update(s).', $queued));

        return Command::SUCCESS;
    }
}
