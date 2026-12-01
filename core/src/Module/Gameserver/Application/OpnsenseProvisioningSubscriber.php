<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Ports\Domain\Entity\PortAllocation;
use App\Module\Ports\Domain\Entity\PortBlock;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Contracts\Service\ResetInterface;

#[AsDoctrineListener(event: Events::onFlush, connection: 'default')]
final class OpnsenseProvisioningSubscriber implements EventSubscriberInterface, ResetInterface
{
    private ?EntityManagerInterface $pending = null;

    public function __construct(
        private readonly OpnsensePortSync $sync,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::TERMINATE => 'onTerminate',
            ConsoleEvents::TERMINATE => 'synchronizeCommittedChanges',
            WorkerMessageHandledEvent::class => 'synchronizeCommittedChanges',
            WorkerMessageFailedEvent::class => 'reset',
        ];
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $manager = $event->getObjectManager();
        $work = $manager->getUnitOfWork();
        foreach ($work->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Instance || $entity instanceof PortAllocation
                || ($entity instanceof PortBlock && $entity->getInstance() !== null)) {
                $this->pending = $manager;

                return;
            }
        }
        foreach ($work->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof Instance || $entity instanceof PortAllocation || $entity instanceof PortBlock) {
                $this->pending = $manager;

                return;
            }
        }
        foreach ($work->getScheduledEntityUpdates() as $entity) {
            $changes = $work->getEntityChangeSet($entity);
            $status = $changes['status'] ?? null;
            if (($entity instanceof PortBlock && isset($changes['instance'])) || ($entity instanceof Instance && (
                isset($changes['portBlockId']) || isset($changes['assignedPort']) || isset($changes['setupVars']) || isset($changes['template'])
                || (is_array($status) && in_array(InstanceStatus::Suspended, $status, true))
            ))) {
                $this->pending = $manager;

                return;
            }
        }
    }

    public function onTerminate(TerminateEvent $event): void
    {
        if ($event->getResponse()->getStatusCode() >= 400) {
            $this->reset();

            return;
        }
        $this->synchronizeCommittedChanges();
    }

    public function synchronizeCommittedChanges(): void
    {
        $manager = $this->pending;
        // An ORM flush can finish before the enclosing provisioning transaction commits.
        if ($manager === null || ($manager->isOpen() && $manager->getConnection()->isTransactionActive())) {
            return;
        }
        $this->reset();
        if (!$manager->isOpen()) {
            return;
        }

        try {
            $this->sync->run('provisioning');
        } catch (\Throwable $error) {
            $this->logger->warning('opnsense.provisioning_sync_failed', ['exception' => $error]);
        }
    }

    #[\Override]
    public function reset(): void
    {
        $this->pending = null;
    }
}
