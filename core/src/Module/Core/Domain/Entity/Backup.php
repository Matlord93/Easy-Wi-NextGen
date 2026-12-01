<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Entity;

use App\Module\Core\Domain\Enum\BackupStatus;
use App\Module\Core\Domain\Event\ResourceEventSource;
use App\Module\Core\Domain\Event\ResourceEventSourceTrait;
use App\Repository\BackupRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Doctrine hydrates and proxies this entity; Twig also calls its public accessors.
 *
 * @psalm-api
 */
#[ORM\Entity(repositoryClass: BackupRepository::class)]
#[ORM\Table(name: 'backups')]
#[ORM\Index(name: 'idx_backups_definition', columns: ['definition_id'])]
#[ORM\Index(name: 'idx_backups_job', columns: ['job_id'])]
class Backup implements ResourceEventSource
{
    use ResourceEventSourceTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: BackupDefinition::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private BackupDefinition $definition;

    #[ORM\ManyToOne(targetEntity: Job::class)]
    #[ORM\JoinColumn(name: 'job_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?Job $job = null;

    #[ORM\Column(enumType: BackupStatus::class)]
    private BackupStatus $status;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $completedAt = null;

    #[ORM\Column(type: 'bigint', nullable: true)]
    private ?int $sizeBytes = null;

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $checksumSha256 = null;

    #[ORM\Column(length: 1024, nullable: true)]
    private ?string $archivePath = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $errorCode = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $errorMessage = null;

    #[ORM\Column(nullable: true)]
    private ?int $gameTemplateId = null;

    public function getGameTemplateId(): ?int
    {
        return $this->gameTemplateId;
    }

    public function setGameTemplateId(?int $templateId): void
    {
        $this->gameTemplateId = $templateId;
    }

    public function matchesGameTemplate(Instance $instance): bool
    {
        // Untagged backups predate switching and belong to the original game.
        return ($this->gameTemplateId ?? $instance->getOriginalGameTemplateId()) === $instance->getTemplate()->getId();
    }

    public function __construct(BackupDefinition $definition, BackupStatus $status)
    {
        $this->definition = $definition;
        $this->status = $status;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    #[ORM\Column(nullable: true)] private ?\DateTimeImmutable $deletedAt = null;
    #[ORM\ManyToOne(targetEntity: Job::class), ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')] private ?Job $cleanupJob = null;
    public function getDeletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function markDeleted(\DateTimeImmutable $now): void
    {
        $this->deletedAt = $now;
    }

    public function getCleanupJob(): ?Job
    {
        return $this->cleanupJob;
    }

    public function setCleanupJob(Job $job): void
    {
        $this->cleanupJob = $job;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDefinition(): BackupDefinition
    {
        return $this->definition;
    }

    public function getJob(): ?Job
    {
        return $this->job;
    }

    public function setJob(?Job $job): void
    {
        $this->job = $job;
        $this->touch();
    }

    public function getStatus(): BackupStatus
    {
        return $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getCompletedAt(): ?\DateTimeImmutable
    {
        return $this->completedAt;
    }

    public function getSizeBytes(): ?int
    {
        return $this->sizeBytes;
    }

    public function setSizeBytes(?int $sizeBytes): void
    {
        $this->sizeBytes = $sizeBytes;
        $this->touch();
    }

    public function getChecksumSha256(): ?string
    {
        return $this->checksumSha256;
    }

    public function setChecksumSha256(?string $checksumSha256): void
    {
        $this->checksumSha256 = $checksumSha256;
        $this->touch();
    }

    public function getArchivePath(): ?string
    {
        return null === $this->deletedAt ? $this->archivePath : null;
    }

    public function setArchivePath(?string $archivePath): void
    {
        $this->archivePath = $archivePath;
        $this->touch();
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function setError(?string $errorCode, ?string $errorMessage): void
    {
        $this->errorCode = $errorCode;
        $this->errorMessage = $errorMessage;
        $this->touch();
    }

    public function markStatus(BackupStatus $status, ?\DateTimeImmutable $completedAt = null): void
    {
        $this->status = $status;
        if (null !== $completedAt) {
            $this->completedAt = $completedAt;
        }
        if (BackupStatus::Succeeded === $status) {
            $this->errorCode = null;
            $this->errorMessage = null;
        }
        $this->touch();
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
