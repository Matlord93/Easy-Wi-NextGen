<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Http\RequestActor;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\SecretsCryptoInterface;
use App\Module\Core\Application\TwoFactorService;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\PanelAdmin\Application\AdminSshKeyService;
use App\Repository\UserRepositoryInterface;
use App\Security\TwoFactorPolicy;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/admin/profile')]
final class AdminProfileController
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly AdminSshKeyService $sshKeyService,
        private readonly TwoFactorService $twoFactorService,
        private readonly SecretsCryptoInterface $secretsCrypto,
        private readonly TwoFactorPolicy $twoFactorPolicy,
        private readonly AppSettingsServiceInterface $settingsService,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '', name: 'admin_profile', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $admin = $this->requireAdmin($request);

        $this->ensureTotpSecret($admin);

        return $this->renderPage($admin);
    }

    #[Route(path: '', name: 'admin_profile_update', methods: ['POST'])]
    public function update(Request $request): Response
    {
        $admin = $this->requireAdmin($request);
        return $this->entityManager->getConnection()->transactional(function () use ($request, $admin): Response {
            $this->entityManager->refresh($admin, LockMode::PESSIMISTIC_WRITE);

            return $this->updateProfile($request, $this->requireAdmin($request));
        });
    }

    private function updateProfile(Request $request, User $admin): Response
    {
        $name = trim((string) $request->request->get('name', ''));
        $email = trim((string) $request->request->get('email', ''));
        $password = (string) $request->request->get('password', '');
        $passwordConfirm = (string) $request->request->get('password_confirm', '');
        $signature = trim((string) $request->request->get('signature', ''));
        $sshKey = trim((string) $request->request->get('ssh_key', ''));

        $errors = [];
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'error_invalid_email';
        }

        if ($email !== '' && $email !== $admin->getEmail()) {
            $existing = $this->userRepository->findOneByEmail($email);
            if ($existing !== null && $existing->getId() !== $admin->getId()) {
                $errors[] = 'error_email_exists';
            }
        }

        if ($password !== '') {
            if (mb_strlen($password) < 8) {
                $errors[] = 'error_password_too_short';
            }

            if ($password !== $passwordConfirm) {
                $errors[] = 'error_passwords_dont_match';
            }
        }

        $currentSshKey = $admin->getAdminSshPublicKey();
        $canManageSshKey = $this->canManageSshKey($admin);
        if ($sshKey !== '') {
            if (!$canManageSshKey) {
                $errors[] = 'error_ssh_key_not_enabled';
            }
            if ($currentSshKey !== null) {
                $errors[] = 'error_ssh_key_already_set';
            } elseif (!$this->isValidSshPublicKey($sshKey)) {
                $errors[] = 'error_ssh_key_invalid';
            }
        }

        if ($errors !== []) {
            return $this->renderPage($admin, [
                'name' => $name,
                'email' => $email,
                'signature' => $signature,
                'ssh_key' => $currentSshKey ?? $sshKey,
            ], $errors, Response::HTTP_BAD_REQUEST);
        }

        $admin->setName($name);

        if ($email !== '') {
            $admin->setEmail($email);
        }

        if ($password !== '') {
            $admin->setPasswordHash($this->passwordHasher->hashPassword($admin, $password));
        }

        $admin->setAdminSignature($signature);

        $sshKeyQueued = false;
        if ($sshKey !== '' && $currentSshKey === null && $canManageSshKey) {
            if ($admin->getType() === UserType::Superadmin) {
                try {
                    $admin->setAdminSshPublicKeyPending($sshKey);
                    if (!$this->sshKeyService->storeKey($admin, $sshKey)) {
                        return $this->renderPage($admin, [
                            'name' => $name,
                            'email' => $email,
                            'signature' => $signature,
                            'ssh_key' => $sshKey,
                        ], ['Unable to store the SSH key on the server. Please contact a super admin.'], Response::HTTP_BAD_REQUEST);
                    }
                } catch (\Throwable) {
                    return $this->renderPage($admin, [
                        'name' => $name,
                        'email' => $email,
                        'signature' => $signature,
                        'ssh_key' => $sshKey,
                    ], ['Unable to store the SSH key on the server. Please contact a super admin.'], Response::HTTP_BAD_REQUEST);
                }
                $sshKeyQueued = true;
            } else {
                $admin->setAdminSshPublicKeyPending($sshKey);
                $sshKeyQueued = true;
            }
        }

        $this->auditLogger->log($admin, 'admin.profile.updated', [
            'admin_id' => $admin->getId(),
            'name' => $admin->getName(),
            'email' => $admin->getEmail(),
            'password_updated' => $password !== '',
            'signature_updated' => $signature !== '',
            'ssh_key_queued' => $sshKeyQueued,
        ]);

        $this->entityManager->flush();

        return $this->renderPage($admin, [
            'name' => $admin->getName(),
            'email' => $admin->getEmail(),
            'success' => true,
            'signature' => $admin->getAdminSignature(),
            'ssh_key' => $admin->getAdminSshPublicKey(),
        ]);
    }

    #[Route(path: '/2fa/enable', name: 'admin_profile_2fa_enable_get', methods: ['GET'])]
    public function enableTwoFactorGet(): Response
    {
        return new \Symfony\Component\HttpFoundation\RedirectResponse('/admin/profile');
    }

    #[Route(path: '/2fa/enable', name: 'admin_profile_2fa_enable', methods: ['POST'])]
    public function enableTwoFactor(Request $request): Response
    {
        $admin = $this->requireAdmin($request);
        $otp = trim((string) $request->request->get('otp', ''));

        $secret = $admin->getTotpSecret($this->secretsCrypto);
        if ($secret === null) {
            $secret = $this->ensureTotpSecret($admin);
        }

        if ($secret === null || !$this->twoFactorService->verifyCode($secret, $otp)) {
            return $this->renderPage($admin, [], ['error_invalid_code'], Response::HTTP_BAD_REQUEST);
        }

        $admin->setTotpEnabled(true);
        $codes = $this->twoFactorService->generateRecoveryCodes();
        $admin->setTotpRecoveryCodes($this->twoFactorService->hashRecoveryCodes($codes));

        $this->auditLogger->log($admin, 'two_factor.enabled', [
            'user_id' => $admin->getId(),
            'context' => 'admin_profile',
        ]);

        $this->entityManager->flush();

        return $this->renderPage($admin, [
            'recovery_codes' => $codes,
            'two_factor_success' => 'two_factor_enabled_success',
        ]);
    }

    #[Route(path: '/2fa/disable', name: 'admin_profile_2fa_disable', methods: ['POST'])]
    public function disableTwoFactor(Request $request): Response
    {
        $admin = $this->requireAdmin($request);
        $otp = trim((string) $request->request->get('otp', ''));
        $recoveryCode = trim((string) $request->request->get('recovery_code', ''));

        if (!$this->verifyTwoFactorChallenge($admin, $otp, $recoveryCode)) {
            return $this->renderPage($admin, [], ['error_invalid_code'], Response::HTTP_BAD_REQUEST);
        }

        $admin->setTotpEnabled(false);
        $admin->setTotpSecret(null);
        $admin->clearTotpRecoveryCodes();

        $this->auditLogger->log($admin, 'two_factor.disabled', [
            'user_id' => $admin->getId(),
            'context' => 'admin_profile',
        ]);

        $this->entityManager->flush();

        return $this->renderPage($admin, [
            'two_factor_success' => 'two_factor_disabled_success',
        ]);
    }

    #[Route(path: '/2fa/recovery', name: 'admin_profile_2fa_recovery', methods: ['POST'])]
    public function regenerateRecoveryCodes(Request $request): Response
    {
        $admin = $this->requireAdmin($request);
        $otp = trim((string) $request->request->get('otp', ''));
        $recoveryCode = trim((string) $request->request->get('recovery_code', ''));

        if (!$this->verifyTwoFactorChallenge($admin, $otp, $recoveryCode)) {
            return $this->renderPage($admin, [], ['error_invalid_code'], Response::HTTP_BAD_REQUEST);
        }

        $codes = $this->twoFactorService->generateRecoveryCodes();
        $admin->setTotpRecoveryCodes($this->twoFactorService->hashRecoveryCodes($codes));

        $this->auditLogger->log($admin, 'two_factor.recovery_regenerated', [
            'user_id' => $admin->getId(),
            'context' => 'admin_profile',
        ]);

        $this->entityManager->flush();

        return $this->renderPage($admin, [
            'recovery_codes' => $codes,
            'two_factor_success' => 'two_factor_recovery_regenerated',
        ]);
    }

    private function renderPage(User $admin, array $overrides = [], array $errors = [], int $status = Response::HTTP_OK): Response
    {
        $secret = $admin->isTotpEnabled() ? null : $admin->getTotpSecret($this->secretsCrypto);
        $issuer = $this->settingsService->getBrandingName();
        $otpAuth = $secret !== null ? $this->twoFactorService->getOtpAuthUri($issuer, $admin->getEmail(), $secret) : null;

        return new Response($this->twig->render('admin/profile/index.html.twig', [
            'activeNav' => 'profile',
            'form' => array_merge([
                'email' => $admin->getEmail(),
                'name' => $admin->getName(),
                'success' => false,
                'signature' => $admin->getAdminSignature(),
                'ssh_key' => $admin->getAdminSshPublicKey() ?? '',
                'ssh_key_set' => $admin->getAdminSshPublicKey() !== null,
                'ssh_key_pending' => $admin->getAdminSshPublicKeyPending() !== null,
                'ssh_key_pending_value' => $admin->getAdminSshPublicKeyPending(),
                'ssh_key_enabled' => $this->canManageSshKey($admin),
            ], $overrides),
            'errors' => $errors,
            'twoFactor' => [
                'enabled' => $admin->isTotpEnabled(),
                'required' => $this->twoFactorPolicy->isRequired($admin),
                'secret' => $secret,
                'otpauth' => $otpAuth,
                'qr' => $otpAuth !== null ? '/2fa/qr?v=' . rawurlencode(substr(hash('sha256', $otpAuth), 0, 12)) : null,
                'recovery_codes' => $overrides['recovery_codes'] ?? [],
                'success' => $overrides['two_factor_success'] ?? null,
            ],
        ]), $status);
    }

    private function requireAdmin(Request $request): User
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException($this->translator->trans('error_forbidden'));
        }

        return $actor;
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

    private function canManageSshKey(User $admin): bool
    {
        return $admin->getType() === UserType::Superadmin || $admin->isAdminSshKeyEnabled();
    }

    private function ensureTotpSecret(User $admin): ?string
    {
        if ($admin->isTotpEnabled()) {
            return $admin->getTotpSecret($this->secretsCrypto);
        }

        $secret = $admin->getTotpSecret($this->secretsCrypto);
        if ($secret !== null) {
            return $secret;
        }

        $secret = $this->twoFactorService->generateSecret();
        $admin->setTotpSecret($secret, $this->secretsCrypto);
        $this->entityManager->persist($admin);
        $this->entityManager->flush();

        return $secret;
    }

    private function verifyTwoFactorChallenge(User $admin, string $otp, string $recoveryCode): bool
    {
        if (!$admin->isTotpEnabled()) {
            return false;
        }

        $secret = $admin->getTotpSecret($this->secretsCrypto);
        if ($secret !== null && $otp !== '' && $this->twoFactorService->verifyCode($secret, $otp)) {
            return true;
        }

        if ($recoveryCode === '') {
            return false;
        }

        $index = $this->twoFactorService->verifyRecoveryCode($recoveryCode, $admin->getTotpRecoveryCodes());
        if ($index === null) {
            return false;
        }

        $codes = $admin->getTotpRecoveryCodes();
        unset($codes[$index]);
        $admin->setTotpRecoveryCodes(array_values($codes));
        $this->auditLogger->log($admin, 'two_factor.recovery_used', [
            'user_id' => $admin->getId(),
            'context' => 'admin_profile',
        ]);

        return true;
    }
}
