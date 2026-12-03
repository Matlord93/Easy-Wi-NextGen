<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Entity;

use App\Module\Core\Domain\Enum\InstanceDiskState;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Event\ResourceEventSource;
use App\Module\Core\Domain\Event\ResourceEventSourceTrait;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Repository\InstanceRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Doctrine hydrates and proxies this entity; Twig also calls its public accessors.
 *
 * @psalm-api
 */
#[ORM\Entity(repositoryClass: InstanceRepository::class)]
#[ORM\Table(name: 'instances')]
class Instance implements ResourceEventSource
{
    use ResourceEventSourceTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false)]
    private User $customer;

    #[ORM\ManyToOne(targetEntity: Template::class)]
    #[ORM\JoinColumn(nullable: false)]
    private Template $template;

    #[ORM\ManyToOne(targetEntity: Agent::class)]
    #[ORM\JoinColumn(nullable: false)]
    private Agent $node;

    #[ORM\Column(options: ['default' => false])]
    private bool $addonAutoUpdate = false;

    /** @var array<int|'reset', string|null>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $addonInstallations = null;

    #[ORM\Column]
    private int $cpuLimit;

    #[ORM\Column]
    private int $ramLimit;

    #[ORM\Column]
    private int $diskLimit;

    #[ORM\Column(type: 'bigint')]
    private int $diskLimitBytes;

    #[ORM\Column(type: 'bigint')]
    private int $diskUsedBytes = 0;

    #[ORM\Column(type: 'bigint', nullable: true)]
    private ?int $diskExclusiveBytes = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $diskMeasuredWithReflink = false;

    #[ORM\Column(enumType: InstanceDiskState::class)]
    private InstanceDiskState $diskState = InstanceDiskState::Ok;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $diskLastScannedAt = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $diskScanError = null;

    #[ORM\Column(type: 'json', name: 'query_status_cache')]
    private array $queryStatusCache = [];

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $queryCheckedAt = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $portBlockId = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $steamAccount = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $gslKey = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $serverName = null;

    public const int DEFAULT_SLOTS = 16;

    #[ORM\Column]
    private int $slots = self::DEFAULT_SLOTS;

    #[ORM\Column]
    private int $maxSlots = self::DEFAULT_SLOTS;

    #[ORM\Column]
    private int $currentSlots = self::DEFAULT_SLOTS;

    #[ORM\Column]
    private bool $lockSlots = false;

    #[ORM\Column(nullable: true)]
    private ?int $assignedPort = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $startScriptPath = null;

    #[ORM\Column(enumType: InstanceStatus::class)]
    private InstanceStatus $status;

    #[ORM\Column(enumType: InstanceUpdatePolicy::class)]
    private InstanceUpdatePolicy $updatePolicy;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $instanceBaseDir = null;

    #[ORM\Column(length: 1024, nullable: true)]
    private ?string $installPath = null;

    /** @var null|array{allowed?: list<int>, root?: string, original?: int} */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $gameSwitchSettings = null;

    #[ORM\Column(type: 'json')]
    private array $setupVars = [];

    #[ORM\Column(type: 'json')]
    private array $setupSecrets = [];

    /** @var array<string, array{content: string, updated_at: string, format?: string, name?: string, source?: string, scope?: string, editable?: bool, last_updated_at?: string, last_hash?: string, previous_hash?: null|string, last_applied_at?: string, last_apply_error_code?: ?string, last_apply_error_message?: ?string, last_apply_status?: 'failed'|'succeeded'}> */
    #[ORM\Column(type: 'json', name: 'config_overrides')]
    private array $configOverrides = [];

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $lockedBuildId = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $lockedVersion = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $currentBuildId = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $currentVersion = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $previousBuildId = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $previousVersion = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $installedVersion = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $installedBuildId = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $installedChannel = null;

    #[ORM\Column(length: 4, nullable: true)]
    private ?string $installedJavaVersion = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $installedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUpdateQueuedAt = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $watchdogEnabled = false;

    #[ORM\Column(options: ['default' => false])]
    private bool $sharedStorageEnabled = false;

    #[ORM\Column(length: 16, enumType: GameserverStorageMode::class, options: ['default' => 'auto'])]
    private GameserverStorageMode $storageMode = GameserverStorageMode::Auto;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /**
     * @var Collection<int, InstanceSchedule>
     */
    #[ORM\OneToMany(mappedBy: 'instance', targetEntity: InstanceSchedule::class, cascade: ['persist'], orphanRemoval: true)]
    private Collection $schedules;

    public function __construct(
        User $customer,
        Template $template,
        Agent $node,
        int $cpuLimit,
        int $ramLimit,
        int $diskLimit,
        ?string $portBlockId,
        InstanceStatus $status,
        InstanceUpdatePolicy $updatePolicy = InstanceUpdatePolicy::Manual,
        int $initialSlots = self::DEFAULT_SLOTS,
    ) {
        $this->customer = $customer;
        $this->template = $template;
        $this->node = $node;
        $this->cpuLimit = $cpuLimit;
        $this->ramLimit = $ramLimit;
        $this->diskLimit = $diskLimit;
        $this->diskLimitBytes = $this->toDiskLimitBytes($diskLimit);
        $this->portBlockId = $portBlockId;
        $this->status = $status;
        $this->updatePolicy = $updatePolicy;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
        $this->schedules = new ArrayCollection();
        $this->slots = $this->maxSlots = $this->currentSlots = $initialSlots;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCustomer(): User
    {
        return $this->customer;
    }

    public function getTemplate(): Template
    {
        return $this->template;
    }

    public function getNode(): Agent
    {
        return $this->node;
    }

    public function getCpuLimit(): int
    {
        return $this->cpuLimit;
    }

    public function setCpuLimit(int $cpuLimit): void
    {
        $this->cpuLimit = $cpuLimit;
        $this->touch();
    }

    public function getRamLimit(): int
    {
        return $this->ramLimit;
    }

    public function setRamLimit(int $ramLimit): void
    {
        $this->ramLimit = $ramLimit;
        $this->touch();
    }

    public function getDiskLimit(): int
    {
        if ($this->diskLimit <= 0 && $this->diskLimitBytes > 0) {
            return (int) ceil($this->diskLimitBytes / (1024 * 1024));
        }

        return $this->diskLimit;
    }

    public function setDiskLimit(int $diskLimit): void
    {
        $this->diskLimit = $diskLimit;
        $this->diskLimitBytes = $this->toDiskLimitBytes($diskLimit);
        $this->touch();
    }

    public function getDiskLimitBytes(): int
    {
        if ($this->diskLimitBytes <= 0 && $this->diskLimit > 0) {
            return $this->toDiskLimitBytes($this->diskLimit);
        }

        return $this->diskLimitBytes;
    }

    public function setDiskLimitBytes(int $diskLimitBytes): void
    {
        $this->diskLimitBytes = max(0, $diskLimitBytes);
        $this->diskLimit = $this->diskLimitBytes > 0 ? (int) ceil($this->diskLimitBytes / (1024 * 1024)) : 0;
        $this->touch();
    }

    public function getDiskUsedBytes(): int
    {
        return $this->diskUsedBytes;
    }

    public function setDiskUsedBytes(int $diskUsedBytes): void
    {
        $this->diskUsedBytes = max(0, $diskUsedBytes);
        $this->touch();
    }

    public function getDiskExclusiveBytes(): ?int
    {
        return $this->diskExclusiveBytes;
    }

    public function setDiskExclusiveBytes(?int $diskExclusiveBytes): void
    {
        $this->diskExclusiveBytes = $diskExclusiveBytes;
        $this->touch();
    }

    public function isDiskMeasuredWithReflink(): bool
    {
        return $this->diskMeasuredWithReflink;
    }

    public function setDiskMeasuredWithReflink(bool $diskMeasuredWithReflink): void
    {
        $this->diskMeasuredWithReflink = $diskMeasuredWithReflink;
        $this->touch();
    }

    public function getDiskState(): InstanceDiskState
    {
        return $this->diskState;
    }

    public function setDiskState(InstanceDiskState $diskState): void
    {
        $this->diskState = $diskState;
        $this->touch();
    }

    public function getDiskLastScannedAt(): ?\DateTimeImmutable
    {
        return $this->diskLastScannedAt;
    }

    public function setDiskLastScannedAt(?\DateTimeImmutable $diskLastScannedAt): void
    {
        $this->diskLastScannedAt = $diskLastScannedAt;
        $this->touch();
    }

    public function getDiskScanError(): ?string
    {
        return $this->diskScanError;
    }

    public function setDiskScanError(?string $diskScanError): void
    {
        $this->diskScanError = $diskScanError;
        $this->touch();
    }

    public function getQueryStatusCache(): array
    {
        return $this->queryStatusCache;
    }

    public function setQueryStatusCache(array $queryStatusCache): void
    {
        $this->queryStatusCache = $queryStatusCache;
        $this->touch();
    }

    public function getQueryCheckedAt(): ?\DateTimeImmutable
    {
        return $this->queryCheckedAt;
    }

    public function setQueryCheckedAt(?\DateTimeImmutable $queryCheckedAt): void
    {
        $this->queryCheckedAt = $queryCheckedAt;
        $this->touch();
    }

    public function getPortBlockId(): ?string
    {
        return $this->portBlockId;
    }

    public function getSteamAccount(): ?string
    {
        return $this->steamAccount;
    }

    public function setSteamAccount(?string $steamAccount): void
    {
        $this->steamAccount = $steamAccount;
        $this->touch();
    }

    public function getGslKey(): ?string
    {
        return $this->gslKey;
    }

    public function setGslKey(?string $gslKey): void
    {
        $this->gslKey = $gslKey;
        $this->touch();
    }

    public function getServerName(): ?string
    {
        return $this->serverName;
    }

    public function setServerName(?string $serverName): void
    {
        $this->serverName = $serverName;
        $this->touch();
    }

    public function getStartScriptPath(): ?string
    {
        return $this->startScriptPath;
    }

    public function setStartScriptPath(?string $startScriptPath): void
    {
        $this->startScriptPath = $startScriptPath;
        $this->touch();
    }

    public function getSlots(): int
    {
        return $this->slots;
    }

    public function setSlots(int $slots): void
    {
        $this->slots = max(0, $slots);
        $this->touch();
    }

    public function getMaxSlots(): int
    {
        return $this->maxSlots;
    }

    public function setMaxSlots(int $maxSlots): void
    {
        $this->maxSlots = max(0, $maxSlots);
        if ($this->currentSlots > $this->maxSlots) {
            $this->currentSlots = $this->maxSlots;
        }
        $this->touch();
    }

    public function getCurrentSlots(): int
    {
        return $this->currentSlots;
    }

    public function setCurrentSlots(int $currentSlots): void
    {
        $this->currentSlots = max(0, $currentSlots);
        if ($this->currentSlots > $this->maxSlots) {
            $this->currentSlots = $this->maxSlots;
        }
        $this->touch();
    }

    public function isLockSlots(): bool
    {
        return $this->lockSlots;
    }

    public function setLockSlots(bool $lockSlots): void
    {
        $this->lockSlots = $lockSlots;
        if ($this->lockSlots) {
            $this->currentSlots = $this->maxSlots;
        }
        $this->touch();
    }

    public function getAssignedPort(): ?int
    {
        return $this->assignedPort;
    }

    public function setAssignedPort(?int $assignedPort): void
    {
        $this->assignedPort = $assignedPort;
        $this->touch();
    }

    public function setPortBlockId(?string $portBlockId): void
    {
        $this->portBlockId = $portBlockId;
        $this->touch();
    }

    public function getStatus(): InstanceStatus
    {
        return $this->status;
    }

    public function setStatus(InstanceStatus $status): void
    {
        $this->status = $status;
        $this->touch();
    }

    public function getUpdatePolicy(): InstanceUpdatePolicy
    {
        return $this->updatePolicy;
    }

    public function getInstanceBaseDir(): ?string
    {
        return $this->instanceBaseDir;
    }

    public function setInstanceBaseDir(?string $instanceBaseDir): void
    {
        $normalized = $instanceBaseDir !== null ? trim($instanceBaseDir) : null;
        $this->instanceBaseDir = $normalized !== '' ? $normalized : null;
        $this->touch();
    }


    public function getInstallPath(): ?string
    {
        return $this->installPath;
    }

    public function setInstallPath(?string $installPath): void
    {
        $normalized = $installPath !== null ? trim($installPath) : null;
        if ($normalized !== null && $normalized !== '' && !$this->isAbsoluteInstallPath($normalized)) {
            throw new \InvalidArgumentException('install_path must be absolute.');
        }

        $this->installPath = $normalized !== '' ? $normalized : null;
        $this->touch();
    }

    /** @return list<int> */
    public function getAllowedGameTemplateIds(): array
    {
        return $this->gameSwitchSettings['allowed'] ?? [];
    }

    /** @param list<int> $templateIds */
    public function setAllowedGameTemplateIds(array $templateIds): void
    {
        $this->gameSwitchSettings['allowed'] = array_values(array_unique($templateIds));
        $this->touch();
    }

    public function getGameSwitchRoot(): ?string
    {
        return $this->gameSwitchSettings['root'] ?? null;
    }

    public function getOriginalGameTemplateId(): ?int
    {
        return $this->gameSwitchSettings['original'] ?? $this->template->getId();
    }

    public function rememberGameSwitchRoot(string $root, int $originalTemplateId): void
    {
        $this->gameSwitchSettings['root'] ??= $root;
        $this->gameSwitchSettings['original'] ??= $originalTemplateId;
    }

    /** Build a fresh game installation without modifying the active instance. */
    public function draftForGame(Template $template, string $path): self
    {
        $draft = clone $this;
        $draft->activateGame($template, $path);

        return $draft;
    }

    public function activateGame(Template $template, string $path): void
    {
        $this->template = $template;
        $this->setInstallPath($path);
        $this->setupVars = [];
        $this->setupSecrets = [];
        $this->configOverrides = [];
        $this->addonInstallations = null;
        $this->addonAutoUpdate = false;
        $this->steamAccount = null;
        $this->gslKey = null;
        $this->currentSlots = $this->maxSlots;
        $this->lockedVersion = null;
        $this->lockedBuildId = null;
        $this->startScriptPath = null;
        $this->currentBuildId = $this->currentVersion = null;
        $this->previousBuildId = $this->previousVersion = null;
        $this->installedBuildId = $this->installedVersion = $this->installedChannel = $this->installedJavaVersion = null;
        $this->installedAt = $this->lastUpdateQueuedAt = null;
    }

    private function isAbsoluteInstallPath(string $path): bool
    {
        if (str_starts_with($path, '/')) {
            return true;
        }

        return preg_match('/^[a-zA-Z]:\\\\/', $path) === 1
            || str_starts_with($path, '\\\\');
    }

    public function getSetupVars(): array
    {
        return $this->setupVars;
    }

    public function setSetupVars(array $setupVars): void
    {
        $this->setupVars = $setupVars;
        $this->touch();
    }

    /** @param mixed $value template-specific setup value stored as supplied */
    public function setSetupVar(string $key, mixed $value): void
    {
        $this->setupVars[$key] = $value;
        $this->touch();
    }

    public function getSetupSecrets(): array
    {
        return $this->setupSecrets;
    }

    public function setSetupSecrets(array $setupSecrets): void
    {
        $this->setupSecrets = $setupSecrets;
        $this->touch();
    }

    /**
     * @param array{key_id: string, nonce: string, ciphertext: string} $payload
     */
    public function setSetupSecret(string $key, array $payload): void
    {
        $this->setupSecrets[$key] = $payload;
        $this->touch();
    }

    public function hasSetupSecret(string $key): bool
    {
        return array_key_exists($key, $this->setupSecrets);
    }

    /**
     * @return array<string, array{content: string, updated_at: string, format?: string, name?: string, source?: string, scope?: string, editable?: bool, last_updated_at?: string,
     * last_hash?: string, previous_hash?: null|string, last_applied_at?: string, last_apply_error_code?:
     * ?string, last_apply_error_message?: ?string, last_apply_status?: 'failed'|'succeeded'}>
     */
    public function getConfigOverrides(): array
    {
        return $this->configOverrides;
    }

    public function isAddonAutoUpdate(): bool
    {
        return $this->addonAutoUpdate;
    }

    public function setAddonAutoUpdate(bool $enabled): void
    {
        $this->addonAutoUpdate = $enabled;
        $this->touch();
    }

    /** @return array<int|'reset', string|null> */
    public function getAddonInstallations(): array
    {
        return $this->addonInstallations ?? [];
    }

    public function recordAddonInstallation(int $addonId, ?string $version): void
    {
        $this->addonInstallations[$addonId] = $version;
        $this->touch();
    }

    public function resetAddonInstallations(): void
    {
        $this->addonInstallations = ['reset' => null];
        $this->touch();
    }

    /**
     * @param array<string, array{content: string, updated_at: string, format?: string, name?: string, source?: string, scope?: string, editable?: bool, last_updated_at?: string, last_hash?: string, previous_hash?: null|string, last_applied_at?: string, last_apply_error_code?: ?string, last_apply_error_message?: ?string, last_apply_status?: 'failed'|'succeeded'}> $configOverrides
     */
    public function setConfigOverrides(array $configOverrides): void
    {
        $this->configOverrides = $configOverrides;
        $this->touch();
    }

    public function setConfigOverride(string $filePath, string $content): void
    {
        $normalized = trim($filePath);
        if ($normalized === '') {
            return;
        }

        $now = (new \DateTimeImmutable())->format(DATE_ATOM);
        $newHash = hash('sha256', $content);
        $previousHash = null;
        if (isset($this->configOverrides[$normalized])) {
            $previousHash = $this->configOverrides[$normalized]['last_hash']
                ?? hash('sha256', $this->configOverrides[$normalized]['content']);
        }

        $this->configOverrides[$normalized] = [
            'content' => $content,
            'updated_at' => $now,
            'last_updated_at' => $now,
            'last_hash' => $newHash,
            'previous_hash' => $previousHash,
        ];
        $this->touch();
    }

    public function setUpdatePolicy(InstanceUpdatePolicy $updatePolicy): void
    {
        $this->updatePolicy = $updatePolicy;
        $this->touch();
    }

    public function getLockedBuildId(): ?string
    {
        return $this->lockedBuildId;
    }

    public function setLockedBuildId(?string $lockedBuildId): void
    {
        $this->lockedBuildId = $lockedBuildId;
        $this->touch();
    }

    public function getLockedVersion(): ?string
    {
        return $this->lockedVersion;
    }

    public function setLockedVersion(?string $lockedVersion): void
    {
        $this->lockedVersion = $lockedVersion;
        $this->touch();
    }

    public function getCurrentBuildId(): ?string
    {
        return $this->currentBuildId;
    }

    public function setCurrentBuildId(?string $currentBuildId): void
    {
        $this->currentBuildId = $currentBuildId;
        $this->touch();
    }

    public function getCurrentVersion(): ?string
    {
        return $this->currentVersion;
    }

    public function setCurrentVersion(?string $currentVersion): void
    {
        $this->currentVersion = $currentVersion;
        $this->touch();
    }

    public function getPreviousBuildId(): ?string
    {
        return $this->previousBuildId;
    }

    public function setPreviousBuildId(?string $previousBuildId): void
    {
        $this->previousBuildId = $previousBuildId;
        $this->touch();
    }

    public function getPreviousVersion(): ?string
    {
        return $this->previousVersion;
    }

    public function setPreviousVersion(?string $previousVersion): void
    {
        $this->previousVersion = $previousVersion;
        $this->touch();
    }


    public function getInstalledVersion(): ?string
    {
        return $this->installedVersion ?? $this->currentVersion;
    }

    public function setInstalledVersion(?string $installedVersion): void
    {
        $this->installedVersion = $installedVersion;
        $this->touch();
    }

    public function getInstalledBuildId(): ?string
    {
        return $this->installedBuildId ?? $this->currentBuildId;
    }

    public function setInstalledBuildId(?string $installedBuildId): void
    {
        $this->installedBuildId = $installedBuildId;
        $this->touch();
    }

    public function getInstalledChannel(): ?string
    {
        return $this->installedChannel;
    }

    public function setInstalledChannel(?string $installedChannel): void
    {
        $this->installedChannel = $installedChannel;
        $this->touch();
    }

    public function getInstalledJavaVersion(): ?string
    {
        return $this->installedJavaVersion;
    }

    public function setInstalledJavaVersion(?string $installedJavaVersion): void
    {
        $this->installedJavaVersion = $installedJavaVersion;
        $this->touch();
    }

    public function getInstalledAt(): ?\DateTimeImmutable
    {
        return $this->installedAt;
    }

    public function setInstalledAt(?\DateTimeImmutable $installedAt): void
    {
        $this->installedAt = $installedAt;
        $this->touch();
    }

    public function getLastUpdateQueuedAt(): ?\DateTimeImmutable
    {
        return $this->lastUpdateQueuedAt;
    }

    public function setLastUpdateQueuedAt(?\DateTimeImmutable $lastUpdateQueuedAt): void
    {
        $this->lastUpdateQueuedAt = $lastUpdateQueuedAt;
        $this->touch();
    }

    public function isWatchdogEnabled(): bool
    {
        return $this->watchdogEnabled;
    }

    public function setWatchdogEnabled(bool $watchdogEnabled): void
    {
        $this->watchdogEnabled = $watchdogEnabled;
        $this->touch();
    }

    public function isSharedStorageEnabled(): bool
    {
        return $this->sharedStorageEnabled;
    }

    public function getStorageMode(): GameserverStorageMode
    {
        return $this->storageMode;
    }

    public function setStorageMode(GameserverStorageMode $mode): void
    {
        $this->storageMode = $mode;
        $this->touch();
    }

    public function setSharedStorageEnabled(bool $sharedStorageEnabled): void
    {
        $this->sharedStorageEnabled = $sharedStorageEnabled;
        $this->touch();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @return Collection<int, InstanceSchedule>
     */
    public function getSchedules(): Collection
    {
        return $this->schedules;
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    private function toDiskLimitBytes(int $diskLimit): int
    {
        if ($diskLimit <= 0) {
            return 0;
        }

        return $diskLimit * 1024 * 1024;
    }
}
