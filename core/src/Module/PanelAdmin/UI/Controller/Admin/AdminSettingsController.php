<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Http\RequestActor;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\ActivityLogMode;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\GameserverStorageDiagnostics;
use App\Repository\UserRepositoryInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/admin/settings')]
final class AdminSettingsController
{
    public function __construct(
        private readonly AppSettingsServiceInterface $settingsService,
        private readonly UserRepositoryInterface $userRepository,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
        private readonly CsrfTokenManagerInterface $csrfTokens,
        private readonly \Doctrine\ORM\EntityManagerInterface $entityManager,
        private readonly GameserverStorageDiagnostics $storageDiagnostics,
    ) {
    }

    #[Route(path: '', name: 'admin_settings', methods: ['GET'])]
    public function index(Request $request): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $activeTab = $this->resolveTab($request->query->getString('tab', 'general'));
        $storageProbe = $activeTab === 'gameserver' ? $request->query->getString('storage_probe') : '';

        return new Response($this->twig->render('admin/settings/index.html.twig', [
            'activeNav' => 'settings',
            'settings' => $this->settingsService->getSettings(),
            'activeTab' => $activeTab,
            'storageDiagnosticNodes' => $activeTab === 'gameserver' ? $this->storageDiagnostics->nodes() : [],
            'storageProbeRequested' => $storageProbe !== '',
            'storageProbeResult' => $storageProbe !== '' ? $this->storageDiagnostics->result($storageProbe) : null,
            'canManageActivityLogging' => RequestActor::user($request)?->getType() === UserType::Superadmin,
            'canManageEmailVerification' => RequestActor::user($request)?->getType() === UserType::Superadmin,
            'saved' => $request->query->getBoolean('saved'),
            'errors' => [],
            'twoFactorOverview' => $this->resolveTwoFactorOverview($activeTab),
            'agentRegistrationTokenMasked' => $this->settingsService->getAgentRegistrationTokenMasked(),
            'agentRegistrationTokenSet' => $this->settingsService->hasAgentRegistrationTokenInDb(),
            'tokenRotated' => $request->query->getBoolean('tokenRotated'),
            'mail_template_keys' => $activeTab === 'mail_templates' ? ['account_created', 'contact_message', 'gameserver_ready', 'invoice_paid', 'password_reset', 'server_created', 'voiceserver_ready', 'webspace_ready'] : [],
            'mail_backend_options' => ['none' => 'Keine (Deaktiviert)', 'local' => 'Lokal (Sendmail)', 'panel' => 'Panel Mail-Server', 'external' => 'Externer SMTP'],
        ]), headers: $activeTab === 'gameserver' ? ['Cache-Control' => 'private, no-store'] : []);
    }

    #[Route(path: '', name: 'admin_settings_update', methods: ['POST'])]
    public function update(Request $request): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $activeTab = $this->resolveTab((string) $request->request->get('tab', 'general'));
        if ($activeTab === 'logging' && !$this->csrfTokens->isTokenValid(new CsrfToken('admin_settings_logging', (string) $request->request->get('_token', '')))) {
            return new Response($this->translator->trans('error_invalid_csrf'), Response::HTTP_FORBIDDEN);
        }
        $changesDepotSettings = $activeTab === 'gameserver' && $request->request->has(AppSettingsService::KEY_GAMESERVER_DEPOT_CHECK_TIME);
        if ($changesDepotSettings && !$this->csrfTokens->isTokenValid(new CsrfToken('admin_settings_gameserver_depot', $request->request->getString('_token')))) {
            return new Response($this->translator->trans('error_invalid_csrf'), Response::HTTP_FORBIDDEN);
        }
        $actor = RequestActor::user($request);
        $isSuperadmin = $actor?->getType() === UserType::Superadmin;
        $changesEmailVerification = $activeTab === 'security' && $request->request->has('email_verification_settings');
        if ($changesEmailVerification && (!$isSuperadmin || !$this->csrfTokens->isTokenValid(new CsrfToken('admin_settings_email_verification', $request->request->getString('_token'))))) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        $activityLogMode = null;
        $errors = [];
        $depotTime = $request->request->getString(AppSettingsService::KEY_GAMESERVER_DEPOT_CHECK_TIME);
        if ($changesDepotSettings && preg_match(AppSettingsService::GAMESERVER_DEPOT_CHECK_TIME_PATTERN, $depotTime) !== 1) {
            $errors[] = $this->translator->trans('admin_settings_gameserver_depot_time_invalid', domain: 'portal');
        }
        if ($activeTab === 'logging' && $request->request->has(AppSettingsService::KEY_ACTIVITY_LOG_MODE)) {
            if (!$isSuperadmin) {
                return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
            }
            $activityLogMode = ActivityLogMode::tryFrom($request->request->getString(AppSettingsService::KEY_ACTIVITY_LOG_MODE));
            if ($activityLogMode === null) {
                $errors[] = $this->translator->trans('admin_settings_activity_log_mode_invalid');
            }
        }
        $sftpPortRaw = trim((string) $request->request->get('sftp_port', ''));
        $supportEmail = trim((string) $request->request->get('support_email', ''));
        $mailFromAddress = trim((string) $request->request->get('mail_from_address', ''));
        $mailReplyTo = trim((string) $request->request->get('mail_reply_to', ''));
        $brandingLogoUrl = trim((string) $request->request->get('branding_logo_url', ''));
        $defaultLocale = trim((string) $request->request->get('mail_default_locale', 'en'));
        $defaultSlotsRaw = trim((string) $request->request->get('gameserver_default_slots', ''));
        $minSlotsRaw = trim((string) $request->request->get('gameserver_min_slots', ''));
        $maxSlotsRaw = trim((string) $request->request->get('gameserver_max_slots', ''));
        $sessionIdleMinutesRaw = trim((string) $request->request->get('security_session_idle_minutes', ''));
        $minSubmitSecondsRaw = trim((string) $request->request->get('anti_abuse_min_submit_seconds', '2'));
        $powDifficultyRaw = trim((string) $request->request->get('anti_abuse_pow_difficulty', '4'));
        $dailyIpLimitRaw = trim((string) $request->request->get('anti_abuse_daily_ip_limit', '20'));
        $maintenanceStartsRaw = trim((string) $request->request->get('cms_maintenance_starts_at', ''));
        $maintenanceEndsRaw = trim((string) $request->request->get('cms_maintenance_ends_at', ''));
        $maintenanceAllowlistRaw = trim((string) $request->request->get('cms_maintenance_allowlist', ''));
        $routineRetentionRaw = trim((string) $request->request->get('database_logging_routine_retention_days', '30'));
        $errorRetentionRaw = trim((string) $request->request->get('database_logging_error_retention_days', '180'));
        $currentSettings = $this->settingsService->getSettings();
        $historyMode = (string) $request->request->get('job_history_mode', \App\Infrastructure\Config\ScalarValue::text($currentSettings[AppSettingsService::KEY_JOB_HISTORY_MODE] ?? null, 'all'));
        $metricsDaysRaw = (string) $request->request->get('metrics_retention_days', \App\Infrastructure\Config\ScalarValue::integer($currentSettings[AppSettingsService::KEY_METRICS_RETENTION_DAYS] ?? null, 30));
        $instanceDaysRaw = (string) $request->request->get('metrics_instance_retention_days', \App\Infrastructure\Config\ScalarValue::integer($currentSettings[AppSettingsService::KEY_METRICS_INSTANCE_RETENTION_DAYS] ?? null, 1));
        if ($sftpPortRaw !== '' && !is_numeric($sftpPortRaw)) {
            $errors[] = 'SFTP port must be numeric.';
        }

        if ($supportEmail !== '' && !filter_var($supportEmail, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Support email must be valid.';
        }
        if ($mailFromAddress !== '' && !filter_var($mailFromAddress, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Mail from address must be valid.';
        }
        if ($mailReplyTo !== '' && !filter_var($mailReplyTo, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Reply-to address must be valid.';
        }
        if ($brandingLogoUrl !== '' && !$this->isValidLogoPath($brandingLogoUrl)) {
            $errors[] = 'Logo URL must be a valid URL or relative path.';
        }
        if ($defaultLocale !== '' && !in_array($defaultLocale, ['de', 'en'], true)) {
            $errors[] = 'Default mail locale must be de or en.';
        }
        $defaultSlots = $this->parseOptionalInt($defaultSlotsRaw, 'Default slots must be numeric.', $errors);
        $minSlots = $this->parseOptionalInt($minSlotsRaw, 'Min slots must be numeric.', $errors);
        $maxSlots = $this->parseOptionalInt($maxSlotsRaw, 'Max slots must be numeric.', $errors);

        if ($defaultSlots !== null && $defaultSlots < 1) {
            $errors[] = 'Default slots must be at least 1.';
        }
        if ($minSlots !== null && $minSlots < 1) {
            $errors[] = 'Min slots must be at least 1.';
        }
        if ($maxSlots !== null && $maxSlots < 1) {
            $errors[] = 'Max slots must be at least 1.';
        }
        if ($minSlots !== null && $maxSlots !== null && $minSlots > $maxSlots) {
            $errors[] = 'Min slots cannot exceed max slots.';
        }
        if ($defaultSlots !== null && $minSlots !== null && $defaultSlots < $minSlots) {
            $errors[] = 'Default slots cannot be lower than min slots.';
        }
        if ($defaultSlots !== null && $maxSlots !== null && $defaultSlots > $maxSlots) {
            $errors[] = 'Default slots cannot exceed max slots.';
        }

        if ($activeTab === 'security') {
            if ($sessionIdleMinutesRaw === '' || !is_numeric($sessionIdleMinutesRaw)) {
                $errors[] = 'Session idle timeout must be numeric.';
            } elseif ((int) $sessionIdleMinutesRaw < 5) {
                $errors[] = 'Session idle timeout must be at least 5 minutes.';
            }
            if (!is_numeric($minSubmitSecondsRaw) || (int) $minSubmitSecondsRaw < 1) {
                $errors[] = 'Minimum submit seconds must be numeric and >= 1.';
            }
            if (!is_numeric($powDifficultyRaw) || (int) $powDifficultyRaw < 0 || (int) $powDifficultyRaw > 6) {
                $errors[] = 'PoW difficulty must be between 0 and 6.';
            }
            if (!is_numeric($dailyIpLimitRaw) || (int) $dailyIpLimitRaw < 1) {
                $errors[] = 'Daily IP limit must be numeric and >= 1.';
            }
        }

        $maintenanceStartsAt = null;
        $maintenanceEndsAt = null;
        if ($activeTab === 'maintenance') {
            $maintenanceStartsAt = $this->parseDateTimeInput($maintenanceStartsRaw, 'Maintenance start time is invalid.', $errors);
            $maintenanceEndsAt = $this->parseDateTimeInput($maintenanceEndsRaw, 'Maintenance end time is invalid.', $errors);

            if ($maintenanceStartsAt !== null && $maintenanceEndsAt !== null && $maintenanceEndsAt < $maintenanceStartsAt) {
                $errors[] = 'Maintenance end time must be after start time.';
            }

            $allowlistEntries = $this->normalizeAllowlist($maintenanceAllowlistRaw);
            foreach ($allowlistEntries as $entry) {
                if (!$this->isValidIpOrCidr($entry)) {
                    $errors[] = sprintf('Allowlist entry "%s" is invalid.', $entry);
                }
            }
        }

        if ($activeTab === 'logging') {
            if (!in_array($historyMode, ['all', 'customers', 'errors'], true)) {
                $errors[] = 'Unknown job history mode.';
            }
            foreach ([$metricsDaysRaw, $instanceDaysRaw, $routineRetentionRaw, $errorRetentionRaw] as $daysRaw) {
                $days = filter_var($daysRaw, FILTER_VALIDATE_INT);
                if (!is_int($days) || $days < 1) {
                    $errors[] = 'Retention must be a positive whole number of days.';
                }
            }

            if (!is_numeric($routineRetentionRaw) || (int) $routineRetentionRaw < 1) {
                $errors[] = 'Routine log retention must be at least 1 day.';
            }
            if (!is_numeric($errorRetentionRaw) || (int) $errorRetentionRaw < 1) {
                $errors[] = 'Error log retention must be at least 1 day.';
            }
        }

        if ($activeTab === 'gameserver' && trim($request->request->getString('instance_base_dir')) !== '') {
            try {
                \App\Module\Core\Application\InstanceBaseDirectory::normalize($request->request->getString('instance_base_dir'));
            } catch (\InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        if ($errors !== []) {
            return new Response($this->twig->render('admin/settings/index.html.twig', [
                'activeNav' => 'settings',
                'settings' => $this->settingsService->getSettings(),
                'activeTab' => $activeTab,
                'storageDiagnosticNodes' => $activeTab === 'gameserver' ? $this->storageDiagnostics->nodes() : [],
                'canManageActivityLogging' => $isSuperadmin,
                'canManageEmailVerification' => $isSuperadmin,
                'saved' => false,
                'errors' => $errors,
                'twoFactorOverview' => $this->resolveTwoFactorOverview($activeTab),
                'agentRegistrationTokenMasked' => $this->settingsService->getAgentRegistrationTokenMasked(),
                'agentRegistrationTokenSet' => $this->settingsService->hasAgentRegistrationTokenInDb(),
                'tokenRotated' => $request->query->getBoolean('tokenRotated'),
            ]), Response::HTTP_BAD_REQUEST, $activeTab === 'gameserver' ? ['Cache-Control' => 'private, no-store'] : []);
        }

        $payload = match ($activeTab) {
            'general' => [
                AppSettingsService::KEY_SITE_TITLE => trim((string) $request->request->get('site_title', '')),
                AppSettingsService::KEY_BRANDING_NAME => trim((string) $request->request->get('branding_name', '')),
                AppSettingsService::KEY_BRANDING_LOGO_URL => $brandingLogoUrl,
                AppSettingsService::KEY_SUPPORT_EMAIL => $supportEmail,
            ],
            'email' => [
                AppSettingsService::KEY_MAIL_FROM_NAME => trim((string) $request->request->get('mail_from_name', '')),
                AppSettingsService::KEY_MAIL_FROM_ADDRESS => $mailFromAddress,
                AppSettingsService::KEY_MAIL_REPLY_TO => $mailReplyTo,
                AppSettingsService::KEY_MAIL_DEFAULT_LOCALE => $defaultLocale,
            ],
            'gameserver' => [
                AppSettingsService::KEY_GAMESERVER_DEFAULT_SLOTS => $defaultSlotsRaw,
                AppSettingsService::KEY_GAMESERVER_MIN_SLOTS => $minSlotsRaw,
                AppSettingsService::KEY_GAMESERVER_MAX_SLOTS => $maxSlotsRaw,
                AppSettingsService::KEY_GAMESERVER_SHOW_PORT_RANGE => $request->request->get('gameserver_show_port_range') === '1',
                AppSettingsService::KEY_GAMESERVER_ALLOW_START_STOP => $request->request->get('gameserver_allow_start_stop') === '1',
                AppSettingsService::KEY_INSTANCE_BASE_DIR => trim((string) $request->request->get('instance_base_dir', '')),
                AppSettingsService::KEY_SFTP_HOST => trim((string) $request->request->get('sftp_host', '')),
                AppSettingsService::KEY_SFTP_PORT => $sftpPortRaw,
                AppSettingsService::KEY_SFTP_USERNAME => trim((string) $request->request->get('sftp_username', '')),
                AppSettingsService::KEY_SFTP_PASSWORD => (string) $request->request->get('sftp_password', ''),
                AppSettingsService::KEY_SFTP_PRIVATE_KEY => (string) $request->request->get('sftp_private_key', ''),
                AppSettingsService::KEY_SFTP_PRIVATE_KEY_PATH => trim((string) $request->request->get('sftp_private_key_path', '')),
                AppSettingsService::KEY_SFTP_PRIVATE_KEY_PASSPHRASE => (string) $request->request->get('sftp_private_key_passphrase', ''),
            ],
            'customer' => [
                AppSettingsService::KEY_CUSTOMER_DATA_MANAGER_ENABLED => $request->request->get('customer_data_manager_enabled') === '1',
                AppSettingsService::KEY_CUSTOMER_FILE_PUSH_ENABLED => $request->request->get('customer_file_push_enabled') === '1',
                AppSettingsService::KEY_CUSTOMER_CONSOLE_LABEL => trim((string) $request->request->get('customer_console_label', '')),
                AppSettingsService::KEY_CUSTOMER_LOGS_LABEL => trim((string) $request->request->get('customer_logs_label', '')),
            ],
            'security' => [
                AppSettingsService::KEY_SECURITY_SESSION_IDLE_MINUTES => $sessionIdleMinutesRaw,
                AppSettingsService::KEY_SECURITY_2FA_GLOBAL_REQUIRED => $request->request->get('security_2fa_required_global') === '1',
                AppSettingsService::KEY_SECURITY_2FA_ADMIN_REQUIRED => $request->request->get('security_2fa_required_admin') === '1',
                AppSettingsService::KEY_SECURITY_2FA_RESELLER_REQUIRED => $request->request->get('security_2fa_required_reseller') === '1',
                AppSettingsService::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => $request->request->get('security_2fa_required_customer') === '1',
                AppSettingsService::KEY_REGISTRATION_ENABLED => $request->request->get('registration_enabled') === '1',
                AppSettingsService::KEY_ANTI_ABUSE_ENABLE_POW_CONTACT => $request->request->get('anti_abuse_enable_pow_contact') === '1',
                AppSettingsService::KEY_ANTI_ABUSE_ENABLE_POW_REGISTRATION => $request->request->get('anti_abuse_enable_pow_registration') === '1',
                AppSettingsService::KEY_ANTI_ABUSE_ENABLE_CAPTCHA_REGISTRATION => $request->request->get('anti_abuse_enable_captcha_registration') === '1',
                AppSettingsService::KEY_ANTI_ABUSE_ENABLE_CAPTCHA_CONTACT => $request->request->get('anti_abuse_enable_captcha_contact') === '1',
                AppSettingsService::KEY_ANTI_ABUSE_MIN_SUBMIT_SECONDS => $minSubmitSecondsRaw,
                AppSettingsService::KEY_ANTI_ABUSE_POW_DIFFICULTY => $powDifficultyRaw,
                AppSettingsService::KEY_ANTI_ABUSE_DAILY_IP_LIMIT => $dailyIpLimitRaw,
            ],
            'logging' => [
                ...($activityLogMode === null ? [] : [AppSettingsService::KEY_ACTIVITY_LOG_MODE => $activityLogMode->value]),
                AppSettingsService::KEY_JOB_HISTORY_MODE => $historyMode,
                AppSettingsService::KEY_METRICS_RETENTION_DAYS => $metricsDaysRaw,
                AppSettingsService::KEY_METRICS_INSTANCE_RETENTION_DAYS => $instanceDaysRaw,
                AppSettingsService::KEY_DATABASE_LOGGING_STORE_ROUTINE => $request->request->get('database_logging_store_routine') === '1',
                AppSettingsService::KEY_DATABASE_LOGGING_ROUTINE_RETENTION_DAYS => $routineRetentionRaw,
                AppSettingsService::KEY_DATABASE_LOGGING_ERROR_RETENTION_DAYS => $errorRetentionRaw,
            ],
            'maintenance' => [
                AppSettingsService::KEY_CMS_MAINTENANCE_ENABLED => $request->request->get('cms_maintenance_enabled') === '1',
                AppSettingsService::KEY_CMS_MAINTENANCE_MESSAGE => trim((string) $request->request->get('cms_maintenance_message', '')),
                AppSettingsService::KEY_CMS_MAINTENANCE_GRAPHIC => trim((string) $request->request->get('cms_maintenance_graphic', '')),
                AppSettingsService::KEY_CMS_MAINTENANCE_ALLOWLIST => implode("\n", $this->normalizeAllowlist($maintenanceAllowlistRaw)),
                AppSettingsService::KEY_CMS_MAINTENANCE_STARTS_AT => $maintenanceStartsAt?->format('Y-m-d\TH:i'),
                AppSettingsService::KEY_CMS_MAINTENANCE_ENDS_AT => $maintenanceEndsAt?->format('Y-m-d\TH:i'),
            ],
            default => [],
        };

        if ($changesDepotSettings) {
            $payload += [
                AppSettingsService::KEY_GAMESERVER_DEPOT_CHECK_ENABLED => $request->request->getBoolean(AppSettingsService::KEY_GAMESERVER_DEPOT_CHECK_ENABLED),
                AppSettingsService::KEY_GAMESERVER_DEPOT_CHECK_TIME => $depotTime,
                AppSettingsService::KEY_GAMESERVER_DEPOT_AUTO_APPLY => $request->request->getBoolean(AppSettingsService::KEY_GAMESERVER_DEPOT_AUTO_APPLY),
            ];
        }
        $emailVerificationSettings = [];
        if ($changesEmailVerification) {
            $emailVerificationSettings = [
                AppSettingsService::KEY_REGISTRATION_EMAIL_VERIFICATION_REQUIRED => $request->request->getString(AppSettingsService::KEY_REGISTRATION_EMAIL_VERIFICATION_REQUIRED) === '1',
                AppSettingsService::KEY_ADMIN_MANUAL_EMAIL_CONFIRMATION_ENABLED => $request->request->getString(AppSettingsService::KEY_ADMIN_MANUAL_EMAIL_CONFIRMATION_ENABLED) === '1',
            ];
            $payload += $emailVerificationSettings;
        }

        $saved = $this->settingsService->updateSettings($payload);
        $response = new RedirectResponse(sprintf('/admin/settings?saved=1&tab=%s', $activeTab));
        if ($emailVerificationSettings !== array_intersect_key($currentSettings, $emailVerificationSettings)) {
            $this->auditLogger->log($actor, 'settings.email_verification.updated', [
                'registration_required' => $saved[AppSettingsService::KEY_REGISTRATION_EMAIL_VERIFICATION_REQUIRED],
                'manual_confirmation_enabled' => $saved[AppSettingsService::KEY_ADMIN_MANUAL_EMAIL_CONFIRMATION_ENABLED],
            ]);
            $this->entityManager->flush();
        }
        if ($activeTab === 'logging') {
            $audit = $this->auditLogger->log($actor, 'settings.logging.updated', [
                'previous_activity_log_mode' => $currentSettings[AppSettingsService::KEY_ACTIVITY_LOG_MODE] ?? ActivityLogMode::All->value,
                'activity_log_mode' => $saved[AppSettingsService::KEY_ACTIVITY_LOG_MODE] ?? ActivityLogMode::All->value,
                'job_history_mode' => $saved[AppSettingsService::KEY_JOB_HISTORY_MODE] ?? 'all',
                'metrics_retention_days' => $saved[AppSettingsService::KEY_METRICS_RETENTION_DAYS] ?? 30,
                'metrics_instance_retention_days' => $saved[AppSettingsService::KEY_METRICS_INSTANCE_RETENTION_DAYS] ?? 1,
                'routine_retention_days' => $saved[AppSettingsService::KEY_DATABASE_LOGGING_ROUTINE_RETENTION_DAYS] ?? 30,
                'error_retention_days' => $saved[AppSettingsService::KEY_DATABASE_LOGGING_ERROR_RETENTION_DAYS] ?? 180,
            ]);
            $this->entityManager->flush();
            if ($audit !== null) {
                $response->headers->set('X-Audit-Hash', $audit->getHashCurrent());
            }
        }
        return $response;
    }

    #[Route(path: '/mail-templates', name: 'admin_settings_mail_templates', methods: ['GET'])]
    public function mailTemplates(Request $request): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        return new RedirectResponse($this->urlGenerator->generate('admin_settings', ['tab' => 'mail_templates']));
    }

    #[Route(path: '/agent-registration-token/rotate', name: 'admin_settings_agent_token_rotate', methods: ['POST'])]
    public function rotateAgentRegistrationToken(Request $request): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $actor = RequestActor::user($request);
        if (!$actor instanceof User) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $this->settingsService->rotateAgentRegistrationToken();
        $this->auditLogger->log($actor, 'admin.agent_registration_token.rotated', []);

        return new RedirectResponse($this->urlGenerator->generate('admin_settings', ['tab' => 'agent', 'tokenRotated' => 1]));
    }

    private function isAdmin(Request $request): bool
    {
        $actor = RequestActor::user($request);
        return $actor instanceof User && $actor->isAdmin();
    }

    private function resolveTab(string $tab): string
    {
        $tab = strtolower(trim($tab));
        $allowed = ['general', 'email', 'gameserver', 'customer', 'security', 'maintenance', 'logging', 'agent', 'mail_templates'];

        return in_array($tab, $allowed, true) ? $tab : 'general';
    }

    private function isValidLogoPath(string $path): bool
    {
        if ($path === '') {
            return true;
        }

        if (str_starts_with($path, '/')) {
            return true;
        }

        return filter_var($path, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * @param array<int, string> $errors
     */
    private function parseOptionalInt(string $value, string $errorMessage, array &$errors): ?int
    {
        if ($value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            $errors[] = $errorMessage;
            return null;
        }

        return (int) $value;
    }

    /**
     * @return array<int, array{id: int, email: string, type: string, totpEnabled: bool}>
     */
    private function resolveTwoFactorOverview(string $activeTab): array
    {
        if ($activeTab !== 'security') {
            return [];
        }

        return $this->userRepository->findTwoFactorOverview();
    }

    /**
     * @param array<int, string> $errors
     */
    private function parseDateTimeInput(string $raw, string $errorMessage, array &$errors): ?\DateTimeImmutable
    {
        if ($raw === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $raw) ?: null;
        if ($parsed === null) {
            $errors[] = $errorMessage;
        }

        return $parsed;
    }

    /**
     * @return array<int, string>
     */
    private function normalizeAllowlist(string $raw): array
    {
        if ($raw === '') {
            return [];
        }

        $parts = preg_split('/[\n,]+/', $raw) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $entry): bool => $entry !== ''));
    }

    private function isValidIpOrCidr(string $entry): bool
    {
        if (filter_var($entry, FILTER_VALIDATE_IP)) {
            return true;
        }

        if (!str_contains($entry, '/')) {
            return false;
        }

        [$ip, $mask] = array_pad(explode('/', $entry, 2), 2, null);
        if ($ip === null || $mask === null) {
            return false;
        }

        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        if (!is_numeric($mask)) {
            return false;
        }

        $maskInt = (int) $mask;
        $maxMask = str_contains($ip, ':') ? 128 : 32;
        if ($maskInt < 0 || $maskInt > $maxMask) {
            return false;
        }

        return IpUtils::checkIp($ip, $entry);
    }
}
