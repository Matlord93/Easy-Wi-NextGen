<?php

declare(strict_types=1);

namespace App\Tests\Module\Core\Application;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\DatabaseLogFilter;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\ActivityLogMode;
use App\Module\Core\Domain\Enum\UserType;
use PHPUnit\Framework\TestCase;

final class DatabaseLogFilterTest extends TestCase
{
    public function testRoutineInfoEventsAreDroppedByDefault(): void
    {
        $filter = $this->filter(false);

        self::assertFalse($filter->shouldStore('scheduler.heartbeat'));
        self::assertFalse($filter->shouldStore('audit_event_instance_query_checked'));
        self::assertFalse($filter->shouldStore('agent.metrics.batch_recorded', ['ingested' => 5]));
        self::assertFalse($filter->shouldStore('agent.job.completed', ['status' => 'succeeded']));
    }

    public function testWarningsErrorsAndFailedRoutineEventsAreStored(): void
    {
        $filter = $this->filter(false);

        self::assertTrue($filter->shouldStore('scheduler.heartbeat', [], 'warning'));
        self::assertTrue($filter->shouldStore('agent.metrics.batch_recorded', ['level' => 'error']));
        self::assertTrue($filter->shouldStore('agent.job.completed', ['status' => 'failed']));
        self::assertTrue($filter->shouldStore('instance.query.checked', ['error' => 'timeout']));
    }

    public function testSecurityAndAdminEventsAreStored(): void
    {
        $filter = $this->filter(false);

        self::assertTrue($filter->shouldStore('auth.login_failed', ['ip' => '127.0.0.1']));
        self::assertTrue($filter->shouldStore('user.updated', ['user_id' => 1]));
        self::assertTrue($filter->shouldStore('gdpr.export_deleted', ['export_id' => 10]));
    }

    public function testRoutineToggleCanKeepRoutineInfoEvents(): void
    {
        self::assertTrue($this->filter(true)->shouldStore('scheduler.heartbeat'));
    }

    public function testCustomerModeKeepsCustomerChangesAndProtectedEvents(): void
    {
        $filter = $this->filter(true, ActivityLogMode::Customers);
        $customer = new User('log-customer@example.test', UserType::Customer);
        $admin = new User('log-admin@example.test', UserType::Admin);

        self::assertTrue($filter->shouldStore('instance.power.queued', actor: $customer));
        self::assertTrue($filter->shouldStore('voice.snapshot.poll.completed', ['customer_id' => 42]));
        self::assertTrue($filter->shouldStore('backup.definition.created', actor: $admin));
        self::assertFalse($filter->shouldStore('agent.job_assigned'));
        self::assertFalse($filter->shouldStore('agent.metrics.batch_recorded', ['customer_id' => 42]));
        self::assertFalse($filter->shouldStore('instance.files.list_requested', actor: $customer));
        self::assertFalse($filter->shouldStore('instance.query.queued', actor: $customer));
        self::assertFalse($filter->shouldStore('voice.ts6.summary', actor: $admin));
    }

    public function testErrorsModeRetainsFailuresSecurityEventsAndAdminChanges(): void
    {
        $filter = $this->filter(true, ActivityLogMode::Errors);
        $customer = new User('log-customer@example.test', UserType::Customer);
        $admin = new User('log-admin@example.test', UserType::Admin);
        $staff = new User('log-staff@example.test', UserType::AdminStaff);

        self::assertFalse($filter->shouldStore('instance.power.queued', actor: $customer));
        self::assertFalse($filter->shouldStore('voice.snapshot.poll.completed', ['customer_id' => 42]));
        self::assertFalse($filter->shouldStore('agent.heartbeat'));
        self::assertTrue($filter->shouldStore('agent.heartbeat', ['status' => [], 'result' => 'failed']));
        self::assertTrue($filter->shouldStore('instance.query.checked', ['level' => 'info', 'severity' => 'warning']));
        self::assertTrue($filter->shouldStore('proxmox.action_finished', ['success' => false]));
        self::assertTrue($filter->shouldStore('instance.power.queue_failed', actor: $customer));
        self::assertTrue($filter->shouldStore('logout', actor: $customer));
        self::assertTrue($filter->shouldStore('session.revoked'));
        self::assertTrue($filter->shouldStore('two_factor.disabled'));
        self::assertTrue($filter->shouldStore('instance.console.command_sent', actor: $customer));
        self::assertTrue($filter->shouldStore('settings.logging.updated'));
        self::assertTrue($filter->shouldStore('admin.permissions.group.deleted'));
        self::assertTrue($filter->shouldStore('fail2ban.policy.applied'));
        self::assertTrue($filter->shouldStore('proxmox.action_dispatched', ['action' => 'root-password'], actor: $customer));
        self::assertTrue($filter->shouldStore('kvm.customer_job_requested', ['action' => 'vm.root_password'], actor: $customer));
        self::assertTrue($filter->shouldStore('backup.definition.created', actor: $admin));
        self::assertTrue($filter->shouldStore('ticket.message.created', actor: $staff));
        self::assertFalse($filter->shouldStore('notification.read_all', actor: $staff));
    }

    private function filter(bool $storeRoutine, ActivityLogMode $mode = ActivityLogMode::All): DatabaseLogFilter
    {
        $settings = $this->createStub(AppSettingsServiceInterface::class);
        $settings->method('getActivityLogMode')->willReturn($mode);
        $settings->method('shouldStoreRoutineDatabaseLogs')->willReturn($storeRoutine);

        return new DatabaseLogFilter($settings);
    }
}
