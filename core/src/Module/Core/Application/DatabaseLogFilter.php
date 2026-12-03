<?php

declare(strict_types=1);

namespace App\Module\Core\Application;

use App\Infrastructure\Config\ScalarValue;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\ActivityLogMode;
use App\Module\Core\Domain\Enum\UserType;

final class DatabaseLogFilter
{
    /**
     * These are ALWAYS dropped (success only) regardless of the routine-log setting.
     * Errors and warnings from these actions are still stored.
     *
     * @var array<string, true>
     */
    private const NEVER_STORE_ACTIONS = [
        'instance.query.check'               => true,
        'instance.query.checked'             => true,
        'audit_event_instance_query_checked' => true,
    ];

    /** @var array<string, true> */
    private const HIGH_FREQUENCY_ROUTINE_ACTIONS = [
        'scheduler.heartbeat' => true,
        'agent.heartbeat' => true,
        'agent.metrics_ingested' => true,
        'agent.metrics_batch_ingested' => true,
        'agent.metrics.batch_recorded' => true,
        'agent.job_completed' => true,
        'agent.job.completed' => true,
        'public_server.status_checked' => true,
    ];

    /** @var array<int, string> */
    private const SECURITY_AND_ADMIN_PREFIXES = [
        'admin.',
        'auth.',
        'session.',
        'two_factor.',
        '2fa_',
        'user.',
        'role.',
        'permission.',
        'api_token.',
        'customer.subaccount.',
        'agent.auth_',
        'agent.registered',
        'agent.secret_',
        'agent.bootstrap_',
        'server.',
        'webspace.',
        'instance.console.',
        'instance.sftp.credentials.',
        'instance.create',
        'instance.update',
        'instance.delete',
        'settings.',
        'module.',
        'update.',
        'gdpr.',
        'firewall.',
        'fail2ban.policy.',
        'ddos.policy.',
        'ddos_provider.',
        'mail.security.',
        'security.',
        'security_',
    ];

    /** @var array<string, true> */
    private const PROTECTED_ACTIONS = [
        'logout' => true,
        'customer.registered' => true,
        'database.password_reset' => true,
        'mailbox.password_reset' => true,
        'registrar.authinfo.accessed' => true,
        'shop.staff_access.changed' => true,
        'shop.staff_product.updated' => true,
    ];

    /** @var array<string, true> */
    private const READ_ACTIVITY = [
        'instance.configs.read_requested' => true,
        'instance.files.list_requested' => true,
        'instance.query.queued' => true,
        'instance.query.retry_queued' => true,
        'notification.read' => true,
        'notification.read_all' => true,
        'voice.ts3.query' => true,
        'voice.ts3.summary' => true,
        'voice.ts6.query' => true,
        'voice.ts6.summary' => true,
        'voice.legacy.ts3.query' => true,
        'voice.legacy.ts3.summary' => true,
        'voice.legacy.ts6.query' => true,
        'voice.legacy.ts6.summary' => true,
    ];

    /** @param list<string> $dropInfoEvents */
    public function __construct(
        private readonly AppSettingsServiceInterface $settingsService,
        private readonly array $dropInfoEvents = [],
    ) {
    }

    /** @param array<array-key, mixed> $payload */
    public function shouldStore(string $action, array $payload = [], ?string $level = null, ?User $actor = null): bool
    {
        if ($this->isProblem($action, $payload, $level)) {
            return true;
        }

        if (isset(self::NEVER_STORE_ACTIONS[$action])) {
            return false;
        }

        if ($this->isProtectedAction($action, $payload)) {
            return true;
        }

        if ($this->isRoutineAction($action)) {
            return $this->settingsService->shouldStoreRoutineDatabaseLogs()
                && $this->settingsService->getActivityLogMode() === ActivityLogMode::All;
        }

        $actorType = $actor?->getType();
        $isReadActivity = isset(self::READ_ACTIVITY[$action]);
        if (!$isReadActivity && $actorType !== null && ($actorType->isAdmin() || $actorType === UserType::AdminStaff)) {
            return true;
        }

        $mode = $this->settingsService->getActivityLogMode();
        if ($mode === ActivityLogMode::All) {
            return true;
        }

        if ($isReadActivity) {
            return false;
        }

        return $mode === ActivityLogMode::Customers
            && (in_array($actorType, [UserType::Customer, UserType::CustomerSubaccount], true)
                || ScalarValue::integer($payload['customer_id'] ?? null, 0) > 0);
    }

    /** @param array<array-key, mixed> $payload */
    private function isProblem(string $action, array $payload, ?string $level): bool
    {
        $severities = [$level ?? '', ScalarValue::text($payload['level'] ?? null), ScalarValue::text($payload['severity'] ?? null)];
        foreach ($severities as $severity) {
            if (in_array(strtolower(trim($severity)), ['warning', 'warn', 'error', 'critical', 'alert', 'emergency'], true)) {
                return true;
            }
        }

        $statuses = [ScalarValue::text($payload['status'] ?? null), ScalarValue::text($payload['result'] ?? null)];
        foreach ($statuses as $status) {
            if (in_array(strtolower(trim($status)), ['failed', 'failure', 'error', 'errored', 'warning', 'cancelled', 'denied', 'rejected', 'blocked'], true)) {
                return true;
            }
        }

        return ($payload['success'] ?? null) === false
            || isset($payload['error']) || isset($payload['exception']) || isset($payload['error_code'])
            || preg_match('/[._](?:failed|rejected|blocked|denied|warning|error)\z/', $action) === 1;
    }

    /** @param array<array-key, mixed> $payload */
    private function isProtectedAction(string $action, array $payload): bool
    {
        if (isset(self::PROTECTED_ACTIONS[$action])) {
            return true;
        }

        $operation = ScalarValue::text($payload['action'] ?? null);
        if (($action === 'proxmox.action_dispatched' && $operation === 'root-password')
            || ($action === 'kvm.customer_job_requested' && $operation === 'vm.root_password')) {
            return true;
        }

        foreach (self::SECURITY_AND_ADMIN_PREFIXES as $prefix) {
            if (str_starts_with($action, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function isRoutineAction(string $action): bool
    {
        if (in_array($action, $this->dropInfoEvents, true) || isset(self::HIGH_FREQUENCY_ROUTINE_ACTIONS[$action])) {
            return true;
        }

        foreach (['.heartbeat', '.metrics_ingested', '.metrics_batch_ingested', '.metrics.batch_recorded', '.job_completed', '.job.completed', '.query.checked', '.status_checked'] as $suffix) {
            if (str_ends_with($action, $suffix)) {
                return true;
            }
        }

        return false;
    }
}
