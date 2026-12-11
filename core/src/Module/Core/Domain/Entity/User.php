<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Entity;

use App\Module\Core\Application\SecretsCrypto;
use App\Module\Core\Application\SecretsCryptoInterface;
use App\Module\Core\Domain\Entity\Concerns\TestSettableIdTrait;
use App\Module\Core\Domain\Enum\UserType;
use App\Repository\UserRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Doctrine hydrates and proxies this entity; Twig also calls its public accessors.
 *
 * @psalm-api
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'users')]
#[ORM\UniqueConstraint(name: 'uniq_users_email', columns: ['email'])]
#[ORM\Index(name: 'idx_users_email_verification_token', columns: ['email_verification_token_hash'])]
#[ORM\Index(name: 'idx_users_reseller', columns: ['reseller_id'])]
#[ORM\Index(name: 'idx_users_customer_owner', columns: ['customer_owner_id'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    use TestSettableIdTrait;
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $email;

    #[ORM\Column(length: 255)]
    private ?string $passwordHash = null;

    #[ORM\Column(length: 20)]
    private string $type;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $name = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $emailVerifiedAt = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $emailVerificationTokenHash = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $emailVerificationExpiresAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $termsAcceptedAt = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $termsAcceptedIp = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $privacyAcceptedAt = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $privacyAcceptedIp = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $adminSignature = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $adminSshPublicKey = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $adminSshPublicKeyPending = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $adminSshKeyEnabled = false;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'reseller_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?self $resellerOwner = null;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'customer_owner_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?self $customerOwner = null;

    /** @var list<string>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $customerSubaccountPermissions = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $databaseLimit = 0;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $totpSecretEncrypted = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $totpEnabled = false;

    /**
     * @var string[]|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $totpRecoveryCodes = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $memberAccessEnabled = false;

    #[ORM\Column(options: ['default' => false])]
    private bool $customerAccessEnabled = false;
    #[ORM\Column(options: ['default' => 1])]
    private int $credentialsVersion = 1;

    public function __construct(string $email, UserType $type, ?self $customerOwner = null)
    {
        if ($type === UserType::CustomerSubaccount) {
            if ($customerOwner === null || !$customerOwner->isCustomer()) {
                throw new \InvalidArgumentException('A subaccount requires a primary customer.');
            }
        } elseif ($customerOwner !== null) {
            throw new \InvalidArgumentException('Only a subaccount can have a customer owner.');
        }

        $this->email = strtolower($email);
        $this->type = $type->value;
        $this->createdAt = new \DateTimeImmutable();
        $this->customerOwner = $customerOwner;
    }

    public static function createCustomerSubaccount(string $email, self $owner): self
    {
        return new self($email, UserType::CustomerSubaccount, $owner);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): void
    {
        $normalized = strtolower($email);
        if ($normalized === $this->email) {
            return;
        }

        // Keep a pending registration locked while invalidating the old address's link.
        $pending = $this->isEmailVerificationPending();
        $this->email = $normalized;
        $this->emailVerifiedAt = null;
        $this->emailVerificationTokenHash = null;
        $this->emailVerificationExpiresAt = $pending ? ($this->emailVerificationExpiresAt ?? new \DateTimeImmutable()) : null;
    }

    #[\Override]
    public function getUserIdentifier(): string
    {
        if ($this->email === '') {
            throw new \LogicException('A user identifier requires a non-empty email address.');
        }

        return $this->email;
    }

    #[\Override]
    public function getPassword(): string
    {
        if ($this->passwordHash === null) {
            throw new \LogicException('User password has not been initialized.');
        }

        return $this->passwordHash;
    }

    public function setPasswordHash(string $passwordHash): void
    {
        if ($this->passwordHash !== null && $this->passwordHash !== $passwordHash) {
            $this->bumpCredentialsVersion();
        }

        $this->passwordHash = $passwordHash;
    }

    public function getType(): UserType
    {
        return UserType::from($this->type);
    }

    public function setType(UserType $type): void
    {
        if ($this->type === $type->value) {
            return;
        }
        if ($this->isCustomerSubaccount() || $type === UserType::CustomerSubaccount) {
            throw new \InvalidArgumentException('A subaccount cannot change its account type.');
        }

        $this->type = $type->value;
        $this->bumpCredentialsVersion();
    }

    /** @return list<string> */
    #[\Override]
    public function getRoles(): array
    {
        $roles = match ($this->getType()) {
            UserType::Admin => ['ROLE_ADMIN'],
            UserType::Superadmin => ['ROLE_SUPERADMIN', 'ROLE_ADMIN'],
            UserType::AdminStaff => ['ROLE_ADMIN_STAFF'],
            UserType::Reseller => ['ROLE_RESELLER', 'ROLE_USER'],
            UserType::ShopStaff => ['ROLE_SHOP_STAFF'],
            UserType::Customer => ['ROLE_USER'],
            UserType::CustomerSubaccount => $this->isCustomerAccessEnabled() ? ['ROLE_USER', 'ROLE_CUSTOMER_SUBACCOUNT'] : [],
        };

        if ($this->isMemberAccessEnabled() && !$this->isAdmin()) {
            $roles[] = 'ROLE_MEMBER';
        }

        if ($this->customerAccessEnabled && $this->getType() === UserType::Customer) {
            $roles[] = 'ROLE_CUSTOMER';
        }

        return array_values(array_unique($roles));
    }

    public function isMemberAccessEnabled(): bool
    {
        return $this->memberAccessEnabled && !in_array($this->getType(), [UserType::ShopStaff, UserType::AdminStaff, UserType::CustomerSubaccount], true);
    }

    public function setMemberAccessEnabled(bool $memberAccessEnabled): void
    {
        $this->memberAccessEnabled = $memberAccessEnabled;
    }

    public function isCustomerAccessEnabled(): bool
    {
        if ($this->isCustomerSubaccount()) {
            return $this->isCustomerSubaccountEnabled()
                && !$this->isEmailVerificationPending()
                && $this->customerOwner !== null
                && $this->customerOwner->isCustomer()
                && $this->customerOwner->isCustomerAccessEnabled()
                && !$this->customerOwner->isEmailVerificationPending();
        }

        return $this->customerAccessEnabled && !in_array($this->getType(), [UserType::ShopStaff, UserType::AdminStaff], true);
    }

    public function setCustomerAccessEnabled(bool $customerAccessEnabled): void
    {
        if ($this->isCustomerSubaccount()) {
            $this->setCustomerSubaccountEnabled($customerAccessEnabled);

            return;
        }

        $this->customerAccessEnabled = $customerAccessEnabled;
    }

    public function eraseCredentials(): void
    {
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isAdmin(): bool
    {
        return $this->getType()->isAdmin();
    }

    public function isCustomer(): bool
    {
        return $this->getType() === UserType::Customer;
    }

    public function isCustomerSubaccount(): bool
    {
        return $this->getType() === UserType::CustomerSubaccount;
    }

    public function getCustomerOwner(): ?self
    {
        return $this->customerOwner;
    }

    public function getEffectiveCustomer(): self
    {
        return $this->customerOwner ?? $this;
    }

    public function isCustomerSubaccountEnabled(): bool
    {
        return $this->isCustomerSubaccount() && $this->customerAccessEnabled;
    }

    public function setCustomerSubaccountEnabled(bool $enabled): void
    {
        if (!$this->isCustomerSubaccount()) {
            throw new \InvalidArgumentException('Only a subaccount can be enabled as a delegated account.');
        }
        if ($this->customerAccessEnabled !== $enabled) {
            $this->customerAccessEnabled = $enabled;
            $this->bumpCredentialsVersion();
        }
    }

    /** @return list<string> */
    public function getCustomerSubaccountPermissions(): array
    {
        return $this->customerSubaccountPermissions ?? [];
    }

    /** @param list<string> $permissions */
    public function setCustomerSubaccountPermissions(array $permissions): void
    {
        if (!$this->isCustomerSubaccount()) {
            throw new \InvalidArgumentException('Only a subaccount can have delegated customer permissions.');
        }
        $this->customerSubaccountPermissions = $permissions;
    }

    public function hasCustomerSubaccountPermission(string $permission): bool
    {
        return $this->isCustomerSubaccount()
            && in_array($permission, $this->getCustomerSubaccountPermissions(), true);
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): void
    {
        $normalized = $name !== null ? trim($name) : null;
        $this->name = $normalized === '' ? null : $normalized;
    }

    public function getEmailVerifiedAt(): ?\DateTimeImmutable
    {
        return $this->emailVerifiedAt;
    }

    public function isEmailVerificationPending(): bool
    {
        return $this->emailVerifiedAt === null && ($this->emailVerificationTokenHash !== null || $this->emailVerificationExpiresAt !== null);
    }

    public function setEmailVerifiedAt(?\DateTimeImmutable $emailVerifiedAt): void
    {
        $this->emailVerifiedAt = $emailVerifiedAt;
    }

    public function getEmailVerificationTokenHash(): ?string
    {
        return $this->emailVerificationTokenHash;
    }

    public function setEmailVerificationTokenHash(?string $emailVerificationTokenHash): void
    {
        $this->emailVerificationTokenHash = $emailVerificationTokenHash;
    }

    public function getEmailVerificationExpiresAt(): ?\DateTimeImmutable
    {
        return $this->emailVerificationExpiresAt;
    }

    public function setEmailVerificationExpiresAt(?\DateTimeImmutable $emailVerificationExpiresAt): void
    {
        $this->emailVerificationExpiresAt = $emailVerificationExpiresAt;
    }

    public function getTermsAcceptedAt(): ?\DateTimeImmutable
    {
        return $this->termsAcceptedAt;
    }

    public function getTermsAcceptedIp(): ?string
    {
        return $this->termsAcceptedIp;
    }

    public function isTotpEnabled(): bool
    {
        return $this->totpEnabled;
    }

    public function setTotpEnabled(bool $enabled): void
    {
        $this->totpEnabled = $enabled;
    }

    public function getTotpSecret(?SecretsCryptoInterface $crypto = null): ?string
    {
        if ($this->totpSecretEncrypted === null || $this->totpSecretEncrypted === '') {
            return null;
        }

        if ($crypto === null) {
            return null;
        }

        return $crypto->decrypt($this->totpSecretEncrypted);
    }

    public function setTotpSecret(?string $secret, ?SecretsCryptoInterface $crypto = null): void
    {
        if ($secret === null || $secret === '') {
            $this->totpSecretEncrypted = null;
            return;
        }

        if ($crypto === null) {
            throw new \RuntimeException('SecretsCrypto is required to store the TOTP secret.');
        }

        $this->totpSecretEncrypted = $crypto->encrypt($secret);
    }

    /**
     * @return string[]
     */
    public function getTotpRecoveryCodes(): array
    {
        return $this->totpRecoveryCodes ?? [];
    }

    /**
     * @param string[] $codes
     */
    public function setTotpRecoveryCodes(array $codes): void
    {
        $this->totpRecoveryCodes = array_values($codes);
    }

    public function clearTotpRecoveryCodes(): void
    {
        $this->totpRecoveryCodes = [];
    }

    public function getPrivacyAcceptedAt(): ?\DateTimeImmutable
    {
        return $this->privacyAcceptedAt;
    }

    public function getPrivacyAcceptedIp(): ?string
    {
        return $this->privacyAcceptedIp;
    }

    public function recordConsents(string $ipAddress, \DateTimeImmutable $acceptedAt): void
    {
        $this->termsAcceptedAt = $acceptedAt;
        $this->termsAcceptedIp = $ipAddress;
        $this->privacyAcceptedAt = $acceptedAt;
        $this->privacyAcceptedIp = $ipAddress;
    }

    public function getAdminSignature(): ?string
    {
        return $this->adminSignature;
    }

    public function setAdminSignature(?string $adminSignature): void
    {
        $this->adminSignature = $adminSignature === '' ? null : $adminSignature;
    }

    public function getAdminSshPublicKey(): ?string
    {
        return $this->adminSshPublicKey;
    }

    public function setAdminSshPublicKey(?string $adminSshPublicKey): void
    {
        $normalized = $adminSshPublicKey !== null ? trim($adminSshPublicKey) : null;
        $this->adminSshPublicKey = $normalized === '' ? null : $normalized;
    }

    public function getAdminSshPublicKeyPending(): ?string
    {
        return $this->adminSshPublicKeyPending;
    }

    public function setAdminSshPublicKeyPending(?string $adminSshPublicKeyPending): void
    {
        $normalized = $adminSshPublicKeyPending !== null ? trim($adminSshPublicKeyPending) : null;
        $this->adminSshPublicKeyPending = $normalized === '' ? null : $normalized;
    }

    public function isAdminSshKeyEnabled(): bool
    {
        return $this->adminSshKeyEnabled;
    }

    public function setAdminSshKeyEnabled(bool $adminSshKeyEnabled): void
    {
        $this->adminSshKeyEnabled = $adminSshKeyEnabled;
    }

    public function anonymize(string $email, string $passwordHash): void
    {
        $this->email = strtolower($email);
        $this->setPasswordHash($passwordHash);
        $this->setCustomerAccessEnabled(false);
        $this->name = null;
        $this->emailVerifiedAt = null;
        $this->emailVerificationTokenHash = null;
        $this->emailVerificationExpiresAt = null;
        $this->termsAcceptedAt = null;
        $this->termsAcceptedIp = null;
        $this->privacyAcceptedAt = null;
        $this->privacyAcceptedIp = null;
        $this->adminSignature = null;
        $this->adminSshPublicKey = null;
        $this->adminSshPublicKeyPending = null;
        $this->adminSshKeyEnabled = false;
    }

    public function getResellerOwner(): ?self
    {
        return $this->resellerOwner;
    }

    public function setResellerOwner(?self $resellerOwner): void
    {
        $this->resellerOwner = $resellerOwner;
    }

    public function getDatabaseLimit(): int
    {
        return $this->databaseLimit;
    }

    public function setDatabaseLimit(int $databaseLimit): void
    {
        $this->databaseLimit = max(0, $databaseLimit);
    }

    public function isOwnedBy(self $reseller): bool
    {
        return $this->resellerOwner?->getId() === $reseller->getId();
    }
    public function getCredentialsVersion(): int
    {
        return $this->credentialsVersion;
    }

    public function bumpCredentialsVersion(): void
    {
        $this->credentialsVersion++;
    }

}
