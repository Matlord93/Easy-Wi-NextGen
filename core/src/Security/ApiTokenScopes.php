<?php

declare(strict_types=1);

namespace App\Security;

use App\Module\Core\Application\ModuleRegistry;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;

final class ApiTokenScopes
{
    /**
     * @var array<string, array{
     *     label: string,
     *     admin: bool,
     *     module: ?string,
     *     operations: non-empty-list<array{method: string, routes: non-empty-list<string>, parameters: array<string, int|string>}>
     * }>
     */
    private const SCOPES = [
        'games.inventory.read' => [
            'label' => 'api_access_scope_games_inventory_read',
            'admin' => false,
            'module' => 'game',
            'operations' => [
                ['method' => 'GET', 'routes' => ['customer_instances_api_v1'], 'parameters' => []],
            ],
        ],
        'games.read' => [
            'label' => 'api_access_scope_games_read',
            'admin' => false,
            'module' => 'game',
            'operations' => [
                ['method' => 'GET', 'routes' => ['customer_instance_query_api_v1', 'customer_instance_query_api_v2', 'customer_instance_query_api'], 'parameters' => ['id' => 123]],
                ['method' => 'GET', 'routes' => ['customer_instance_query_health_api_v1', 'customer_instance_query_health_api_v2'], 'parameters' => ['id' => 123]],
            ],
        ],
        'games.power' => [
            'label' => 'api_access_scope_games_power',
            'admin' => false,
            'module' => 'game',
            'operations' => [
                ['method' => 'POST', 'routes' => ['customer_instance_power_api_v1', 'customer_instance_power_api'], 'parameters' => ['id' => 123]],
            ],
        ],
        'games.power.jobs.read' => [
            'label' => 'api_access_scope_games_power_jobs_read',
            'admin' => false,
            'module' => 'game',
            'operations' => [
                [
                    'method' => 'GET',
                    'routes' => ['customer_instance_power_job_api_v1'],
                    'parameters' => ['id' => 123, 'jobId' => '0123456789abcdef0123456789abcdef'],
                ],
            ],
        ],
        'support.read' => [
            'label' => 'api_access_scope_support_read',
            'admin' => false,
            'module' => null,
            'operations' => [
                ['method' => 'GET', 'routes' => ['tickets_list_v1'], 'parameters' => []],
                ['method' => 'GET', 'routes' => ['tickets_messages_list_v1'], 'parameters' => ['id' => 123]],
            ],
        ],
        'mail.read' => [
            'label' => 'api_access_scope_mail_read',
            'admin' => false,
            'module' => 'mail',
            'operations' => [
                ['method' => 'GET', 'routes' => ['mailboxes_list_v1'], 'parameters' => []],
            ],
        ],
        'mail.aliases.read' => [
            'label' => 'api_access_scope_mail_aliases_read',
            'admin' => false,
            'module' => 'mail',
            'operations' => [
                ['method' => 'GET', 'routes' => ['mail_aliases_list_v1'], 'parameters' => []],
            ],
        ],
        'web.read' => [
            'label' => 'api_access_scope_web_read',
            'admin' => false,
            'module' => 'web',
            'operations' => [
                ['method' => 'GET', 'routes' => ['customer_webspaces_v1'], 'parameters' => []],
                ['method' => 'GET', 'routes' => ['customer_webspaces_domain_list_v1'], 'parameters' => ['id' => 123]],
            ],
        ],
        'database.read' => [
            'label' => 'api_access_scope_database_read',
            'admin' => false,
            'module' => null,
            'operations' => [
                ['method' => 'GET', 'routes' => ['databases_list_v1'], 'parameters' => []],
            ],
        ],
        'musicbot.read' => [
            'label' => 'api_access_scope_musicbot_read',
            'admin' => false,
            'module' => 'musicbot',
            'operations' => [
                ['method' => 'GET', 'routes' => ['api_v1_customer_musicbots'], 'parameters' => []],
                ['method' => 'GET', 'routes' => ['api_v1_customer_musicbots_show'], 'parameters' => ['id' => 123]],
            ],
        ],
        'teamspeak.read' => [
            'label' => 'api_access_scope_teamspeak_read',
            'admin' => false,
            'module' => 'ts',
            'operations' => [
                ['method' => 'GET', 'routes' => ['customer_ts_servers_api_v1'], 'parameters' => []],
            ],
        ],
        'teamspeak6.read' => [
            'label' => 'api_access_scope_teamspeak6_read',
            'admin' => false,
            'module' => 'ts6',
            'operations' => [
                ['method' => 'GET', 'routes' => ['customer_ts6_servers_api_v1'], 'parameters' => []],
            ],
        ],
        'contracts.read' => [
            'label' => 'api_access_scope_contracts_read',
            'admin' => false,
            'module' => null,
            'operations' => [
                ['method' => 'GET', 'routes' => ['customer_contracts_api_v1'], 'parameters' => []],
                ['method' => 'GET', 'routes' => ['customer_contract_api_v1'], 'parameters' => ['id' => 123]],
            ],
        ],
        'invoices.read' => [
            'label' => 'api_access_scope_invoices_read',
            'admin' => false,
            'module' => 'billing',
            'operations' => [
                ['method' => 'GET', 'routes' => ['customer_invoices_api_v1'], 'parameters' => []],
                ['method' => 'GET', 'routes' => ['customer_invoice_api_v1'], 'parameters' => ['id' => 123]],
            ],
        ],
        'kvm.read' => [
            'label' => 'api_access_scope_kvm_read',
            'admin' => false,
            'module' => 'kvm',
            'operations' => [
                ['method' => 'GET', 'routes' => ['customer_kvm_guests_api_v1'], 'parameters' => []],
                ['method' => 'GET', 'routes' => ['customer_kvm_guest_api_v1'], 'parameters' => ['id' => 123]],
            ],
        ],
        'proxmox.read' => [
            'label' => 'api_access_scope_proxmox_read',
            'admin' => false,
            'module' => 'proxmox',
            'operations' => [
                ['method' => 'GET', 'routes' => ['customer_proxmox_guests_api_v1'], 'parameters' => []],
                ['method' => 'GET', 'routes' => ['customer_proxmox_guest_api_v1'], 'parameters' => ['id' => 123]],
            ],
        ],
        'customer.ports.read' => [
            'label' => 'api_access_scope_customer_ports_read',
            'admin' => false,
            'module' => null,
            'operations' => [
                ['method' => 'GET', 'routes' => ['customer_port_blocks_list_v1'], 'parameters' => []],
            ],
        ],
        'metrics.read' => [
            'label' => 'api_access_scope_metrics_read',
            'admin' => true,
            'module' => null,
            'operations' => [
                ['method' => 'GET', 'routes' => ['admin_metrics_live'], 'parameters' => ['agent' => 'AGENT_ID']],
            ],
        ],
        'admin.ports.read' => [
            'label' => 'api_access_scope_admin_ports_read',
            'admin' => true,
            'module' => null,
            'operations' => [
                ['method' => 'GET', 'routes' => ['admin_port_pools_list_v1'], 'parameters' => []],
                ['method' => 'GET', 'routes' => ['admin_port_blocks_list_v1'], 'parameters' => []],
            ],
        ],
        'admin.jobs.read' => [
            'label' => 'api_access_scope_admin_jobs_read',
            'admin' => true,
            'module' => null,
            'operations' => [
                ['method' => 'GET', 'routes' => ['admin_jobs_api_v1'], 'parameters' => []],
                ['method' => 'GET', 'routes' => ['admin_job_api_v1'], 'parameters' => ['jobId' => '0123456789abcdef0123456789abcdef']],
            ],
        ],
    ];

    public function __construct(private readonly ModuleRegistry $modules)
    {
    }

    /** @return array<string, string> */
    public function available(User $owner): array
    {
        $result = [];
        $moduleStatus = [];
        foreach (self::SCOPES as $scope => $config) {
            if (!$this->allowsRole($owner, $scope)) {
                continue;
            }
            $module = $config['module'];
            if (null === $module || ($moduleStatus[$module] ??= $this->modules->isEnabled($module))) {
                $result[$scope] = $config['label'];
            }
        }

        return $result;
    }

    public function allowsRole(User $owner, string $scope): bool
    {
        $config = self::SCOPES[$scope] ?? null;
        if (null === $config) {
            return false;
        }

        return $config['admin'] ? $owner->isAdmin() : UserType::Customer === $owner->getType();
    }

    public function enabled(string $scope): bool
    {
        $config = self::SCOPES[$scope] ?? null;

        return null !== $config && (null === $config['module'] || $this->modules->isEnabled($config['module']));
    }

    /** @return array<string, list<array{method: string, route: string, parameters: array<string, int|string>}>> */
    public function operations(): array
    {
        $result = [];
        foreach (self::SCOPES as $scope => $config) {
            foreach ($config['operations'] as $operation) {
                $result[$scope][] = ['method' => $operation['method'], 'route' => $operation['routes'][0], 'parameters' => $operation['parameters']];
            }
        }

        return $result;
    }

    /** Exact route names and verbs: aliases must be audited and added explicitly. */
    public function required(string $route, string $method): ?string
    {
        foreach (self::SCOPES as $scope => $config) {
            foreach ($config['operations'] as $operation) {
                if ($operation['method'] === $method && in_array($route, $operation['routes'], true)) {
                    return $scope;
                }
            }
        }

        return null;
    }
}
