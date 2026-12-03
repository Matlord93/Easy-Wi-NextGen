<?php

declare(strict_types=1);

namespace App\Security;

use App\Module\Core\Domain\Entity\User;
use Symfony\Component\HttpFoundation\Request;

final class CustomerSubaccountPolicy
{
    private const string ACCOUNT = 'account';

    private const array ROUTES = [
        self::ACCOUNT => [
            'GET' => [
                'customer_panel_landing',
                'customer_dashboard',
                'customer_security',
                'customer_security_2fa_enable_get',
                'user_2fa_qr',
                'public_2fa',
                'public_logout',
                'public_cms_home',
            ],
            'POST' => [
                'customer_security_confirm',
                'customer_security_password',
                'customer_security_2fa_enable',
                'customer_security_2fa_disable',
                'customer_security_2fa_recovery',
                'public_2fa_check',
                'public_logout',
            ],
        ],
        'tickets.create' => [
            'GET' => [
                'customer_tickets',
                'customer_tickets_table',
                'customer_tickets_form',
                'customer_ticket_show',
                'customer_ticket_attachment_download',
                'tickets_list_v1',
                'tickets_messages_list_v1',
            ],
            'POST' => [
                'customer_tickets_create',
                'customer_ticket_messages_create',
                'tickets_create_v1',
                'tickets_messages_create_v1',
            ],
        ],
        'gameservers.view' => [
            'GET' => [
                'customer_instances',
                'customer_instances_disk_usage',
                'customer_instance_overview_page',
                'customer_instance_disk_usage',
                'customer_instance_query_api',
                'customer_instance_query_api_v1',
                'customer_instance_query_api_v2',
                'customer_instance_query_health_api_v1',
                'customer_instance_query_health_api_v2',
            ],
        ],
        'gameservers.power' => [
            'GET' => [
                'customer_instance_power_job_api_v1',
            ],
            'POST' => [
                'customer_instance_power',
                'customer_instance_power_api',
                'customer_instance_power_api_v1',
            ],
        ],
        'gameservers.configuration' => [
            'GET' => [
                'customer_game_configuration',
                'customer_instance_settings_page',
                'customer_instance_addons_page',
                'customer_instance_addons_list',
                'customer_instance_addons_health',
                'customer_instance_settings_api_summary',
                'customer_instance_settings_api_health',
                'customer_instance_configs_envelope_list',
                'customer_instance_configs_envelope_show',
            ],
            'POST' => [
                'customer_game_configuration',
                'customer_instance_setup_vars',
                'customer_instance_setup_secrets',
                'customer_instance_restart_planner',
                'customer_instance_settings',
                'customer_instance_slots_update',
                'customer_instance_addons_install_v2',
                'customer_instance_addons_update_v2',
                'customer_instance_configs_envelope_create',
                'customer_instance_configs_envelope_apply',
            ],
            'PUT' => [
                'customer_game_configuration',
                'customer_instance_addons_update_policy_v1',
                'customer_instance_configs_envelope_update',
            ],
            'PATCH' => [
                'customer_instance_settings_api_automation_update',
                'customer_instance_slots_update',
            ],
            'DELETE' => [
                'customer_instance_addons_remove_v2',
            ],
        ],
        'gameservers.files' => [
            'GET' => [
                'customer_instance_files',
                'customer_instance_files_api_list',
                'customer_instance_files_api_health',
                'customer_instance_files_api_download',
                'customer_instance_files_api_read',
                'customer_instance_files_api_content',
            ],
            'POST' => [
                'customer_instance_files_api_upload',
                'customer_instance_files_api_save',
                'customer_instance_files_api_mkdir',
                'customer_instance_files_api_rename',
                'customer_instance_files_api_delete',
                'customer_instance_files_api_chmod',
                'customer_instance_files_api_extract',
            ],
            'PUT' => [
                'customer_instance_files_api_content_save',
            ],
        ],
        'gameservers.backups' => [
            'GET' => [
                'customer_instance_backups_page',
                'customer_instance_backups_list',
                'customer_instance_backups_health',
                'customer_instance_backups_download',
            ],
            'POST' => [
                'customer_instance_backups_create',
                'customer_instance_backups_restore',
            ],
            'PATCH' => [
                'customer_instance_backups_mode',
            ],
            'DELETE' => [
                'customer_instance_backups_delete',
            ],
        ],
        'gameservers.console' => [
            'GET' => [
                'customer_instance_console_page',
                'customer_instance_console_live_authorize',
            ],
            'POST' => [
                'customer_instance_console_command_v2',
            ],
        ],
        'virtualization.view' => [
            'GET' => [
                'customer_kvm',
                'customer_kvm_guest',
                'customer_kvm_usage',
                'customer_kvm_job',
                'customer_proxmox',
                'customer_proxmox_guest',
                'customer_proxmox_usage',
                'customer_proxmox_task',
                'customer_kvm_guests_api_v1',
                'customer_kvm_guest_api_v1',
                'customer_proxmox_guests_api_v1',
                'customer_proxmox_guest_api_v1',
            ],
        ],
        'virtualization.power' => [
            'POST' => [
                'customer_kvm_action',
                'customer_proxmox_action',
            ],
        ],
        'voice.view' => [
            'GET' => [
                'customer_voice',
                'customer_voice_show',
                'customer_voice_legacy_show',
                'customer_voice_list_v1',
                'customer_voice_detail_v1',
                'customer_voice_summary_v1',
                'customer_voice_groups_v1',
                'customer_voice_legacy_detail_v1',
                'customer_voice_legacy_summary_v1',
                'customer_voice_legacy_groups_v1',
            ],
        ],
        'voice.manage' => [
            'POST' => [
                'customer_voice_action_v1',
                'customer_voice_probe_v1',
                'customer_voice_client_kick_v1',
                'customer_voice_client_poke_v1',
                'customer_voice_ban_add_v1',
                'customer_voice_ban_remove_v1',
                'customer_voice_legacy_action_v1',
                'customer_voice_legacy_probe_v1',
                'customer_voice_legacy_kick_v1',
                'customer_voice_legacy_poke_v1',
                'customer_voice_legacy_ban_v1',
                'customer_voice_legacy_ban_add_v1',
                'customer_voice_legacy_ban_remove_v1',
            ],
            'PUT' => ['customer_voice_settings_v1', 'customer_voice_legacy_settings_v1'],
        ],
        'hosting.view' => [
            'GET' => ['customer_webspace', 'customer_webspace_manage', 'customer_webspace_detail', 'customer_domains'],
        ],
        'hosting.manage' => [
            'POST' => [
                'customer_webspace_homepage_update',
                'customer_webspace_subdomain_add',
                'customer_webspace_subdomain_remove',
                'customer_webspace_docroot_update',
                'customer_webspace_php_update',
                'customer_webspace_domain_update',
                'customer_webspace_domain_apply',
                'customer_webspace_ssl_issue',
                'customer_webspace_ssl_disable',
                'customer_webspace_ssl_renew',
            ],
        ],
        'databases.view' => [
            'GET' => [
                'customer_databases',
                'customer_databases_details',
                'customer_databases_tables',
                'customer_databases_table_structure',
                'customer_databases_table_rows',
            ],
        ],
        'databases.manage' => [
            'GET' => ['customer_databases_table_create', 'customer_databases_table_row_edit'],
            'POST' => ['customer_databases_create', 'customer_databases_delete', 'customer_databases_table_create', 'customer_databases_table_row_edit'],
        ],
        'mail.view' => [
            'GET' => ['customer_mail', 'customer_mailbox_detail'],
        ],
        'mail.manage' => [
            'POST' => [
                'customer_mail_create',
                'customer_mail_quota_update',
                'customer_mail_status_update',
                'customer_mail_password_reset',
                'customer_mail_delete',
                'customer_mail_alias_create',
                'customer_mail_alias_destinations_update',
                'customer_mail_alias_status_update',
                'customer_mail_alias_delete',
            ],
        ],
    ];

    private const array GAMESERVER_TABS = [
        'overview' => 'gameservers.view',
        'console' => 'gameservers.console',
        'files' => 'gameservers.files',
        'setup' => 'gameservers.configuration',
        'configs' => 'gameservers.configuration',
        'addons' => 'gameservers.configuration',
        'settings' => 'gameservers.configuration',
        'restart_planner' => 'gameservers.configuration',
        'backups' => 'gameservers.backups',
    ];

    private const array VISIBLE_WITH = [
        'gameservers.view' => ['gameservers.power', 'gameservers.configuration', 'gameservers.files', 'gameservers.backups', 'gameservers.console'],
        'virtualization.view' => ['virtualization.power'],
        'voice.view' => ['voice.manage'],
        'hosting.view' => ['hosting.manage'],
        'databases.view' => ['databases.manage'],
        'mail.view' => ['mail.manage'],
    ];

    public static function requiredPermission(Request $request): ?string
    {
        $route = $request->attributes->getString('_route');
        $method = $request->getMethod();
        if ($route === 'customer_instance_detail' && $method === 'GET') {
            $tab = strtolower(trim($request->query->getString('tab', 'overview')));

            return self::GAMESERVER_TABS[$tab] ?? null;
        }
        if ($method === 'GET' && in_array($route, ['customer_voice_query_v1', 'customer_voice_legacy_query_v1'], true)) {
            $queryType = $request->attributes->getString($route === 'customer_voice_query_v1' ? 'type' : 'queryType');

            return match ($queryType) {
                'channels', 'clients' => 'voice.view',
                'bans' => 'voice.manage',
                default => null,
            };
        }

        foreach (self::ROUTES as $permission => $methods) {
            if (in_array($route, $methods[$method] ?? [], true)) {
                return $permission;
            }
        }

        return null;
    }

    public static function allows(User $actor, string $permission): bool
    {
        return $permission === self::ACCOUNT || $actor->hasCustomerSubaccountPermission($permission)
            || array_any(self::VISIBLE_WITH[$permission] ?? [], $actor->hasCustomerSubaccountPermission(...));
    }

    public static function isTenantPermission(string $permission): bool
    {
        return $permission !== self::ACCOUNT && $permission !== 'tickets.create';
    }

    public static function allowsRequestOrigin(Request $request): bool
    {
        $site = $request->headers->get('Sec-Fetch-Site');
        if (in_array($site, ['same-site', 'cross-site'], true)) {
            return false;
        }

        $origin = $request->headers->get('Origin');

        return $origin === null || $origin === $request->getSchemeAndHttpHost();
    }

    public static function allowsGameserverTab(?User $actor, string $tab): bool
    {
        if ($actor === null || !$actor->isCustomerSubaccount()) {
            return true;
        }

        $permission = self::GAMESERVER_TABS[$tab] ?? null;

        return $permission !== null && self::allows($actor, $permission);
    }
}
