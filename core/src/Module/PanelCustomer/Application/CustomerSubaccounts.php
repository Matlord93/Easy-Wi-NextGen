<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\Application;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Domain\Entity\User;
use App\Repository\UserRepository;
use App\Repository\UserSessionRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class CustomerSubaccounts
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserRepository $users,
        private UserSessionRepository $sessions,
        private UserPasswordHasherInterface $passwordHasher,
        private AuditLoggerInterface $auditLogger,
    ) {
    }

    /** @return list<User> */
    public function list(User $owner): array
    {
        $this->assertOwner($owner);

        return $this->users->findCustomerSubaccounts($owner);
    }

    /** @param array<array-key, mixed> $permissions */
    public function create(User $owner, string $email, ?string $name, #[\SensitiveParameter] string $password, array $permissions): User
    {
        $this->assertOwner($owner);
        $email = strtolower(trim($email));
        if (strlen($email) > 180 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('subaccounts_error_email');
        }
        if ($name !== null && (!mb_check_encoding($name, 'UTF-8') || mb_strlen(trim($name)) > 120)) {
            throw new \InvalidArgumentException('subaccounts_error_name');
        }
        $this->validatePassword($password);
        $permissions = $this->validatePermissions($permissions);
        if ($this->users->findOneByEmail($email) !== null) {
            throw new \InvalidArgumentException('subaccounts_error_email_exists');
        }

        $subaccount = User::createCustomerSubaccount($email, $owner);
        $subaccount->setName($name);
        $subaccount->setPasswordHash($this->passwordHasher->hashPassword($subaccount, $password));
        $subaccount->setCustomerSubaccountPermissions($permissions);
        $subaccount->setCustomerSubaccountEnabled(true);

        try {
            return $this->entityManager->getConnection()->transactional(function () use ($owner, $subaccount, $permissions): User {
                $this->lockOwner($owner);
                $this->entityManager->persist($subaccount);
                $this->entityManager->flush();
                $this->auditLogger->log($owner, 'customer.subaccount.created', [
                    'subaccount_id' => $subaccount->getId(),
                    'permissions' => $permissions,
                ]);
                $this->entityManager->flush();

                return $subaccount;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw new \InvalidArgumentException('subaccounts_error_email_exists', previous: $exception);
        }
    }

    /** @param array<array-key, mixed> $permissions */
    public function update(User $owner, int $id, array $permissions, bool $enabled): void
    {
        $this->assertOwner($owner);
        $permissions = $this->validatePermissions($permissions);

        $this->entityManager->getConnection()->transactional(function () use ($owner, $id, $permissions, $enabled): void {
            $subaccount = $this->lockSubaccount($owner, $id);
            $subaccount->setCustomerSubaccountPermissions($permissions);
            $subaccount->setCustomerSubaccountEnabled($enabled);
            $revokedSessions = $enabled ? 0 : $this->sessions->deleteByUser($subaccount);
            $this->auditLogger->log($owner, 'customer.subaccount.updated', [
                'subaccount_id' => $id,
                'permissions' => $permissions,
                'enabled' => $enabled,
                'revoked_sessions' => $revokedSessions,
            ]);
            $this->entityManager->flush();
        });
    }

    public function resetPassword(User $owner, int $id, #[\SensitiveParameter] string $password): void
    {
        $this->assertOwner($owner);
        $this->validatePassword($password);

        $this->entityManager->getConnection()->transactional(function () use ($owner, $id, $password): void {
            $subaccount = $this->lockSubaccount($owner, $id);
            $version = $subaccount->getCredentialsVersion();
            $subaccount->setPasswordHash($this->passwordHasher->hashPassword($subaccount, $password));
            if ($subaccount->getCredentialsVersion() === $version) {
                $subaccount->bumpCredentialsVersion();
            }
            $revokedSessions = $this->sessions->deleteByUser($subaccount);
            $this->auditLogger->log($owner, 'customer.subaccount.password_reset', [
                'subaccount_id' => $id,
                'revoked_sessions' => $revokedSessions,
            ]);
            $this->entityManager->flush();
        });
    }

    private function assertOwner(User $owner): void
    {
        if (!$owner->isCustomer() || !$owner->isCustomerAccessEnabled() || $owner->isEmailVerificationPending() || $owner->getId() === null) {
            throw new AccessDeniedHttpException('Active customer account required.');
        }
    }

    private function lockOwner(User $owner): void
    {
        $this->assertOwner($owner);
        $this->entityManager->refresh($owner, LockMode::PESSIMISTIC_WRITE);
        $this->assertOwner($owner);
    }

    private function lockSubaccount(User $owner, int $id): User
    {
        $this->lockOwner($owner);
        $subaccount = $this->users->findCustomerSubaccount($owner, $id);
        if ($subaccount === null) {
            throw new NotFoundHttpException('Subaccount not found.');
        }
        $this->entityManager->refresh($subaccount, LockMode::PESSIMISTIC_WRITE);

        return $subaccount;
    }

    private function validatePassword(#[\SensitiveParameter] string $password): void
    {
        if (strlen($password) > 72 || str_contains($password, "\0") || mb_strlen($password) < 8) {
            throw new \InvalidArgumentException('subaccounts_error_password');
        }
    }

    /**
     * @param array<array-key, mixed> $permissions
     * @return list<string>
     */
    private function validatePermissions(array $permissions): array
    {
        $validated = [];
        foreach ($permissions as $permission) {
            if (!is_string($permission) || CustomerSubaccountPermission::tryFrom($permission) === null) {
                throw new \InvalidArgumentException('subaccounts_error_permission');
            }
            $validated[$permission] = $permission;
        }
        $validated = array_values($validated);
        sort($validated);

        return $validated;
    }
}
