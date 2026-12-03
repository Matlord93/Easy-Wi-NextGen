<?php

declare(strict_types=1);

namespace App\Security;

use App\Module\Core\Domain\Enum\ModuleKey;
use App\Module\Core\Domain\Enum\Permission;
use Symfony\Component\HttpFoundation\Request;

final class AdminGroupPolicy
{
    public const string GRANTS = '_admin_group_grants';
    public const string HOME_ROUTE = 'admin_staff_home';

    /**
     * Grant exact route names and HTTP methods. New routes are denied by default.
     * @var array<string, array<string, Permission>>
     */
    private const array ROUTES = [
        'admin_tickets' => ['GET' => Permission::TicketsRead],
        'admin_tickets_table' => ['GET' => Permission::TicketsRead],
        'admin_ticket_show' => ['GET' => Permission::TicketsRead],
        'admin_ticket_attachment_download' => ['GET' => Permission::TicketsRead],
        'admin_ticket_messages_create' => ['POST' => Permission::TicketsReply],
        'admin_ticket_internal_notes_create' => ['POST' => Permission::TicketsReply],
        'admin_ticket_status_update' => ['POST' => Permission::TicketsStatus],
        'admin_metrics' => ['GET' => Permission::MetricsRead],
        'admin_metrics_live' => ['GET' => Permission::MetricsRead],
        'admin_audit_logs' => ['GET' => Permission::AuditRead],
        'admin_audit_logs_table' => ['GET' => Permission::AuditRead],
        'admin_activity' => ['GET' => Permission::AuditRead],
        'admin_jobs' => ['GET' => Permission::JobsRead],
        'admin_jobs_table' => ['GET' => Permission::JobsRead],
        'admin_instances' => ['GET' => Permission::GamesInventoryRead],
        'admin_webspaces' => ['GET' => Permission::WebspaceInventoryRead],
        'admin_mailboxes' => ['GET' => Permission::MailInventoryRead],
        'admin_databases' => ['GET' => Permission::DatabaseInventoryRead],
        'admin_kvm' => ['GET' => Permission::KvmInventoryRead],
        'admin_proxmox' => ['GET' => Permission::ProxmoxInventoryRead],
        'admin_ts3_servers_index' => ['GET' => Permission::Teamspeak3InventoryRead],
        'admin_ts6_servers_index' => ['GET' => Permission::Teamspeak6InventoryRead],
        'admin_dns_records' => ['GET' => Permission::DnsInventoryRead],
        'admin_shop_products' => ['GET' => Permission::ShopProductsInventoryRead],
        'admin_shop_orders' => ['GET' => Permission::ShopOrdersInventoryRead],
        'admin_rental_contracts' => ['GET' => Permission::ShopContractsInventoryRead],
        'admin_billing' => ['GET' => Permission::BillingInvoiceInventoryRead],
        'admin_nodes' => ['GET' => Permission::AgentInventoryRead],
        'admin_port_pools' => ['GET' => Permission::PortPoolInventoryRead],
        'admin_backups_overview' => ['GET' => Permission::BackupInventoryRead],
    ];

    /** @var array<string, array{key: string, label: string, icon: string, module: ?string}> */
    private const array NAVIGATION = [
        self::HOME_ROUTE => ['key' => 'staff-home', 'label' => 'admin_nav_dashboard', 'icon' => 'dashboard', 'module' => null],
        'admin_tickets' => ['key' => 'tickets', 'label' => 'admin_nav_tickets', 'icon' => 'ticket', 'module' => null],
        'admin_instances' => ['key' => 'game-instances', 'label' => 'admin_nav_game_instances', 'icon' => 'gamepad', 'module' => ModuleKey::Game->value],
        'admin_ts3_servers_index' => ['key' => 'ts3-servers', 'label' => 'admin_nav_ts3_servers', 'icon' => 'voice', 'module' => ModuleKey::Ts->value],
        'admin_ts6_servers_index' => ['key' => 'ts6-servers', 'label' => 'admin_nav_ts6_servers', 'icon' => 'voice', 'module' => ModuleKey::Ts6->value],
        'admin_webspaces' => ['key' => 'webspaces', 'label' => 'admin_nav_webspaces', 'icon' => 'globe', 'module' => ModuleKey::Web->value],
        'admin_mailboxes' => ['key' => 'mailboxes', 'label' => 'admin_nav_mailboxes', 'icon' => 'mail', 'module' => ModuleKey::Mail->value],
        'admin_databases' => ['key' => 'databases', 'label' => 'admin_nav_databases', 'icon' => 'database', 'module' => null],
        'admin_dns_records' => ['key' => 'dns-records', 'label' => 'admin_nav_dns_records', 'icon' => 'dns', 'module' => ModuleKey::Dns->value],
        'admin_kvm' => ['key' => 'kvm', 'label' => 'admin_nav_kvm', 'icon' => 'server', 'module' => ModuleKey::Kvm->value],
        'admin_proxmox' => ['key' => 'proxmox', 'label' => 'admin_nav_proxmox', 'icon' => 'server', 'module' => ModuleKey::Proxmox->value],
        'admin_shop_products' => ['key' => 'shop-products', 'label' => 'admin_nav_shop_products', 'icon' => 'shop', 'module' => ModuleKey::Shop->value],
        'admin_shop_orders' => ['key' => 'shop-orders', 'label' => 'admin_nav_shop_orders', 'icon' => 'shop', 'module' => ModuleKey::Shop->value],
        'admin_rental_contracts' => ['key' => 'shop-contracts', 'label' => 'admin_nav_shop_contracts', 'icon' => 'shop', 'module' => ModuleKey::Shop->value],
        'admin_billing' => ['key' => 'billing', 'label' => 'admin_nav_billing', 'icon' => 'billing', 'module' => ModuleKey::Billing->value],
        'admin_metrics' => ['key' => 'metrics', 'label' => 'admin_nav_metrics', 'icon' => 'metrics', 'module' => null],
        'admin_audit_logs' => ['key' => 'audit-logs', 'label' => 'admin_nav_audit_logs', 'icon' => 'audit', 'module' => null],
        'admin_jobs' => ['key' => 'jobs', 'label' => 'admin_nav_jobs', 'icon' => 'calendar', 'module' => null],
        'admin_nodes' => ['key' => 'nodes', 'label' => 'admin_nav_nodes', 'icon' => 'server', 'module' => null],
        'admin_port_pools' => ['key' => 'port-pools', 'label' => 'admin_nav_port_pools', 'icon' => 'port', 'module' => null],
        'admin_backups_overview' => ['key' => 'backup-system', 'label' => 'admin_nav_backup_runs', 'icon' => 'archive', 'module' => null],
    ];

    /** @var array<string, non-empty-list<Permission>> */
    private const array PERMISSION_GROUPS = [
        'support' => [
            Permission::TicketsRead,
            Permission::TicketsReply,
            Permission::TicketsStatus,
        ],
        'servers' => [
            Permission::GamesInventoryRead,
            Permission::KvmInventoryRead,
            Permission::ProxmoxInventoryRead,
            Permission::Teamspeak3InventoryRead,
            Permission::Teamspeak6InventoryRead,
        ],
        'hosting' => [
            Permission::WebspaceInventoryRead,
            Permission::MailInventoryRead,
            Permission::DatabaseInventoryRead,
            Permission::DnsInventoryRead,
        ],
        'commerce' => [
            Permission::ShopProductsInventoryRead,
            Permission::ShopOrdersInventoryRead,
            Permission::ShopContractsInventoryRead,
            Permission::BillingInvoiceInventoryRead,
        ],
        'operations' => [
            Permission::MetricsRead,
            Permission::AuditRead,
            Permission::JobsRead,
            Permission::AgentInventoryRead,
            Permission::PortPoolInventoryRead,
            Permission::BackupInventoryRead,
        ],
    ];

    /** @return array<string, non-empty-list<Permission>> */
    public static function permissionGroups(): array
    {
        return self::PERMISSION_GROUPS;
    }

    /** @return list<Permission> */
    public static function permissions(): array
    {
        return array_merge(...array_values(self::PERMISSION_GROUPS));
    }

    /** @return array<string, array{key: string, label: string, icon: string, module: ?string}> */
    public static function navigation(): array
    {
        return self::NAVIGATION;
    }

    public static function moduleFor(string $route): ?string
    {
        return self::NAVIGATION[$route]['module'] ?? null;
    }

    public static function isPersonalRoute(Request $request): bool
    {
        $route = $request->attributes->getString('_route');

        return match (self::method($request->getMethod())) {
            'GET' => in_array($route, ['customer_security', 'customer_security_2fa_enable_get', 'user_2fa_qr'], true),
            'POST' => in_array($route, ['customer_security_confirm', 'customer_security_password', 'customer_security_2fa_enable', 'customer_security_2fa_disable', 'customer_security_2fa_recovery'], true),
            default => false,
        };
    }

    public static function can(Request $request, string $route, string $method = 'GET'): bool
    {
        $grants = $request->attributes->get(self::GRANTS);
        if (!is_array($grants)) {
            return false;
        }
        $method = self::method($method);
        if ($route === self::HOME_ROUTE && $method === 'GET') {
            return true;
        }
        $permission = self::ROUTES[$route][$method] ?? null;

        return $permission !== null && ($permission === Permission::TicketsRead
            ? self::canReadTickets($grants)
            : in_array($permission, $grants, true));
    }

    /** @param array<array-key, mixed> $grants */
    public static function canReadTickets(array $grants): bool
    {
        return in_array(Permission::TicketsRead, $grants, true)
            || in_array(Permission::TicketsReply, $grants, true)
            || in_array(Permission::TicketsStatus, $grants, true);
    }

    private static function method(string $method): string
    {
        return $method === 'HEAD' ? 'GET' : $method;
    }
}
