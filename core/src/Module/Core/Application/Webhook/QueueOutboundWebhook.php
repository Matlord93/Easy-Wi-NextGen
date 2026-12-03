<?php

declare(strict_types=1);

namespace App\Module\Core\Application\Webhook;

use App\Extension\Event\JobAfterResultEvent;
use App\Module\Core\Domain\Entity\OutboundWebhookDelivery;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: 'extension.job.after_result')]
final readonly class QueueOutboundWebhook
{
    /** Report lifecycle actions and backups. Routine health checks and measurement jobs are intentionally excluded. */
    private const array JOB_TYPES = [
        'sniper.install', 'sniper.update', 'sniper.rollback',
        'instance.create', 'instance.reinstall', 'instance.delete', 'instance.game.switch',
        'instance.start', 'instance.stop', 'instance.restart',
        'instance.backup.create', 'instance.backup.restore', 'instance.addon.install', 'instance.addon.remove',
        'instance.addon.update', 'webspace.create', 'webspace.provision', 'webspace.delete', 'webspace.backup',
    ];

    public function __construct(
        private OutboundWebhookSettings $settings,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(JobAfterResultEvent $event): void
    {
        $jobType = $event->job->getType();
        if (!in_array($jobType, self::JOB_TYPES, true)) {
            return;
        }

        $settings = $this->settings->read();
        $name = 'job.'.$event->jobResult->getStatus()->value;
        if (!$settings['enabled'] || '' === $settings['revision'] || !in_array($name, $settings['events'], true)) {
            return;
        }

        $this->em->persist(new OutboundWebhookDelivery(
            $event->job->getId(),
            $settings['revision'],
            $name,
            $jobType,
            $event->jobResult->getCompletedAt(),
            new \DateTimeImmutable(),
        ));
    }
}
