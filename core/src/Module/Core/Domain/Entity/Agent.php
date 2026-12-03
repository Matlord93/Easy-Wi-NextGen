<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Entity;

use App\Module\Core\Application\SecretsCryptoInterface;
use App\Module\Core\Domain\ValueObject\SshHostFingerprint;
use App\Repository\AgentRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Doctrine hydrates and proxies this entity; Twig also calls its public accessors.
 *
 * @psalm-api
 */
#[ORM\Entity(repositoryClass: AgentRepository::class)]
#[ORM\Table(name: 'agents')]
class Agent
{
    public const string STATUS_REGISTERED = 'registered';
    public const string STATUS_ACTIVE = 'active';
    public const string STATUS_OFFLINE = 'offline';
    public const string STATUS_DECOMMISSIONED = 'decommissioned';
    public const int ACTIVE_HEARTBEAT_TIMEOUT_SECONDS = 180;

    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private string $id;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $name = null;

    /** @var array{key_id: string, nonce: string, ciphertext: string} */
    #[ORM\Column(type: 'json')]
    private array $secretPayload;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastHeartbeatAt = null;

    #[ORM\Column(name: 'last_seen_at', nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $lastHeartbeatIp = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $lastHeartbeatIpv6 = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $lastHeartbeatVersion = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $lastHeartbeatStats = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $metadata = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $serviceBaseUrl = null;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $sftpHostFingerprint = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $serviceApiTokenEncrypted = null;

    #[ORM\Column]
    private int $diskScanIntervalSeconds = 180;

    #[ORM\Column]
    private int $diskWarningPercent = 85;

    #[ORM\Column]
    private int $diskHardBlockPercent = 120;

    #[ORM\Column]
    private int $nodeDiskProtectionThresholdPercent = 5;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $nodeDiskProtectionOverrideUntil = null;

    /** @var string[] */
    #[ORM\Column(type: 'json')]
    private array $roles = [];

    #[ORM\Column(length: 20)]
    private string $status = self::STATUS_REGISTERED;

    #[ORM\Column]
    private int $jobConcurrency = 50;

    /**
     * @param array{key_id: string, nonce: string, ciphertext: string} $secretPayload
     */
    public function __construct(string $id, array $secretPayload, ?string $name = null)
    {
        $this->id = $id;
        $this->secretPayload = $secretPayload;
        $this->name = $name;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * @return array{key_id: string, nonce: string, ciphertext: string}
     */
    public function getSecretPayload(): array
    {
        return $this->secretPayload;
    }

    /**
     * @param array{key_id: string, nonce: string, ciphertext: string} $payload
     */
    public function setSecretPayload(array $payload): void
    {
        $this->secretPayload = $payload;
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

    public function getLastHeartbeatAt(): ?\DateTimeImmutable
    {
        return $this->lastHeartbeatAt;
    }

    public function getLastSeenAt(): ?\DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function getLastHeartbeatIp(): ?string
    {
        return $this->lastHeartbeatIp;
    }

    public function getLastHeartbeatIpv6(): ?string
    {
        return $this->lastHeartbeatIpv6;
    }

    public function getLastHeartbeatVersion(): ?string
    {
        return $this->lastHeartbeatVersion;
    }

    public function getLastHeartbeatStats(): ?array
    {
        return $this->lastHeartbeatStats;
    }

    public function getMetadata(): ?array
    {
        return $this->metadata;
    }

    public function getSftpHostFingerprint(): ?string
    {
        return $this->sftpHostFingerprint;
    }

    public function setSftpHostFingerprint(?string $fingerprint): void
    {
        $this->sftpHostFingerprint = $fingerprint === null || trim($fingerprint) === '' ? null : SshHostFingerprint::normalize($fingerprint);
        $this->touch();
    }

    public function getServiceBaseUrl(): string
    {
        return $this->serviceBaseUrl ?? '';
    }

    public function setServiceBaseUrl(?string $serviceBaseUrl): void
    {
        if ($serviceBaseUrl === null || trim($serviceBaseUrl) === '') {
            $this->serviceBaseUrl = null;
        } else {
            $this->serviceBaseUrl = rtrim(trim($serviceBaseUrl), '/');
        }
        $this->touch();
    }

    public function getServiceApiTokenEncrypted(): string
    {
        return $this->serviceApiTokenEncrypted ?? '';
    }

    public function getServiceApiToken(SecretsCryptoInterface $crypto): string
    {
        if ($this->serviceApiTokenEncrypted === null || $this->serviceApiTokenEncrypted === '') {
            return '';
        }

        return $crypto->decrypt($this->serviceApiTokenEncrypted);
    }

    public function setServiceApiToken(string $token, SecretsCryptoInterface $crypto): void
    {
        $this->serviceApiTokenEncrypted = $crypto->encrypt($token);
        $this->touch();
    }

    public function clearServiceApiToken(): void
    {
        $this->serviceApiTokenEncrypted = null;
        $this->touch();
    }

    public function getAgentBaseUrl(): string
    {
        return $this->getServiceBaseUrl();
    }

    public function setAgentBaseUrl(?string $agentBaseUrl): void
    {
        $this->setServiceBaseUrl($agentBaseUrl);
    }

    public function getAgentApiTokenEncrypted(): string
    {
        return $this->getServiceApiTokenEncrypted();
    }

    public function getAgentApiToken(SecretsCryptoInterface $crypto): string
    {
        return $this->getServiceApiToken($crypto);
    }

    public function setAgentApiToken(string $token, SecretsCryptoInterface $crypto): void
    {
        $this->setServiceApiToken($token, $crypto);
    }

    public function clearAgentApiToken(): void
    {
        $this->clearServiceApiToken();
    }

    public function setMetadata(?array $metadata): void
    {
        $this->metadata = $metadata === [] ? null : $metadata;
        $this->touch();
    }

    public function getDiskScanIntervalSeconds(): int
    {
        return $this->diskScanIntervalSeconds;
    }

    public function setDiskScanIntervalSeconds(int $diskScanIntervalSeconds): void
    {
        $this->diskScanIntervalSeconds = max(30, $diskScanIntervalSeconds);
        $this->touch();
    }

    public function getDiskWarningPercent(): int
    {
        return $this->diskWarningPercent;
    }

    public function setDiskWarningPercent(int $diskWarningPercent): void
    {
        $this->diskWarningPercent = max(1, $diskWarningPercent);
        $this->touch();
    }

    public function getDiskHardBlockPercent(): int
    {
        return $this->diskHardBlockPercent;
    }

    public function setDiskHardBlockPercent(int $diskHardBlockPercent): void
    {
        $this->diskHardBlockPercent = max(100, $diskHardBlockPercent);
        $this->touch();
    }

    public function getNodeDiskProtectionThresholdPercent(): int
    {
        return $this->nodeDiskProtectionThresholdPercent;
    }

    public function setNodeDiskProtectionThresholdPercent(int $nodeDiskProtectionThresholdPercent): void
    {
        $this->nodeDiskProtectionThresholdPercent = max(1, $nodeDiskProtectionThresholdPercent);
        $this->touch();
    }

    public function getNodeDiskProtectionOverrideUntil(): ?\DateTimeImmutable
    {
        return $this->nodeDiskProtectionOverrideUntil;
    }

    public function setNodeDiskProtectionOverrideUntil(?\DateTimeImmutable $nodeDiskProtectionOverrideUntil): void
    {
        $this->nodeDiskProtectionOverrideUntil = $nodeDiskProtectionOverrideUntil;
        $this->touch();
    }

    /**
     * @return string[]
     */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function hasKvmRole(): bool
    {
        return array_any($this->roles, static fn (string $role): bool => 0 === strcasecmp($role, 'KVM'));
    }

    /**
     * @param string[] $roles
     */
    public function setRoles(array $roles): void
    {
        $this->roles = $this->normalizeRoles($roles);
        $this->touch();
    }

    /**
     * @param array<array-key, mixed> $roles
     * @return list<string>
     */
    private function normalizeRoles(array $roles): array
    {
        return array_values(array_unique(array_filter(array_map(static function (string $role): ?string {
            $value = trim($role);
            return $value !== '' ? $value : null;
        }, array_filter($roles, 'is_string')))));
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status !== '' ? $status : self::STATUS_OFFLINE;
        $this->touch();
    }

    public function getJobConcurrency(): int
    {
        return $this->jobConcurrency;
    }

    public function setJobConcurrency(int $jobConcurrency): void
    {
        $this->jobConcurrency = max(1, $jobConcurrency);
        $this->touch();
    }

    /**
     * @param string[] $roles
     */
    public function recordHeartbeat(array $stats, string $version, ?string $ip, array $roles = [], ?array $metadata = null, ?string $status = null): void
    {
        if ($this->status === self::STATUS_DECOMMISSIONED) {
            return;
        }

        $seenAt = new \DateTimeImmutable();
        $this->lastHeartbeatAt = $seenAt;
        $this->lastSeenAt = $seenAt;
        $this->lastHeartbeatStats = $stats;
        $resolvedVersion = $version;
        if ($resolvedVersion === '') {
            $statsVersion = \App\Infrastructure\Config\JsonMap::strings($stats)['version'] ?? null;
            if (is_string($statsVersion)) {
                $resolvedVersion = $statsVersion;
            }
        }
        if ($resolvedVersion !== '') {
            $this->lastHeartbeatVersion = $resolvedVersion;
        }
        $this->lastHeartbeatIp = $ip;

        // Heartbeat roles describe what the agent currently reports from its
        // local configuration. They must not overwrite panel-managed role
        // assignments; otherwise service-specific roles such as TS3 can appear
        // automatically after agent-side jobs or stale /etc/easywi/roles.d files.

        if ($metadata !== null) {
            if ($roles !== [] || isset($this->metadata['reported_roles'])) {
                $metadata['reported_roles'] = $this->normalizeRoles($roles);
            }
            // Heartbeats report capabilities; they must not erase panel settings
            // or replace disk measurements accepted through the job-result API.
            $retainedMetadata = $this->metadata ?? [];
            foreach (['ts6_supported', 'kvm_managed', 'platform_family', 'minecraft_managed_install', 'instance_runtime_limits', 'gameserver_runtime_status', 'gameserver_game_switch',
                'gameserver_query_satisfactory', 'gameserver_depot_cache', 'gameserver_depot_source1', 'gameserver_depot_native', 'gameserver_depot_native_apps', 'gameserver_depot_reflink_dirs',
                'gameserver_depot_non_reflink_dirs', 'gameserver_depot_registered_dirs', 'gameserver_official_archive_install',
                'gameserver_storage_diagnostics', 'gameserver_storage_diagnostics_dirs', 'os',
                'bind_ip_addresses', 'php_versions', 'hostname', 'os_release', 'agent_service_port',
                'agent_service_scheme', 'capabilities', 'ipv6_address', 'ipv6_addresses'] as $reportedKey) {
                // Native capability snapshots still replace their old values, including omissions.
                unset($retainedMetadata[$reportedKey]);
            }
            foreach (['disk_stat', 'disk_protection', 'core_access_mode', 'instance_base_dirs',
                'mail_host', 'mail_imap_host', 'mail_smtp_host', 'mail_imap_port', 'mail_smtp_port',
                'mail_imap_encryption', 'mail_smtp_encryption'] as $managedKey) {
                unset($metadata[$managedKey]);
            }
            $this->setMetadata(array_replace($retainedMetadata, $metadata));

            // Extract IPv6 from agent-reported metadata
            if (isset($metadata['ipv6_address']) && is_string($metadata['ipv6_address'])) {
                $ipv6 = trim($metadata['ipv6_address']);
                $this->lastHeartbeatIpv6 = $ipv6 !== '' ? $ipv6 : null;
            }
        } elseif (isset($this->metadata['instance_runtime_limits']) || isset($this->metadata['gameserver_runtime_status'])
            || isset($this->metadata['gameserver_game_switch']) || isset($this->metadata['gameserver_query_satisfactory']) || isset($this->metadata['gameserver_depot_cache'])
            || isset($this->metadata['gameserver_depot_source1']) || isset($this->metadata['gameserver_depot_native'])
            || isset($this->metadata['gameserver_depot_native_apps']) || isset($this->metadata['gameserver_depot_reflink_dirs'])
            || isset($this->metadata['gameserver_depot_non_reflink_dirs']) || isset($this->metadata['gameserver_depot_registered_dirs'])
            || isset($this->metadata['gameserver_official_archive_install'])
            || isset($this->metadata['gameserver_storage_diagnostics']) || isset($this->metadata['gameserver_storage_diagnostics_dirs'])) {
            // An older agent may omit metadata altogether. Do not retain support
            // for newer runtime operations after a downgrade.
            $retainedMetadata = $this->metadata ?? [];
            unset($retainedMetadata['instance_runtime_limits'], $retainedMetadata['gameserver_runtime_status'], $retainedMetadata['gameserver_game_switch'], $retainedMetadata['gameserver_query_satisfactory'],
                $retainedMetadata['gameserver_depot_cache'], $retainedMetadata['gameserver_depot_source1'], $retainedMetadata['gameserver_depot_native'],
                $retainedMetadata['gameserver_depot_native_apps'], $retainedMetadata['gameserver_depot_reflink_dirs'], $retainedMetadata['gameserver_depot_non_reflink_dirs'], $retainedMetadata['gameserver_depot_registered_dirs'],
                $retainedMetadata['gameserver_official_archive_install'], $retainedMetadata['gameserver_storage_diagnostics'], $retainedMetadata['gameserver_storage_diagnostics_dirs']);
            $this->setMetadata($retainedMetadata);
        }

        $this->setStatus($status ?? self::STATUS_ACTIVE);
        $this->touch();
    }

    public function markDecommissioned(): void
    {
        $this->setStatus(self::STATUS_DECOMMISSIONED);
    }

    public function markRegistered(): void
    {
        $this->setStatus(self::STATUS_REGISTERED);
    }

    public function isActive(): bool
    {
        return $this->resolveLifecycleStatus() === self::STATUS_ACTIVE;
    }

    public function resolveLifecycleStatus(?\DateTimeImmutable $now = null): string
    {
        if ($this->status === self::STATUS_DECOMMISSIONED) {
            return self::STATUS_DECOMMISSIONED;
        }

        if ($this->status === self::STATUS_REGISTERED) {
            return self::STATUS_REGISTERED;
        }

        $heartbeatAt = $this->lastHeartbeatAt;
        if ($heartbeatAt === null) {
            return self::STATUS_OFFLINE;
        }

        $now = $now ?? new \DateTimeImmutable();
        $secondsSinceHeartbeat = $now->getTimestamp() - $heartbeatAt->getTimestamp();
        if ($secondsSinceHeartbeat <= self::ACTIVE_HEARTBEAT_TIMEOUT_SECONDS) {
            return self::STATUS_ACTIVE;
        }

        return self::STATUS_OFFLINE;
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

}
