<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Infrastructure\Http\RequestActor;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\AccountEmailVerification;
use App\Module\Core\Application\Shop\ShopStaffAccess;
use App\Module\Core\Domain\Entity\InvoicePreferences;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\UserSession;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\PanelAdmin\Application\AdminPermissionGroups;
use App\Module\PanelAdmin\Application\AdminSshKeyService;
use App\Repository\InvoicePreferencesRepository;
use App\Repository\UserRepositoryInterface;
use App\Security\PortalAccessResponse;
use App\Security\SessionAuthenticator;
use App\Security\SessionTokenGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\LockMode;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/admin/users')]
final class AdminUserManagementController
{
    private const LOCALE_OPTIONS = [
        'de_DE' => 'Deutsch (DE)',
        'en_GB' => 'English (UK)',
        'en_US' => 'English (US)',
    ];

    private const PORTAL_LANGUAGE_OPTIONS = [
        'de' => 'Deutsch',
        'en' => 'English',
    ];

    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly InvoicePreferencesRepository $invoicePreferencesRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly SessionTokenGenerator $tokenGenerator,
        private readonly AdminSshKeyService $sshKeyService,
        private readonly ShopStaffAccess $shopStaffAccess,
        private readonly AdminPermissionGroups $adminGroups,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly PortalAccessResponse $responses,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
        private readonly AccountEmailVerification $emailVerification,
    ) {
    }

    #[Route(path: '', name: 'admin_users', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = $this->requireAdmin($request);
        if ($actor === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        return new Response($this->renderIndex($request));
    }

    #[Route(path: '', name: 'admin_users_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $actor = $this->requireSuperadmin($request);
        if ($actor === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        if (($expired = $this->expiredForm($request, 'admin-user-create')) !== null) {
            return $expired;
        }

        $email = trim((string) $request->request->get('email', ''));
        $password = (string) $request->request->get('password', '');
        $passwordConfirm = (string) $request->request->get('password_confirm', '');
        $typeValue = (string) $request->request->get('type', UserType::Customer->value);
        $databaseLimitValue = (string) $request->request->get('database_limit', '0');
        $memberAccessEnabled = $request->request->get('member_access_enabled') === '1';
        $customerAccessEnabled = $request->request->get('customer_access_enabled') === '1';

        $errors = $this->validateUserPayload($email, $password, $passwordConfirm, $typeValue, null, true);
        if (!is_numeric($databaseLimitValue) || (int) $databaseLimitValue < 0) {
            $errors[] = 'Database limit must be zero or higher.';
        }
        if ($errors !== []) {
            return new Response($this->renderIndex($request, $errors, [
                'createForm' => [
                    'email' => $email,
                    'type' => $typeValue,
                    'database_limit' => $databaseLimitValue,
                    'member_access_enabled' => $memberAccessEnabled,
                    'customer_access_enabled' => $customerAccessEnabled,
                ],
            ]), Response::HTTP_BAD_REQUEST);
        }

        $type = UserType::tryFrom($typeValue) ?? UserType::Customer;
        $user = new User($email, $type);
        if ($type === UserType::Customer) {
            $user->setDatabaseLimit((int) $databaseLimitValue);
        }
        $user->setPasswordHash($this->passwordHasher->hashPassword($user, $password));
        $staff = $type === UserType::ShopStaff || $type === UserType::AdminStaff;
        $user->setMemberAccessEnabled(!$staff && $memberAccessEnabled);
        $user->setCustomerAccessEnabled(!$staff && $customerAccessEnabled);

        $this->entityManager->wrapInTransaction(function () use ($actor, $type, $user): void {
            $this->entityManager->persist($user);
            if ($type === UserType::Customer || $type === UserType::Reseller) {
                $preferences = new InvoicePreferences($user, 'de_DE', true, true, 'manual', 'de');
                $this->entityManager->persist($preferences);
            }
            $this->entityManager->flush();

            $this->auditLogger->log($actor, 'admin.user.created', [
                'user_id' => $user->getId(),
                'email' => $user->getEmail(),
                'type' => $type->value,
                'member_access_enabled' => $user->isMemberAccessEnabled(),
                'customer_access_enabled' => $user->isCustomerAccessEnabled(),
            ]);
        });

        return new RedirectResponse('/admin/users?created=' . EntityIdentifier::require($user->getId()));
    }

    #[Route(path: '/{id}/details', name: 'admin_users_update', methods: ['POST'])]
    public function update(Request $request, int $id): Response
    {
        $actor = $this->requireSuperadmin($request);
        if ($actor === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        if (($expired = $this->expiredForm($request, 'admin-user-details-'.$id)) !== null) {
            return $expired;
        }

        return $this->entityManager->getConnection()->transactional(
            fn (): Response => $this->updateUserDetails($request, $actor, $id),
        );
    }

    private function updateUserDetails(Request $request, User $actor, int $id): Response
    {
        $user = $this->entityManager->find(User::class, $id, LockMode::PESSIMISTIC_WRITE);
        if ($user === null) {
            return new Response('User not found.', Response::HTTP_NOT_FOUND);
        }
        $this->entityManager->refresh($user);
        if ($actor->getType() !== UserType::Superadmin || $user->isCustomerSubaccount()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $email = trim((string) $request->request->get('email', ''));
        $password = (string) $request->request->get('password', '');
        $passwordConfirm = (string) $request->request->get('password_confirm', '');
        $typeValue = (string) $request->request->get('type', $user->getType()->value);
        $databaseLimitValue = (string) $request->request->get('database_limit', (string) $user->getDatabaseLimit());
        $memberAccessEnabled = $request->request->get('member_access_enabled') === '1';
        $customerAccessEnabled = $request->request->get('customer_access_enabled') === '1';

        $errors = $this->validateUserPayload($email, $password, $passwordConfirm, $typeValue, $user, false);
        if (!is_numeric($databaseLimitValue) || (int) $databaseLimitValue < 0) {
            $errors[] = 'Database limit must be zero or higher.';
        }
        if ($errors !== []) {
            return new Response($this->renderIndex($request, $errors), Response::HTTP_BAD_REQUEST);
        }

        if ($email !== '') {
            $user->setEmail($email);
        }
        $newType = UserType::tryFrom($typeValue) ?? UserType::Customer;
        if ($user->getType() !== $newType && ($user->getType() === UserType::ShopStaff || $newType === UserType::ShopStaff)) {
            $this->shopStaffAccess->clearPermissions($user);
        }
        if ($user->getType() !== $newType && ($user->getType() === UserType::AdminStaff || $newType === UserType::AdminStaff)) {
            $this->adminGroups->clearAssignments($user);
        }
        $user->setType($newType);
        if ($newType === UserType::Customer) {
            $user->setDatabaseLimit((int) $databaseLimitValue);
        }
        if ($password !== '') {
            $user->setPasswordHash($this->passwordHasher->hashPassword($user, $password));
        }

        $staff = $newType === UserType::ShopStaff || $newType === UserType::AdminStaff;
        $user->setMemberAccessEnabled(!$staff && $memberAccessEnabled);
        $user->setCustomerAccessEnabled(!$staff && $customerAccessEnabled);
        if ($newType === UserType::Superadmin) {
            $user->setAdminSshKeyEnabled(true);
        }
        if (!$newType->isAdmin()) {
            $user->setAdminSshPublicKey(null);
            $user->setAdminSshPublicKeyPending(null);
            $user->setAdminSshKeyEnabled(false);
        }

        $this->auditLogger->log($actor, 'admin.user.updated', [
            'user_id' => $user->getId(),
            'email' => $user->getEmail(),
            'type' => $user->getType()->value,
            'password_updated' => $password !== '',
            'member_access_enabled' => $user->isMemberAccessEnabled(),
            'customer_access_enabled' => $user->isCustomerAccessEnabled(),
        ]);

        $this->entityManager->flush();

        return new RedirectResponse('/admin/users?updated=' . EntityIdentifier::require($user->getId()));
    }

    #[Route(path: '/{id}/email/confirm', name: 'admin_users_email_confirm', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function confirmEmail(Request $request, int $id): Response
    {
        $actor = $this->requireSuperadmin($request);
        if ($actor === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        if (!$this->emailVerification->allowsManualConfirmation()) {
            return new Response($this->translator->trans('manual_disabled', domain: 'admin_user_email'), Response::HTTP_FORBIDDEN);
        }

        return $this->entityManager->getConnection()->transactional(function () use ($request, $actor, $id): Response {
            $user = $this->entityManager->find(User::class, $id, LockMode::PESSIMISTIC_WRITE);
            if ($user === null) {
                return new Response($this->translator->trans('user_not_found', domain: 'admin_user_email'), Response::HTTP_NOT_FOUND);
            }
            $this->entityManager->refresh($user);
            if ($actor->getType() !== UserType::Superadmin) {
                return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
            }

            // Bind the form to both its owner and the address that was displayed.
            if (($expired = $this->expiredForm($request, $this->emailConfirmationTokenId($user))) !== null) {
                return $expired;
            }
            if ($this->emailVerification->confirm($user)) {
                $this->auditLogger->log($actor, 'admin.user.email_confirmed', [
                    'user_id' => $user->getId(),
                    'type' => $user->getType()->value,
                    'confirmation_method' => 'administrator',
                ]);
                $this->entityManager->flush();
            }

            return new RedirectResponse('/admin/users?email_confirmed='.$id);
        });
    }

    private function emailConfirmationTokenId(User $user): string
    {
        return 'admin-user-email-confirm-'.EntityIdentifier::require($user->getId()).'-'.hash('sha256', $user->getEmail());
    }

    #[Route(path: '/{id}/ssh-key/approve', name: 'admin_user_ssh_key_approve', methods: ['POST'])]
    public function approveSshKey(Request $request, int $id): Response
    {
        $actor = $this->requireSuperadmin($request);
        if ($actor === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        if (($expired = $this->expiredForm($request, 'admin-user-ssh-approve-'.$id)) !== null) {
            return $expired;
        }

        $user = $this->userRepository->find($id);
        if ($user === null || !$user->getType()->isAdmin()) {
            return new Response('User not found.', Response::HTTP_NOT_FOUND);
        }

        $pendingKey = $user->getAdminSshPublicKeyPending();
        if ($pendingKey === null) {
            return new RedirectResponse('/admin/users');
        }

        if ($user->getAdminSshPublicKey() !== null) {
            $user->setAdminSshPublicKeyPending(null);
            $this->entityManager->flush();

            return new RedirectResponse('/admin/users?updated=' . EntityIdentifier::require($user->getId()));
        }

        if (!$this->isValidSshPublicKey($pendingKey)) {
            return new RedirectResponse('/admin/users?updated=' . EntityIdentifier::require($user->getId()));
        }

        try {
            if (!$this->sshKeyService->storeKey($user, $pendingKey)) {
                return new Response('Unable to queue SSH key on the agent.', Response::HTTP_BAD_REQUEST);
            }
        } catch (\Throwable) {
            return new Response('Unable to queue SSH key on the agent.', Response::HTTP_BAD_REQUEST);
        }

        $this->auditLogger->log($actor, 'admin.user.ssh_key_approved', [
            'user_id' => $user->getId(),
        ]);

        $this->entityManager->flush();

        return new RedirectResponse('/admin/users?updated=' . EntityIdentifier::require($user->getId()));
    }

    #[Route(path: '/{id}/ssh-key/reject', name: 'admin_user_ssh_key_reject', methods: ['POST'])]
    public function rejectSshKey(Request $request, int $id): Response
    {
        $actor = $this->requireSuperadmin($request);
        if ($actor === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        if (($expired = $this->expiredForm($request, 'admin-user-ssh-reject-'.$id)) !== null) {
            return $expired;
        }

        $user = $this->userRepository->find($id);
        if ($user === null || !$user->getType()->isAdmin()) {
            return new Response('User not found.', Response::HTTP_NOT_FOUND);
        }

        if ($user->getAdminSshPublicKeyPending() === null) {
            return new RedirectResponse('/admin/users');
        }

        $user->setAdminSshPublicKeyPending(null);

        $this->auditLogger->log($actor, 'admin.user.ssh_key_rejected', [
            'user_id' => $user->getId(),
        ]);

        $this->entityManager->flush();

        return new RedirectResponse('/admin/users?updated=' . EntityIdentifier::require($user->getId()));
    }

    #[Route(path: '/{id}/ssh-access', name: 'admin_user_ssh_access_update', methods: ['POST'])]
    public function updateSshAccess(Request $request, int $id): Response
    {
        $actor = $this->requireSuperadmin($request);
        if ($actor === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        if (($expired = $this->expiredForm($request, 'admin-user-ssh-access-'.$id)) !== null) {
            return $expired;
        }

        $user = $this->userRepository->find($id);
        if ($user === null || !$user->getType()->isAdmin()) {
            return new Response('User not found.', Response::HTTP_NOT_FOUND);
        }

        $enabled = $request->request->get('ssh_key_enabled') === '1';
        $user->setAdminSshKeyEnabled($enabled);

        $this->auditLogger->log($actor, 'admin.user.ssh_key_access_updated', [
            'user_id' => $user->getId(),
            'ssh_key_enabled' => $enabled,
        ]);

        $this->entityManager->flush();

        return new RedirectResponse('/admin/users?updated=' . EntityIdentifier::require($user->getId()));
    }

    #[Route(path: '/{id}/preferences', name: 'admin_user_preferences_update', methods: ['POST'])]
    public function updatePreferences(Request $request, int $id): Response
    {
        $actor = $this->requireSuperadmin($request);
        if ($actor === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        if (($expired = $this->expiredForm($request, 'admin-user-preferences-'.$id)) !== null) {
            return $expired;
        }

        $user = $this->userRepository->find($id);
        if ($user === null) {
            return new Response('User not found.', Response::HTTP_NOT_FOUND);
        }
        if ($user->isCustomerSubaccount()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $portalLanguage = (string) $request->request->get('portal_language', '');
        $locale = (string) $request->request->get('locale', '');

        $errors = [];
        if (!array_key_exists($portalLanguage, self::PORTAL_LANGUAGE_OPTIONS)) {
            $errors[] = 'error_preferences_portal_language_required';
        }

        if (!array_key_exists($locale, self::LOCALE_OPTIONS)) {
            $errors[] = 'error_preferences_locale_required';
        }

        if ($errors !== []) {
            return new Response($this->renderIndex($request, $errors), Response::HTTP_BAD_REQUEST);
        }

        $preferences = $this->invoicePreferencesRepository->findOneByCustomer($user);
        if ($preferences === null) {
            $preferences = new InvoicePreferences($user, $locale, true, true, 'manual', $portalLanguage);
            $this->entityManager->persist($preferences);
        } else {
            $preferences->setLocale($locale);
            $preferences->setPortalLanguage($portalLanguage);
        }

        $this->auditLogger->log($actor, 'admin.user.preferences.updated', [
            'user_id' => $user->getId(),
            'locale' => $preferences->getLocale(),
            'portal_language' => $preferences->getPortalLanguage(),
        ]);

        $this->entityManager->flush();

        return new RedirectResponse('/admin/users?preferences_updated=' . EntityIdentifier::require($user->getId()));
    }

    #[Route(path: '/{id}/impersonate', name: 'admin_users_impersonate', methods: ['POST'])]
    public function impersonate(Request $request, int $id): Response
    {
        $actor = $this->requireSuperadmin($request);
        if ($actor === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        if (($expired = $this->expiredForm($request, 'admin-user-impersonate-'.$id)) !== null) {
            return $expired;
        }

        $customer = $this->userRepository->find($id);
        if ($customer === null || $customer->getType() !== UserType::Customer) {
            return new Response('User not found.', Response::HTTP_NOT_FOUND);
        }

        $token = $this->tokenGenerator->generateToken();
        $session = new UserSession($customer, $this->tokenGenerator->hashToken($token));
        $session->setExpiresAt((new \DateTimeImmutable())->modify('+1 day'));

        $this->entityManager->persist($session);
        $this->auditLogger->log($actor, 'admin.customer.impersonated', [
            'actor_id' => $actor->getId(),
            'customer_id' => $customer->getId(),
        ]);
        $this->entityManager->flush();

        $redirectTo = (string) $request->request->get('redirect', '/dashboard');
        if (!str_starts_with($redirectTo, '/') || str_contains($redirectTo, '//')) {
            $redirectTo = '/dashboard';
        }

        $response = new RedirectResponse($redirectTo);
        $response->headers->setCookie(
            Cookie::create(SessionAuthenticator::CUSTOMER_SESSION_COOKIE, $token)
                ->withPath('/')
                ->withSecure($request->isSecure())
                ->withHttpOnly(true)
                ->withSameSite('lax')
                ->withExpires((new \DateTimeImmutable())->modify('+1 day'))
        );

        return $response;
    }

    private function expiredForm(Request $request, string $tokenId): ?Response
    {
        if ($this->csrf->isTokenValid(new CsrfToken($tokenId, $request->request->getString('_token')))) {
            return null;
        }

        return $this->responses->problem($request, Response::HTTP_FORBIDDEN, 'form_expired', '/admin/users');
    }

    private function requireAdmin(Request $request): ?User
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return null;
        }

        return $actor;
    }

    private function requireSuperadmin(Request $request): ?User
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || $actor->getType() !== UserType::Superadmin) {
            return null;
        }

        return $actor;
    }

    private function renderIndex(Request $request, array $errors = [], array $overrides = []): string
    {
        $users = $this->userRepository->findBy([], ['email' => 'ASC']);
        $rows = [];

        foreach ($users as $user) {
            $preferences = $user->isCustomerSubaccount() ? null : $this->invoicePreferencesRepository->findOneByCustomer($user);
            $rows[] = [
                'id' => $user->getId(),
                'email' => $user->getEmail(),
                'email_verified_at' => $user->getEmailVerifiedAt(),
                'email_verification_pending' => $user->isEmailVerificationPending(),
                'email_confirmation_token_id' => $this->emailConfirmationTokenId($user),
                'type' => $user->getType()->value,
                'created_at' => $user->getCreatedAt(),
                'locale' => $preferences?->getLocale() ?? 'de_DE',
                'portal_language' => $preferences?->getPortalLanguage() ?? 'de',
                'has_preferences' => $preferences !== null,
                'ssh_key_enabled' => $user->getType() === UserType::Superadmin || $user->isAdminSshKeyEnabled(),
                'ssh_key_set' => $user->getAdminSshPublicKey() !== null,
                'ssh_key_pending' => $user->getAdminSshPublicKeyPending() !== null,
                'ssh_key_pending_value' => $user->getAdminSshPublicKeyPending(),
                'database_limit' => $user->getDatabaseLimit(),
                'member_access_enabled' => $user->isMemberAccessEnabled(),
                'customer_access_enabled' => $user->isCustomerAccessEnabled(),
            ];
        }

        $updatedId = $request->query->get('updated');
        $preferencesUpdatedId = $request->query->get('preferences_updated');
        $success = [];
        if ($request->query->get('email_confirmed') !== null) {
            $success[] = $this->translator->trans('confirmation_saved', domain: 'admin_user_email');
        }
        if ($preferencesUpdatedId !== null) {
            $success[] = sprintf('Preferences updated for user #%s.', $preferencesUpdatedId);
        }
        $createdId = $request->query->get('created');
        if ($createdId !== null) {
            $success[] = sprintf('User #%s created.', $createdId);
        }
        if ($updatedId !== null) {
            $success[] = sprintf('User #%s updated.', $updatedId);
        }

        return $this->twig->render('admin/users/index.html.twig', array_replace([
            'activeNav' => 'users',
            'users' => $rows,
            'errors' => $errors,
            'success' => $success,
            'locales' => self::LOCALE_OPTIONS,
            'portalLanguages' => self::PORTAL_LANGUAGE_OPTIONS,
            'canImpersonate' => $this->canImpersonate($request),
            'canManageSshKeys' => $this->canManageSshKeys($request),
            'canManageUsers' => $this->canManageUsers($request),
            'canManuallyConfirmEmail' => $this->canManageUsers($request) && $this->emailVerification->allowsManualConfirmation(),
            'showCreateForm' => isset($overrides['createForm']),
            'pendingSshKeys' => $this->collectPendingSshKeys($rows),
            'createForm' => [
                'email' => '',
                'type' => UserType::Customer->value,
                'database_limit' => '0',
                'member_access_enabled' => false,
                'customer_access_enabled' => false,
            ],
        ], $overrides));
    }

    private function canImpersonate(Request $request): bool
    {
        $actor = RequestActor::user($request);
        return $actor instanceof User && $actor->getType() === UserType::Superadmin;
    }

    private function canManageSshKeys(Request $request): bool
    {
        $actor = RequestActor::user($request);
        return $actor instanceof User && $actor->getType() === UserType::Superadmin;
    }

    private function canManageUsers(Request $request): bool
    {
        $actor = RequestActor::user($request);
        return $actor instanceof User && $actor->getType() === UserType::Superadmin;
    }

    /** @return list<string> */
    private function validateUserPayload(
        string $email,
        string $password,
        string $passwordConfirm,
        string $typeValue,
        ?User $existingUser,
        bool $passwordRequired,
    ): array {
        $errors = [];

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid email address.';
        }

        if ($email !== '') {
            $existing = $this->userRepository->findOneByEmail($email);
            if ($existing !== null && ($existingUser === null || $existing->getId() !== $existingUser->getId())) {
                $errors[] = 'An account with this email already exists.';
            }
        }

        if ($passwordRequired && $password === '') {
            $errors[] = 'Password is required.';
        }

        if ($password !== '') {
            if (mb_strlen($password) < 8) {
                $errors[] = 'error_password_too_short';
            }
            if ($password !== $passwordConfirm) {
                $errors[] = 'error_passwords_dont_match';
            }
        }

        $type = UserType::tryFrom($typeValue);
        if ($type === null || $type === UserType::CustomerSubaccount) {
            $errors[] = 'Select a valid user type.';
        }

        return $errors;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function collectPendingSshKeys(array $rows): array
    {
        $pending = [];

        foreach ($rows as $row) {
            if (!($row['ssh_key_pending'] ?? false)) {
                continue;
            }

            $pending[] = [
                'id' => $row['id'],
                'email' => $row['email'],
                'key' => $row['ssh_key_pending_value'] ?? '',
            ];
        }

        return $pending;
    }

    private function isValidSshPublicKey(string $sshKey): bool
    {
        $sshKey = trim($sshKey);
        if ($sshKey === '') {
            return false;
        }

        return (bool) preg_match(
            '/^(ssh-(?:rsa|ed25519)|ecdsa-sha2-nistp(?:256|384|521)|sk-ssh-ed25519@openssh\\.com|sk-ecdsa-sha2-nistp256@openssh\\.com)\\s+[A-Za-z0-9+\\/=]+(?:\\s+.+)?$/',
            $sshKey,
        );
    }
}
