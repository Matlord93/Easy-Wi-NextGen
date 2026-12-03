<?php

declare(strict_types=1);

namespace App\Module\Core\Application;

use App\Module\Core\Domain\Entity\NotificationPreference;
use App\Module\Core\Domain\Entity\User;
use App\Repository\NotificationPreferenceRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class NotificationPreferences
{
    public function __construct(
        private NotificationPreferenceRepository $repository,
        private EntityManagerInterface $em,
        private AuditLoggerInterface $audit,
    ) {
    }

    /** @return list<array{category:string,in_app:bool,rental_email:?bool}> */
    public function view(User $recipient): array
    {
        $stored = $this->byCategory($recipient);
        $preferences = [];
        foreach (self::categories($recipient) as $category) {
            $preference = $stored[$category] ?? null;
            $preferences[] = [
                'category' => $category,
                'in_app' => $preference?->isInAppEnabled() ?? true,
                'rental_email' => self::hasRentalEmail($recipient, $category) ? ($preference?->isEmailEnabled() ?? true) : null,
            ];
        }

        return $preferences;
    }

    /** @param array<array-key,mixed> $enabledInApp */
    public function save(User $recipient, array $enabledInApp, bool $rentalEmail): void
    {
        $this->em->wrapInTransaction(function () use ($recipient, $enabledInApp, $rentalEmail): void {
            $this->em->lock($recipient, LockMode::PESSIMISTIC_WRITE);
            $stored = $this->byCategory($recipient);
            $changes = [];
            foreach (self::categories($recipient) as $category) {
                $hasRentalEmail = self::hasRentalEmail($recipient, $category);
                $preference = $stored[$category] ?? null;
                $currentInApp = $preference?->isInAppEnabled() ?? true;
                $currentEmail = $preference?->isEmailEnabled() ?? $hasRentalEmail;
                $inApp = in_array($category, $enabledInApp, true);
                $email = $hasRentalEmail ? $rentalEmail : $currentEmail;
                if ($currentInApp === $inApp && $currentEmail === $email) {
                    continue;
                }

                $preference ??= new NotificationPreference($recipient, $category);
                $preference->update($inApp, $email, $preference->isWebhookEnabled());
                $this->em->persist($preference);
                $changes[$category] = ['in_app' => $inApp, 'email' => $email];
            }
            if ($changes !== []) {
                $this->audit->log($recipient, 'notification.preferences_updated', ['categories' => $changes]);
            }
        });
    }

    /** @return array<string,NotificationPreference> */
    private function byCategory(User $recipient): array
    {
        $preferences = [];
        foreach ($this->repository->findBy(['recipient' => $recipient]) as $preference) {
            $preferences[$preference->getCategory()] = $preference;
        }

        return $preferences;
    }

    /** @return list<string> */
    private static function categories(User $recipient): array
    {
        return $recipient->isAdmin() ? ['billing', 'tickets', 'infrastructure', 'jobs'] : ['billing', 'tickets', 'infrastructure'];
    }

    private static function hasRentalEmail(User $recipient, string $category): bool
    {
        return $recipient->isCustomer() && $category === 'billing';
    }
}
