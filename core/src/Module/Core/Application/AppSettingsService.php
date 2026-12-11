<?php

declare(strict_types=1);

namespace App\Module\Core\Application;

use App\Infrastructure\Config\JsonMap;

use App\Module\Core\Domain\Entity\AppSetting;
use App\Module\Core\Domain\Enum\ActivityLogMode;
use App\Module\Core\Domain\Enum\MailBackend;
use App\Module\Gameserver\Application\ConsoleCommandSettings;
use App\Repository\AppSettingRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * @psalm-type SettingValue = null|bool|int|float|string|array<array-key, mixed>
 * @psalm-type Settings = array<string, SettingValue>
 */
final class AppSettingsService implements ConsoleCommandSettings, AppSettingsServiceInterface
{
    public const string KEY_SITE_TITLE = 'site_title';
    public const string KEY_BRANDING_NAME = 'branding_name';
    public const string KEY_BRANDING_LOGO_URL = 'branding_logo_url';
    public const string KEY_SUPPORT_EMAIL = 'support_email';
    public const string KEY_MAIL_FROM_NAME = 'mail_from_name';
    public const string KEY_MAIL_FROM_ADDRESS = 'mail_from_address';
    public const string KEY_MAIL_REPLY_TO = 'mail_reply_to';
    public const string KEY_MAIL_DEFAULT_LOCALE = 'mail_default_locale';
    public const string KEY_MAILER_DSN = 'mailer_dsn';
    public const string KEY_MAILER_VERIFY_TLS = 'mailer_verify_tls';
    public const string KEY_MAIL_ENABLED = 'mail_enabled';
    public const string KEY_MAIL_BACKEND = 'mail_backend';
    public const string KEY_GAMESERVER_DEFAULT_SLOTS = 'gameserver_default_slots';
    public const string KEY_GAMESERVER_MIN_SLOTS = 'gameserver_min_slots';
    public const string KEY_GAMESERVER_MAX_SLOTS = 'gameserver_max_slots';
    public const string KEY_GAMESERVER_SHOW_PORT_RANGE = 'gameserver_show_port_range';
    public const string KEY_GAMESERVER_ALLOW_START_STOP = 'gameserver_allow_start_stop';
    public const string KEY_GAMESERVER_DEPOT_CHECK_ENABLED = 'gameserver_depot_check_enabled';
    public const string KEY_GAMESERVER_DEPOT_CHECK_TIME = 'gameserver_depot_check_time';
    public const string KEY_GAMESERVER_DEPOT_AUTO_APPLY = 'gameserver_depot_auto_apply';
    public const string DEFAULT_GAMESERVER_DEPOT_CHECK_TIME = '04:00';
    public const string GAMESERVER_DEPOT_CHECK_TIME_PATTERN = '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/';
    public const string KEY_CUSTOMER_DATA_MANAGER_ENABLED = 'customer_data_manager_enabled';
    public const string KEY_CUSTOMER_FILE_PUSH_ENABLED = 'customer_file_push_enabled';
    public const string KEY_CUSTOMER_CONSOLE_LABEL = 'customer_console_label';
    public const string KEY_CUSTOMER_CONSOLE_ALLOWED_COMMANDS = 'customer_console_allowed_commands';
    public const string KEY_CUSTOMER_LOGS_LABEL = 'customer_logs_label';
    public const string KEY_INSTANCE_BASE_DIR = 'instance_base_dir';
    public const string KEY_SFTP_HOST = 'sftp_host';
    public const string KEY_SFTP_PORT = 'sftp_port';
    public const string KEY_SFTP_USERNAME = 'sftp_username';
    public const string KEY_SFTP_PASSWORD = 'sftp_password';
    public const string KEY_SFTP_PRIVATE_KEY = 'sftp_private_key';
    public const string KEY_SFTP_PRIVATE_KEY_PATH = 'sftp_private_key_path';
    public const string KEY_SFTP_PRIVATE_KEY_PASSPHRASE = 'sftp_private_key_passphrase';
    public const string KEY_INVOICE_LAYOUT = 'invoice_layout_html';
    public const string KEY_INFRA_MONITORING = 'infrastructure_monitoring';
    public const string KEY_INFRA_MONITORING_STATE = 'infrastructure_monitoring_state';
    public const string KEY_INVOICE_DESIGN = 'invoice_design';
    public const string KEY_BILLING_OPTIONS = 'billing_options';
    public const string KEY_BILLING_LAST_RUN_AT = 'billing_last_run_at';
    public const string KEY_SECURITY_SESSION_IDLE_MINUTES = 'security_session_idle_minutes';
    public const string KEY_SECURITY_SESSION_ABSOLUTE_MINUTES = 'security_session_absolute_minutes';
    public const string KEY_SECURITY_2FA_GLOBAL_REQUIRED = 'security_2fa_required_global';
    public const string KEY_SECURITY_2FA_ADMIN_REQUIRED = 'security_2fa_required_admin';
    public const string KEY_SECURITY_2FA_RESELLER_REQUIRED = 'security_2fa_required_reseller';
    public const string KEY_SECURITY_2FA_CUSTOMER_REQUIRED = 'security_2fa_required_customer';
    public const string KEY_CMS_MAINTENANCE_ENABLED = 'cms_maintenance_enabled';
    public const string KEY_CMS_MAINTENANCE_MESSAGE = 'cms_maintenance_message';
    public const string KEY_CMS_MAINTENANCE_GRAPHIC = 'cms_maintenance_graphic';
    public const string KEY_CMS_MAINTENANCE_ALLOWLIST = 'cms_maintenance_allowlist';
    public const string KEY_CMS_MAINTENANCE_STARTS_AT = 'cms_maintenance_starts_at';
    public const string KEY_CMS_MAINTENANCE_ENDS_AT = 'cms_maintenance_ends_at';
    public const string KEY_AGENT_REGISTRATION_TOKEN = 'agent_registration_token';
    public const string KEY_REGISTRATION_ENABLED = 'registration_enabled';
    public const string KEY_REGISTRATION_EMAIL_VERIFICATION_REQUIRED = 'registration_email_verification_required';
    public const string KEY_ADMIN_MANUAL_EMAIL_CONFIRMATION_ENABLED = 'admin_manual_email_confirmation_enabled';
    public const string KEY_ANTI_ABUSE_ENABLE_POW_CONTACT = 'anti_abuse_enable_pow_contact';
    public const string KEY_ANTI_ABUSE_ENABLE_POW_REGISTRATION = 'anti_abuse_enable_pow_registration';
    public const string KEY_ANTI_ABUSE_ENABLE_CAPTCHA_REGISTRATION = 'anti_abuse_enable_captcha_registration';
    public const string KEY_ANTI_ABUSE_ENABLE_CAPTCHA_CONTACT = 'anti_abuse_enable_captcha_contact';
    public const string KEY_ANTI_ABUSE_MIN_SUBMIT_SECONDS = 'anti_abuse_min_submit_seconds';
    public const string KEY_ANTI_ABUSE_POW_DIFFICULTY = 'anti_abuse_pow_difficulty';
    public const string KEY_ANTI_ABUSE_DAILY_IP_LIMIT = 'anti_abuse_daily_ip_limit';
    public const string KEY_BACKUP_DEFAULT_TARGET_ID = 'backup_default_target_id';
    public const string KEY_BACKUP_DEFAULT_RETENTION_COUNT = 'backup_default_retention_count';
    public const string KEY_BACKUP_DEFAULT_RETENTION_AGE_DAYS = 'backup_default_retention_age_days';
    public const string KEY_BACKUP_DEFAULT_COMPRESSION = 'backup_default_compression';
    public const string KEY_BACKUP_STOP_BEFORE = 'backup_stop_before';
    public const string KEY_BACKUP_MAX_SIZE_BYTES = 'backup_max_size_bytes';
    public const string KEY_BACKUP_WEBDAV_VERIFY_TLS = 'backup_webdav_verify_tls';
    public const string KEY_WEBSPACE_DEFAULT_PHP_VERSION = 'webspace_default_php_version';
    public const string KEY_WEBSPACE_DEFAULT_DISK_MB = 'webspace_default_disk_mb';
    public const string KEY_WEBSPACE_DEFAULT_TRAFFIC_MB = 'webspace_default_traffic_mb';
    public const string KEY_METRICS_RETENTION_DAYS = 'metrics_retention_days';
    public const string KEY_METRICS_INSTANCE_RETENTION_DAYS = 'metrics_instance_retention_days';
    public const string KEY_VOICE_PROBE_CACHE_SECONDS = 'voice_probe_cache_seconds';
    public const string KEY_VOICE_PROBE_COOLDOWN_SECONDS = 'voice_probe_cooldown_seconds';
    public const string KEY_SECURITY_MAX_CONCURRENT_SESSIONS = 'security_max_concurrent_sessions';
    public const string KEY_PRIVACY_GDPR_JOBS_ENABLED = 'privacy_gdpr_jobs_enabled';
    public const string KEY_PRIVACY_GDPR_JOBS_INTERVAL = 'privacy_gdpr_jobs_interval';
    public const string KEY_PRIVACY_GDPR_LAST_RUN_AT = 'privacy_gdpr_last_run_at';
    public const string KEY_PRIVACY_GDPR_LAST_STATUS = 'privacy_gdpr_last_status';
    public const string KEY_PRIVACY_GDPR_LAST_ERROR = 'privacy_gdpr_last_error';
    public const string KEY_DATABASE_LOGGING_STORE_ROUTINE = 'database_logging_store_routine';
    public const string KEY_ACTIVITY_LOG_MODE = 'activity_log_mode';
    public const string KEY_JOB_HISTORY_MODE = 'job_history_mode';
    public const string KEY_DATABASE_LOGGING_ROUTINE_RETENTION_DAYS = 'database_logging_routine_retention_days';
    public const string KEY_DATABASE_LOGGING_ERROR_RETENTION_DAYS = 'database_logging_error_retention_days';
    public const string KEY_SCHEDULER_LAST_HEARTBEAT_AT = 'scheduler_last_heartbeat_at';
    public const string KEY_SCHEDULER_LAST_HEARTBEAT_STATUS = 'scheduler_last_heartbeat_status';
    public const string KEY_MINECRAFT_JAVA_BINARY_8 = 'minecraft_java_binary_8';
    public const string KEY_MINECRAFT_JAVA_BINARY_16 = 'minecraft_java_binary_16';
    public const string KEY_MINECRAFT_JAVA_BINARY_17 = 'minecraft_java_binary_17';
    public const string KEY_MINECRAFT_JAVA_BINARY_21 = 'minecraft_java_binary_21';
    public const string KEY_MINECRAFT_JAVA_BINARY_25 = 'minecraft_java_binary_25';
    public const string KEY_MINECRAFT_AUTO_INSTALL_JAVA = 'minecraft_auto_install_java';

    private const string DEFAULT_INVOICE_LAYOUT = <<<'TWIG'
<div style="font-family: DejaVu Sans, sans-serif; color: #18212f;">
  <h1>{{ company.name }}</h1>
  <p>{{ company.address|nl2br }}<br>{{ company.email }}<br>{{ labels.vat_id }}: {{ company.vat_id }}</p>
  <hr>
  <h2>{{ labels.invoice }} {{ invoice.number }}</h2>
  <p>{{ labels.date }}: {{ invoice.created_at|date(date_format) }} · {{ labels.due_date }}: {{ invoice.due_date|date(date_format) }}</p>
  {% if invoice.status == 'cancelled' %}<p><strong>{{ labels.cancelled }}</strong>: {{ invoice.cancellation_reason }}</p>{% endif %}
  <h3>{{ labels.bill_to }}</h3>
  <p>{{ customer.name }}<br>{{ customer.address }}<br>{{ customer.postal }} {{ customer.city }}<br>{{ customer.country }}<br>{{ customer.email }}<br>{{ customer.vat_id }}</p>
  <table style="width:100%;border-collapse:collapse;margin-top:25px;">
    <thead><tr><th style="text-align:left;border-bottom:1px solid #aaa;">{{ labels.description }}</th><th style="text-align:right;border-bottom:1px solid #aaa;">{{ labels.net }}</th></tr></thead>
    <tbody><tr><td style="padding:12px 0;">{{ invoice.description|nl2br }}</td><td style="text-align:right;">{{ (invoice.net_cents / 100)|number_format(2, decimal_separator, thousands_separator) }} {{ invoice.currency }}</td></tr></tbody>
  </table>
  <div style="text-align:right;margin-top:20px;">
    <p>{{ labels.tax }} ({{ (invoice.tax_rate_bps / 100)|number_format(2, decimal_separator, thousands_separator) }}%): {{ (invoice.tax_cents / 100)|number_format(2, decimal_separator, thousands_separator) }} {{ invoice.currency }}</p>
    <p><strong>{{ labels.total }}: {{ (invoice.amount_total / 100)|number_format(2, decimal_separator, thousands_separator) }} {{ invoice.currency }}</strong></p>
    <p>{{ labels.outstanding }}: {{ (invoice.amount_due / 100)|number_format(2, decimal_separator, thousands_separator) }} {{ invoice.currency }}</p>
  </div>
  <p>{{ invoice.tax_notice }}</p>
  <hr><p style="font-size:9pt;">{{ company.footer|nl2br }}</p>
</div>
TWIG;

    private const array DEFAULTS = [
        self::KEY_SITE_TITLE => 'Easy-Wi NextGen',
        self::KEY_BRANDING_NAME => 'Easy-Wi NextGen',
        self::KEY_BRANDING_LOGO_URL => null,
        self::KEY_SUPPORT_EMAIL => null,
        self::KEY_MAIL_FROM_NAME => null,
        self::KEY_MAIL_FROM_ADDRESS => null,
        self::KEY_MAIL_REPLY_TO => null,
        self::KEY_MAIL_DEFAULT_LOCALE => 'en',
        self::KEY_MAILER_DSN => null,
        self::KEY_MAILER_VERIFY_TLS => true,
        self::KEY_MAIL_ENABLED => true,
        self::KEY_MAIL_BACKEND => 'local',
        self::KEY_GAMESERVER_DEFAULT_SLOTS => 16,
        self::KEY_GAMESERVER_MIN_SLOTS => 1,
        self::KEY_GAMESERVER_MAX_SLOTS => 128,
        self::KEY_GAMESERVER_SHOW_PORT_RANGE => true,
        self::KEY_GAMESERVER_ALLOW_START_STOP => true,
        self::KEY_GAMESERVER_DEPOT_CHECK_ENABLED => true,
        self::KEY_GAMESERVER_DEPOT_CHECK_TIME => self::DEFAULT_GAMESERVER_DEPOT_CHECK_TIME,
        self::KEY_GAMESERVER_DEPOT_AUTO_APPLY => false,
        self::KEY_CUSTOMER_DATA_MANAGER_ENABLED => true,
        self::KEY_CUSTOMER_FILE_PUSH_ENABLED => true,
        self::KEY_CUSTOMER_CONSOLE_LABEL => null,
        self::KEY_CUSTOMER_CONSOLE_ALLOWED_COMMANDS => null,
        self::KEY_CUSTOMER_LOGS_LABEL => null,
        self::KEY_INSTANCE_BASE_DIR => '/home',
        self::KEY_SFTP_HOST => null,
        self::KEY_SFTP_PORT => 22,
        self::KEY_SFTP_USERNAME => null,
        self::KEY_SFTP_PASSWORD => null,
        self::KEY_SFTP_PRIVATE_KEY => null,
        self::KEY_SFTP_PRIVATE_KEY_PATH => null,
        self::KEY_SFTP_PRIVATE_KEY_PASSPHRASE => null,
        self::KEY_INVOICE_LAYOUT => self::DEFAULT_INVOICE_LAYOUT,
        self::KEY_INVOICE_DESIGN => [],
        self::KEY_INFRA_MONITORING => [],
        self::KEY_INFRA_MONITORING_STATE => [],
        self::KEY_BILLING_OPTIONS => [],
        self::KEY_BILLING_LAST_RUN_AT => null,
        self::KEY_SECURITY_SESSION_IDLE_MINUTES => 30,
        self::KEY_SECURITY_SESSION_ABSOLUTE_MINUTES => 720,
        self::KEY_SECURITY_2FA_GLOBAL_REQUIRED => false,
        self::KEY_SECURITY_2FA_ADMIN_REQUIRED => true,
        self::KEY_SECURITY_2FA_RESELLER_REQUIRED => false,
        self::KEY_SECURITY_2FA_CUSTOMER_REQUIRED => false,
        self::KEY_CMS_MAINTENANCE_ENABLED => false,
        self::KEY_CMS_MAINTENANCE_MESSAGE => null,
        self::KEY_CMS_MAINTENANCE_GRAPHIC => null,
        self::KEY_CMS_MAINTENANCE_ALLOWLIST => null,
        self::KEY_CMS_MAINTENANCE_STARTS_AT => null,
        self::KEY_CMS_MAINTENANCE_ENDS_AT => null,
        self::KEY_AGENT_REGISTRATION_TOKEN => null,
        self::KEY_REGISTRATION_ENABLED => false,
        self::KEY_REGISTRATION_EMAIL_VERIFICATION_REQUIRED => true,
        self::KEY_ADMIN_MANUAL_EMAIL_CONFIRMATION_ENABLED => true,
        self::KEY_ANTI_ABUSE_ENABLE_POW_CONTACT => true,
        self::KEY_ANTI_ABUSE_ENABLE_POW_REGISTRATION => true,
        self::KEY_ANTI_ABUSE_ENABLE_CAPTCHA_REGISTRATION => false,
        self::KEY_ANTI_ABUSE_ENABLE_CAPTCHA_CONTACT => true,
        self::KEY_ANTI_ABUSE_MIN_SUBMIT_SECONDS => 2,
        self::KEY_ANTI_ABUSE_POW_DIFFICULTY => 4,
        self::KEY_ANTI_ABUSE_DAILY_IP_LIMIT => 20,
        self::KEY_BACKUP_DEFAULT_TARGET_ID => null,
        self::KEY_BACKUP_DEFAULT_RETENTION_COUNT => 7,
        self::KEY_BACKUP_DEFAULT_RETENTION_AGE_DAYS => 30,
        self::KEY_BACKUP_DEFAULT_COMPRESSION => 'gzip',
        self::KEY_BACKUP_STOP_BEFORE => false,
        self::KEY_BACKUP_MAX_SIZE_BYTES => null,
        self::KEY_BACKUP_WEBDAV_VERIFY_TLS => true,
        self::KEY_WEBSPACE_DEFAULT_PHP_VERSION => '8.3',
        self::KEY_WEBSPACE_DEFAULT_DISK_MB => 2048,
        self::KEY_WEBSPACE_DEFAULT_TRAFFIC_MB => 10240,
        self::KEY_METRICS_RETENTION_DAYS => 30,
        self::KEY_METRICS_INSTANCE_RETENTION_DAYS => 1,
        self::KEY_VOICE_PROBE_CACHE_SECONDS => 45,
        self::KEY_VOICE_PROBE_COOLDOWN_SECONDS => 10,
        self::KEY_SECURITY_MAX_CONCURRENT_SESSIONS => 5,
        self::KEY_PRIVACY_GDPR_JOBS_ENABLED => false,
        self::KEY_PRIVACY_GDPR_JOBS_INTERVAL => '0 3 * * *',
        self::KEY_PRIVACY_GDPR_LAST_RUN_AT => null,
        self::KEY_PRIVACY_GDPR_LAST_STATUS => null,
        self::KEY_PRIVACY_GDPR_LAST_ERROR => null,
        self::KEY_DATABASE_LOGGING_STORE_ROUTINE => false,
        self::KEY_ACTIVITY_LOG_MODE => ActivityLogMode::All->value,
        self::KEY_JOB_HISTORY_MODE => 'all',
        self::KEY_DATABASE_LOGGING_ROUTINE_RETENTION_DAYS => 30,
        self::KEY_DATABASE_LOGGING_ERROR_RETENTION_DAYS => 180,
        self::KEY_SCHEDULER_LAST_HEARTBEAT_AT => null,
        self::KEY_SCHEDULER_LAST_HEARTBEAT_STATUS => null,
        self::KEY_MINECRAFT_JAVA_BINARY_8 => 'java8',
        self::KEY_MINECRAFT_JAVA_BINARY_16 => 'java16',
        self::KEY_MINECRAFT_JAVA_BINARY_17 => 'java17',
        self::KEY_MINECRAFT_JAVA_BINARY_21 => 'java21',
        self::KEY_MINECRAFT_JAVA_BINARY_25 => 'java25',
        self::KEY_MINECRAFT_AUTO_INSTALL_JAVA => true,
    ];

    private const array SECRET_KEYS = [
        self::KEY_SFTP_PASSWORD,
        self::KEY_SFTP_PRIVATE_KEY,
        self::KEY_SFTP_PRIVATE_KEY_PASSPHRASE,
        self::KEY_AGENT_REGISTRATION_TOKEN,
        self::KEY_MAILER_DSN,
    ];

    private const array RESET_ON_DECRYPT_FAILURE_KEYS = [
        self::KEY_SFTP_PASSWORD,
        self::KEY_SFTP_PRIVATE_KEY,
        self::KEY_SFTP_PRIVATE_KEY_PASSPHRASE,
    ];

    /** @var Settings|null */
    private ?array $cachedSettings = null;
    private ?ActivityLogMode $cachedActivityLogMode = null;

    public function __construct(
        private readonly AppSettingRepository $repository,
        private readonly EntityManagerInterface $entityManager,
        private readonly EncryptionServiceInterface $encryptionService,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return Settings
     */
    #[\Override]
    public function getSettings(): array
    {
        if ($this->cachedSettings !== null) {
            return $this->cachedSettings;
        }

        $settings = self::DEFAULTS;
        $keysToReset = [];

        try {
            foreach ($this->repository->findAll() as $setting) {
                $key = $setting->getSettingKey();
                $settings[$key] = self::settingValue($this->decryptSetting($key, $setting->getValue(), $keysToReset));
            }

            if ($keysToReset !== []) {
                $this->resetCorruptedSecrets($keysToReset);
            }
        } catch (\Throwable) {
            $this->cachedSettings = $this->normalizeSettings($settings);
            return $this->cachedSettings;
        }

        $this->cachedSettings = $this->normalizeSettings($settings);

        return $this->cachedSettings;
    }

    #[\Override]
    public function getActivityLogMode(): ActivityLogMode
    {
        if ($this->cachedSettings !== null) {
            return ActivityLogMode::fromSetting($this->cachedSettings[self::KEY_ACTIVITY_LOG_MODE] ?? null);
        }

        if ($this->cachedActivityLogMode === null) {
            try {
                $setting = $this->repository->find(self::KEY_ACTIVITY_LOG_MODE);
                $this->cachedActivityLogMode = ActivityLogMode::fromSetting($setting?->getValue());
            } catch (\Exception) {
                $this->cachedActivityLogMode = ActivityLogMode::All;
            }
        }

        return $this->cachedActivityLogMode;
    }

    #[\Override]
    public function reset(): void
    {
        $this->cachedSettings = null;
        $this->cachedActivityLogMode = null;
        // Re-read settings changed by another request without detaching jobs or
        // domain entities that the next scheduler pass still needs to process.
        foreach ($this->entityManager->getUnitOfWork()->getIdentityMap()[AppSetting::class] ?? [] as $setting) {
            $this->entityManager->detach($setting);
        }
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return Settings
     */
    #[\Override]
    public function updateSettings(array $input, bool $preserveSecrets = true): array
    {
        $current = $this->getSettings();
        $merged = $current;
        $requestedKeys = [];

        foreach (array_keys(self::DEFAULTS) as $key) {
            if (!array_key_exists($key, $input)) {
                continue;
            }

            $value = self::settingValue($input[$key]);
            if ($preserveSecrets && in_array($key, self::SECRET_KEYS, true)) {
                if (is_string($value) && trim($value) === '') {
                    continue;
                }
            }

            if ($key === self::KEY_INSTANCE_BASE_DIR && is_string($value) && trim($value) !== '') {
                $value = InstanceBaseDirectory::normalize($value);
            }

            $merged[$key] = self::settingValue($value);
            $requestedKeys[$key] = true;
        }

        $normalized = $this->normalizeSettings($merged);
        $changed = [];
        foreach ($normalized as $key => $value) {
            if (isset($requestedKeys[$key]) || ($current[$key] ?? null) !== $value) {
                $changed[$key] = $value;
            }
        }
        $this->persistSettings($changed);
        $this->cachedSettings = $normalized;

        return $normalized;
    }

    /**
     * Persistiert alle bekannten Default-Keys idempotent in die Datenbank (SoT).
     */
    #[\Override]
    public function ensureRuntimeDefaultsPersisted(): void
    {
        $settings = $this->getSettings();
        $token = $settings[self::KEY_AGENT_REGISTRATION_TOKEN] ?? null;
        if (!is_string($token) || trim($token) === '') {
            $settings[self::KEY_AGENT_REGISTRATION_TOKEN] = bin2hex(random_bytes(32));
        }

        $this->persistSettings($settings);
        $this->cachedSettings = $settings;
    }

    #[\Override]
    public function getSiteTitle(): string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_SITE_TITLE] ?? null;

        return is_string($value) && $value !== '' ? $value : self::DEFAULTS[self::KEY_SITE_TITLE];
    }

    #[\Override]
    public function getBrandingName(): string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_BRANDING_NAME] ?? null;

        return is_string($value) && $value !== '' ? $value : $this->getSiteTitle();
    }

    #[\Override]
    public function getSupportEmail(): ?string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_SUPPORT_EMAIL] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        $fallback = $this->getMailFromAddress();
        return $fallback !== '' ? $fallback : null;
    }

    #[\Override]
    public function getMailFromName(): string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_MAIL_FROM_NAME] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        $env = $_ENV['MAIL_FROM_NAME'] ?? $_SERVER['MAIL_FROM_NAME'] ?? null;
        if (is_string($env) && $env !== '') {
            return $env;
        }

        return self::DEFAULTS[self::KEY_SITE_TITLE];
    }

    #[\Override]
    public function getMailFromAddress(): string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_MAIL_FROM_ADDRESS] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        $env = $_ENV['MAIL_FROM_ADDRESS'] ?? $_SERVER['MAIL_FROM_ADDRESS'] ?? null;
        if (is_string($env) && $env !== '') {
            return $env;
        }

        return 'no-reply@example.com';
    }

    #[\Override]
    public function getMailReplyTo(): ?string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_MAIL_REPLY_TO] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        $env = $_ENV['MAIL_REPLY_TO'] ?? $_SERVER['MAIL_REPLY_TO'] ?? null;
        if (is_string($env) && $env !== '') {
            return $env;
        }

        return null;
    }

    #[\Override]
    public function getMailDefaultLocale(): string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_MAIL_DEFAULT_LOCALE] ?? null;

        if (is_string($value) && in_array($value, ['de', 'en'], true)) {
            return $value;
        }

        return self::DEFAULTS[self::KEY_MAIL_DEFAULT_LOCALE];
    }

    #[\Override]
    public function getAgentRegistrationToken(): string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_AGENT_REGISTRATION_TOKEN] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        $env = $_ENV['AGENT_REGISTRATION_TOKEN'] ?? $_SERVER['AGENT_REGISTRATION_TOKEN'] ?? null;
        if (is_string($env) && $env !== '') {
            return $env;
        }

        $this->ensureRuntimeDefaultsPersisted();

        $settings = $this->getSettings();
        $value = $settings[self::KEY_AGENT_REGISTRATION_TOKEN] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        throw new \RuntimeException('Agent registration token could not be initialized.');
    }

    #[\Override]
    public function hasAgentRegistrationTokenInDb(): bool
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_AGENT_REGISTRATION_TOKEN] ?? null;

        return is_string($value) && trim($value) !== '';
    }

    #[\Override]
    public function getAgentRegistrationTokenMasked(): string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_AGENT_REGISTRATION_TOKEN] ?? null;

        if (!is_string($value) || $value === '') {
            return 'not set';
        }

        if (strlen($value) <= 8) {
            return 'set';
        }

        return substr($value, 0, 4) . '…' . substr($value, -4);
    }

    #[\Override]
    public function rotateAgentRegistrationToken(): void
    {
        $this->updateSettings([
            self::KEY_AGENT_REGISTRATION_TOKEN => bin2hex(random_bytes(32)),
        ], false);
    }

    #[\Override]
    public function getGameserverDefaultSlots(): int
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_GAMESERVER_DEFAULT_SLOTS] ?? self::DEFAULTS[self::KEY_GAMESERVER_DEFAULT_SLOTS];

        return is_numeric($value) ? max(1, (int) $value) : self::DEFAULTS[self::KEY_GAMESERVER_DEFAULT_SLOTS];
    }

    #[\Override]
    public function getGameserverMinSlots(): int
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_GAMESERVER_MIN_SLOTS] ?? self::DEFAULTS[self::KEY_GAMESERVER_MIN_SLOTS];

        return is_numeric($value) ? max(1, (int) $value) : self::DEFAULTS[self::KEY_GAMESERVER_MIN_SLOTS];
    }

    #[\Override]
    public function getGameserverMaxSlots(): int
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_GAMESERVER_MAX_SLOTS] ?? self::DEFAULTS[self::KEY_GAMESERVER_MAX_SLOTS];

        return is_numeric($value) ? max(1, (int) $value) : self::DEFAULTS[self::KEY_GAMESERVER_MAX_SLOTS];
    }

    #[\Override]
    public function isGameserverStartStopAllowed(): bool
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_GAMESERVER_ALLOW_START_STOP] ?? self::DEFAULTS[self::KEY_GAMESERVER_ALLOW_START_STOP];

        return (bool) $value;
    }

    #[\Override]
    public function isCustomerDataManagerEnabled(): bool
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_CUSTOMER_DATA_MANAGER_ENABLED] ?? self::DEFAULTS[self::KEY_CUSTOMER_DATA_MANAGER_ENABLED];

        return (bool) $value;
    }

    #[\Override]
    public function isCustomerFilePushEnabled(): bool
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_CUSTOMER_FILE_PUSH_ENABLED] ?? self::DEFAULTS[self::KEY_CUSTOMER_FILE_PUSH_ENABLED];

        return (bool) $value;
    }

    #[\Override]
    public function getCustomerConsoleLabel(): ?string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_CUSTOMER_CONSOLE_LABEL] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return string[]
     */
    #[\Override]
    public function getCustomerConsoleAllowedCommands(): array
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_CUSTOMER_CONSOLE_ALLOWED_COMMANDS] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return [];
        }

        $parts = preg_split('/[\r\n,]+/', $value);
        if ($parts === false) {
            return [];
        }

        return array_values(array_filter(array_map('trim', $parts), static fn (string $entry) => $entry !== ''));
    }

    #[\Override]
    public function getInstanceBaseDir(): string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_INSTANCE_BASE_DIR] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        $env = $_ENV['EASYWI_INSTANCE_BASE_DIR'] ?? $_SERVER['EASYWI_INSTANCE_BASE_DIR'] ?? null;
        if (is_string($env) && $env !== '') {
            return $env;
        }

        return self::DEFAULTS[self::KEY_INSTANCE_BASE_DIR];
    }

    #[\Override]
    public function getSftpHost(): ?string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_SFTP_HOST] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }

    #[\Override]
    public function getSftpPort(): int
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_SFTP_PORT] ?? null;

        if (is_numeric($value)) {
            return max(1, (int) $value);
        }

        return self::DEFAULTS[self::KEY_SFTP_PORT];
    }

    #[\Override]
    public function getSftpUsername(): ?string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_SFTP_USERNAME] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }

    #[\Override]
    public function getSftpPassword(): ?string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_SFTP_PASSWORD] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }

    #[\Override]
    public function getSftpPrivateKey(): ?string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_SFTP_PRIVATE_KEY] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }

    #[\Override]
    public function getSftpPrivateKeyPath(): ?string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_SFTP_PRIVATE_KEY_PATH] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }

    #[\Override]
    public function getInvoiceLayout(): string
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_INVOICE_LAYOUT] ?? null;

        if (is_string($value) && $value !== '' && $value !== self::DEFAULT_INVOICE_LAYOUT) {
            return $value;
        }

        return \App\Module\Core\Application\Billing\InvoiceDesign::layout(\App\Module\Core\Application\Billing\InvoiceDesign::defaults());
    }

    #[\Override]
    public function getSessionIdleTimeoutMinutes(): int
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_SECURITY_SESSION_IDLE_MINUTES] ?? self::DEFAULTS[self::KEY_SECURITY_SESSION_IDLE_MINUTES];

        return is_numeric($value) ? max(5, (int) $value) : self::DEFAULTS[self::KEY_SECURITY_SESSION_IDLE_MINUTES];
    }

    #[\Override]
    public function getSessionAbsoluteTimeoutMinutes(): int
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_SECURITY_SESSION_ABSOLUTE_MINUTES] ?? self::DEFAULTS[self::KEY_SECURITY_SESSION_ABSOLUTE_MINUTES];

        return is_numeric($value) ? max(15, (int) $value) : self::DEFAULTS[self::KEY_SECURITY_SESSION_ABSOLUTE_MINUTES];
    }

    #[\Override]
    public function getMaxConcurrentSessions(): int
    {
        $settings = $this->getSettings();
        $value = $settings[self::KEY_SECURITY_MAX_CONCURRENT_SESSIONS] ?? self::DEFAULTS[self::KEY_SECURITY_MAX_CONCURRENT_SESSIONS];

        return is_numeric($value) ? max(0, (int) $value) : self::DEFAULTS[self::KEY_SECURITY_MAX_CONCURRENT_SESSIONS];
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @return Settings
     */
    private function normalizeSettings(array $settings): array
    {
        $normalized = [];

        foreach (self::DEFAULTS as $key => $default) {
            $value = self::settingValue($settings[$key] ?? $default);

            if (is_string($value)) {
                $value = trim($value);
                if ($value === '') {
                    $value = null;
                }
            }

            if ($key === self::KEY_INSTANCE_BASE_DIR) {
                $value = is_string($value) && $value !== '' ? $value : self::DEFAULTS[self::KEY_INSTANCE_BASE_DIR];
            }

            if ($key === self::KEY_SFTP_PORT) {
                $value = is_numeric($value) ? max(1, (int) $value) : self::DEFAULTS[self::KEY_SFTP_PORT];
            }

            if (in_array($key, [
                self::KEY_GAMESERVER_DEFAULT_SLOTS,
                self::KEY_GAMESERVER_MIN_SLOTS,
                self::KEY_GAMESERVER_MAX_SLOTS,
            ], true)) {
                $value = is_numeric($value) ? max(1, (int) $value) : $default;
            }

            if (in_array($key, [
                self::KEY_GAMESERVER_SHOW_PORT_RANGE,
                self::KEY_GAMESERVER_ALLOW_START_STOP,
                self::KEY_CUSTOMER_DATA_MANAGER_ENABLED,
                self::KEY_CUSTOMER_FILE_PUSH_ENABLED,
                self::KEY_SECURITY_2FA_GLOBAL_REQUIRED,
                self::KEY_SECURITY_2FA_ADMIN_REQUIRED,
                self::KEY_SECURITY_2FA_RESELLER_REQUIRED,
                self::KEY_SECURITY_2FA_CUSTOMER_REQUIRED,
                self::KEY_CMS_MAINTENANCE_ENABLED,
                self::KEY_REGISTRATION_ENABLED,
                self::KEY_ANTI_ABUSE_ENABLE_POW_CONTACT,
                self::KEY_ANTI_ABUSE_ENABLE_POW_REGISTRATION,
                self::KEY_ANTI_ABUSE_ENABLE_CAPTCHA_REGISTRATION,
                self::KEY_ANTI_ABUSE_ENABLE_CAPTCHA_CONTACT,
                self::KEY_MAILER_VERIFY_TLS,
                self::KEY_MAIL_ENABLED,
                self::KEY_PRIVACY_GDPR_JOBS_ENABLED,
                self::KEY_DATABASE_LOGGING_STORE_ROUTINE,
            ], true)) {
                $value = (bool) $value;
            }

            if (in_array($key, [self::KEY_GAMESERVER_DEPOT_CHECK_ENABLED, self::KEY_GAMESERVER_DEPOT_AUTO_APPLY,
                self::KEY_REGISTRATION_EMAIL_VERIFICATION_REQUIRED, self::KEY_ADMIN_MANUAL_EMAIL_CONFIRMATION_ENABLED], true)) {
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
            }

            if ($key === self::KEY_GAMESERVER_DEPOT_CHECK_TIME) {
                $value = is_string($value) && preg_match(self::GAMESERVER_DEPOT_CHECK_TIME_PATTERN, $value) === 1 ? $value : $default;
            }

            if ($key === self::KEY_MAIL_BACKEND) {
                $value = MailBackend::normalize($value)->value;
            }

            if ($key === self::KEY_ACTIVITY_LOG_MODE) {
                $value = ActivityLogMode::fromSetting($value)->value;
            }

            if ($key === self::KEY_JOB_HISTORY_MODE) {
                $value = in_array($value, ['all', 'customers', 'errors'], true) ? $value : 'all';
            }

            if ($key === self::KEY_MAIL_DEFAULT_LOCALE) {
                $value = is_string($value) && in_array($value, ['de', 'en'], true)
                    ? $value
                    : self::DEFAULTS[self::KEY_MAIL_DEFAULT_LOCALE];
            }

            if ($key === self::KEY_SECURITY_SESSION_IDLE_MINUTES) {
                $value = is_numeric($value) ? max(5, (int) $value) : self::DEFAULTS[self::KEY_SECURITY_SESSION_IDLE_MINUTES];
            }

            if ($key === self::KEY_SECURITY_SESSION_ABSOLUTE_MINUTES) {
                $value = is_numeric($value) ? max(15, (int) $value) : self::DEFAULTS[self::KEY_SECURITY_SESSION_ABSOLUTE_MINUTES];
            }

            if ($key === self::KEY_ANTI_ABUSE_MIN_SUBMIT_SECONDS) {
                $value = is_numeric($value) ? max(1, (int) $value) : self::DEFAULTS[self::KEY_ANTI_ABUSE_MIN_SUBMIT_SECONDS];
            }

            if ($key === self::KEY_ANTI_ABUSE_POW_DIFFICULTY) {
                $value = is_numeric($value) ? max(0, min(6, (int) $value)) : self::DEFAULTS[self::KEY_ANTI_ABUSE_POW_DIFFICULTY];
            }

            if ($key === self::KEY_ANTI_ABUSE_DAILY_IP_LIMIT) {
                $value = is_numeric($value) ? max(1, (int) $value) : self::DEFAULTS[self::KEY_ANTI_ABUSE_DAILY_IP_LIMIT];
            }

            if (in_array($key, [
                self::KEY_WEBSPACE_DEFAULT_DISK_MB,
                self::KEY_WEBSPACE_DEFAULT_TRAFFIC_MB,
                self::KEY_METRICS_RETENTION_DAYS,
                self::KEY_METRICS_INSTANCE_RETENTION_DAYS,
                self::KEY_VOICE_PROBE_CACHE_SECONDS,
                self::KEY_VOICE_PROBE_COOLDOWN_SECONDS,
                self::KEY_DATABASE_LOGGING_ROUTINE_RETENTION_DAYS,
                self::KEY_DATABASE_LOGGING_ERROR_RETENTION_DAYS,
            ], true)) {
                $value = is_numeric($value) ? max(1, (int) $value) : self::DEFAULTS[$key];
            }

            if ($key === self::KEY_SECURITY_MAX_CONCURRENT_SESSIONS) {
                $value = is_numeric($value) ? max(0, (int) $value) : self::DEFAULTS[self::KEY_SECURITY_MAX_CONCURRENT_SESSIONS];
            }

            if ($key === self::KEY_PRIVACY_GDPR_JOBS_INTERVAL) {
                $value = is_string($value) && $value !== '' ? $value : self::DEFAULTS[self::KEY_PRIVACY_GDPR_JOBS_INTERVAL];
            }

            $normalized[$key] = $value;
        }

        $mailFromNameEnv = $_ENV['MAIL_FROM_NAME'] ?? $_SERVER['MAIL_FROM_NAME'] ?? null;
        $mailFromAddressEnv = $_ENV['MAIL_FROM_ADDRESS'] ?? $_SERVER['MAIL_FROM_ADDRESS'] ?? null;
        $mailReplyToEnv = $_ENV['MAIL_REPLY_TO'] ?? $_SERVER['MAIL_REPLY_TO'] ?? null;

        if ($normalized[self::KEY_MAIL_FROM_NAME] === null && is_string($mailFromNameEnv) && $mailFromNameEnv !== '') {
            $normalized[self::KEY_MAIL_FROM_NAME] = $mailFromNameEnv;
        }
        if ($normalized[self::KEY_MAIL_FROM_ADDRESS] === null && is_string($mailFromAddressEnv) && $mailFromAddressEnv !== '') {
            $normalized[self::KEY_MAIL_FROM_ADDRESS] = $mailFromAddressEnv;
        }
        if ($normalized[self::KEY_MAIL_REPLY_TO] === null && is_string($mailReplyToEnv) && $mailReplyToEnv !== '') {
            $normalized[self::KEY_MAIL_REPLY_TO] = $mailReplyToEnv;
        }
        if ($normalized[self::KEY_SUPPORT_EMAIL] === null && is_string($normalized[self::KEY_MAIL_FROM_ADDRESS] ?? null)) {
            $normalized[self::KEY_SUPPORT_EMAIL] = $normalized[self::KEY_MAIL_FROM_ADDRESS];
        }

        $minSlots = $normalized[self::KEY_GAMESERVER_MIN_SLOTS];
        $maxSlots = $normalized[self::KEY_GAMESERVER_MAX_SLOTS];
        if ($minSlots > $maxSlots) {
            $normalized[self::KEY_GAMESERVER_MIN_SLOTS] = $maxSlots;
            $minSlots = $maxSlots;
        }
        if ($normalized[self::KEY_GAMESERVER_DEFAULT_SLOTS] < $minSlots) {
            $normalized[self::KEY_GAMESERVER_DEFAULT_SLOTS] = $minSlots;
        }
        if ($normalized[self::KEY_GAMESERVER_DEFAULT_SLOTS] > $maxSlots) {
            $normalized[self::KEY_GAMESERVER_DEFAULT_SLOTS] = $maxSlots;
        }

        return $normalized;
    }

    #[\Override]
    public function isRegistrationEnabled(): bool
    {
        return (bool) ($this->getSettings()[self::KEY_REGISTRATION_ENABLED] ?? false);
    }

    #[\Override]
    public function isAntiAbusePowEnabledForContact(): bool
    {
        return (bool) ($this->getSettings()[self::KEY_ANTI_ABUSE_ENABLE_POW_CONTACT] ?? true);
    }

    #[\Override]
    public function isAntiAbusePowEnabledForRegistration(): bool
    {
        return (bool) ($this->getSettings()[self::KEY_ANTI_ABUSE_ENABLE_POW_REGISTRATION] ?? true);
    }

    #[\Override]
    public function isAntiAbuseCaptchaEnabledForRegistration(): bool
    {
        return (bool) ($this->getSettings()[self::KEY_ANTI_ABUSE_ENABLE_CAPTCHA_REGISTRATION] ?? false);
    }

    #[\Override]
    public function isAntiAbuseCaptchaEnabledForContact(): bool
    {
        return (bool) ($this->getSettings()[self::KEY_ANTI_ABUSE_ENABLE_CAPTCHA_CONTACT] ?? true);
    }

    #[\Override]
    public function getAntiAbuseMinSubmitSeconds(): int
    {
        $value = $this->getSettings()[self::KEY_ANTI_ABUSE_MIN_SUBMIT_SECONDS] ?? 2;

        return is_numeric($value) ? (int) $value : 2;
    }

    #[\Override]
    public function getAntiAbusePowDifficulty(): int
    {
        $value = $this->getSettings()[self::KEY_ANTI_ABUSE_POW_DIFFICULTY] ?? 4;

        return is_numeric($value) ? (int) $value : 4;
    }

    #[\Override]
    public function getAntiAbuseDailyIpLimit(): int
    {
        $value = $this->getSettings()[self::KEY_ANTI_ABUSE_DAILY_IP_LIMIT] ?? 20;

        return is_numeric($value) ? (int) $value : 20;
    }


    #[\Override]
    public function isPrivacyGdprJobsEnabled(): bool
    {
        return (bool) ($this->getSettings()[self::KEY_PRIVACY_GDPR_JOBS_ENABLED] ?? false);
    }

    #[\Override]
    public function getPrivacyGdprJobsInterval(): string
    {
        $value = $this->getSettings()[self::KEY_PRIVACY_GDPR_JOBS_INTERVAL] ?? self::DEFAULTS[self::KEY_PRIVACY_GDPR_JOBS_INTERVAL];

        return is_string($value) && $value !== '' ? $value : self::DEFAULTS[self::KEY_PRIVACY_GDPR_JOBS_INTERVAL];
    }

    #[\Override]
    public function setPrivacyGdprJobsEnabled(bool $enabled): void
    {
        $this->updateSettings([self::KEY_PRIVACY_GDPR_JOBS_ENABLED => $enabled]);
    }

    #[\Override]
    public function markPrivacyGdprJobsRun(string $status, ?string $error = null, ?\DateTimeImmutable $now = null): void
    {
        $now ??= new \DateTimeImmutable();
        $this->updateSettings([
            self::KEY_PRIVACY_GDPR_LAST_RUN_AT => $now->format(DATE_ATOM),
            self::KEY_PRIVACY_GDPR_LAST_STATUS => $status,
            self::KEY_PRIVACY_GDPR_LAST_ERROR => $error,
        ]);
    }

    #[\Override]
    public function shouldStoreRoutineDatabaseLogs(): bool
    {
        return (bool) ($this->getSettings()[self::KEY_DATABASE_LOGGING_STORE_ROUTINE] ?? false);
    }

    #[\Override]
    public function getDatabaseLoggingRoutineRetentionDays(): int
    {
        $value = $this->getSettings()[self::KEY_DATABASE_LOGGING_ROUTINE_RETENTION_DAYS] ?? 30;

        return max(1, is_numeric($value) ? (int) $value : 30);
    }

    #[\Override]
    public function markSchedulerHeartbeat(string $status, ?\DateTimeImmutable $now = null): void
    {
        $now ??= new \DateTimeImmutable();
        $this->updateSettings([
            self::KEY_SCHEDULER_LAST_HEARTBEAT_AT => $now->format(DATE_ATOM),
            self::KEY_SCHEDULER_LAST_HEARTBEAT_STATUS => $status,
        ]);
    }

    /**
     * @param Settings $settings
     */
    private function persistSettings(array $settings): void
    {
        foreach ($settings as $key => $value) {
            $value = $this->encryptSetting($key, $value);
            $setting = $this->repository->find($key);
            if ($setting === null) {
                $setting = new AppSetting($key, $value);
                $this->entityManager->persist($setting);
                continue;
            }

            $setting->setValue($value);
        }

        $this->entityManager->flush();
    }

    /**
     * @param array<string, bool> $keysToReset
     */
    private function decryptSetting(string $key, mixed $value, array &$keysToReset): mixed
    {
        if (!in_array($key, self::SECRET_KEYS, true)) {
            return $value;
        }

        if (is_array($value)) {
            try {
                $payload = JsonMap::strings($value);
                if (!isset($payload['key_id'], $payload['nonce'], $payload['ciphertext'])) {
                    throw new \InvalidArgumentException('Encrypted setting payload is incomplete.');
                }
                return $this->encryptionService->decrypt([
                    'key_id' => $payload['key_id'],
                    'nonce' => $payload['nonce'],
                    'ciphertext' => $payload['ciphertext'],
                ]);
            } catch (\Throwable $exception) {
                $this->logger->error('settings.decrypt_failed', [
                    'key' => $key,
                    'exception' => $exception,
                ]);

                if (in_array($key, self::RESET_ON_DECRYPT_FAILURE_KEYS, true)) {
                    $keysToReset[$key] = true;
                }

                return null;
            }
        }

        return is_string($value) ? $value : null;
    }

    /**
     * @param array<string, bool> $keysToReset
     */
    private function resetCorruptedSecrets(array $keysToReset): void
    {
        foreach (array_keys($keysToReset) as $key) {
            $setting = $this->repository->find($key);
            if ($setting === null) {
                continue;
            }

            $setting->setValue(null);
        }

        $this->entityManager->flush();

        $this->logger->warning('settings.decrypt_failed.secret_reset', [
            'keys' => array_keys($keysToReset),
        ]);
    }

    /** @return SettingValue */
    private static function settingValue(mixed $value): null|bool|int|float|string|array
    {
        return is_scalar($value) || is_array($value) || $value === null ? $value : null;
    }

    /**
     * @param SettingValue $value
     * @return SettingValue
     */
    private function encryptSetting(string $key, mixed $value): mixed
    {
        if (!in_array($key, self::SECRET_KEYS, true)) {
            return $value;
        }

        if (is_array($value)) {
            return $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return $this->encryptionService->encrypt($value);
    }
}
