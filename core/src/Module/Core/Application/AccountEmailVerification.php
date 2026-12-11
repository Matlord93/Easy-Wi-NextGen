<?php

declare(strict_types=1);

namespace App\Module\Core\Application;

use App\Module\Core\Domain\Entity\User;
use App\Repository\CustomerProfileRepository;

final readonly class AccountEmailVerification
{
    public function __construct(
        private AppSettingsServiceInterface $settings,
        private CustomerProfileRepository $profiles,
    ) {
    }

    public function requiresVerificationForRegistration(): bool
    {
        return ($this->settings->getSettings()[AppSettingsService::KEY_REGISTRATION_EMAIL_VERIFICATION_REQUIRED] ?? true) === true;
    }

    public function allowsManualConfirmation(): bool
    {
        return ($this->settings->getSettings()[AppSettingsService::KEY_ADMIN_MANUAL_EMAIL_CONFIRMATION_ENABLED] ?? true) === true;
    }

    public function confirm(User $user): bool
    {
        if ($user->getEmailVerifiedAt() !== null) {
            return false;
        }

        $pendingRegistration = $user->isCustomer() && $user->isEmailVerificationPending();
        $user->setEmailVerifiedAt(new \DateTimeImmutable());
        $user->setEmailVerificationTokenHash(null);
        $user->setEmailVerificationExpiresAt(null);

        if ($pendingRegistration) {
            $this->enableRegisteredAccount($user);
        }

        return true;
    }

    public function enableRegisteredAccount(User $user): void
    {
        $user->setMemberAccessEnabled(true);
        if (CustomerBillingDetails::complete($this->profiles->findOneByCustomer($user))) {
            $user->setCustomerAccessEnabled(true);
        }
    }
}
