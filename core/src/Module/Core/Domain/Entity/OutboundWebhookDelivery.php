<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Entity;

use Doctrine\ORM\Mapping as ORM;

/** @psalm-api Doctrine persists through the entity; the outbox claims through DBAL. */
#[ORM\Entity]
#[ORM\Table(name: 'outbound_webhook_deliveries')]
#[ORM\Index(name: 'idx_outbound_webhook_due', columns: ['status', 'available_at'])]
#[ORM\Index(name: 'idx_outbound_webhook_retention', columns: ['created_at'])]
class OutboundWebhookDelivery
{
    #[ORM\Column(length: 12)]
    private string $status = 'pending';

    #[ORM\Column]
    private int $attempts = 0;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $outcome = null;

    #[ORM\Column]
    private \DateTimeImmutable $availableAt;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 32)]
        private string $id,
        #[ORM\Column(length: 32)]
        private string $endpointRevision,
        #[ORM\Column(length: 20)]
        private string $eventName,
        #[ORM\Column(length: 64)]
        private string $jobType,
        #[ORM\Column]
        private \DateTimeImmutable $occurredAt,
        #[ORM\Column]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->availableAt = $createdAt;
    }
}
