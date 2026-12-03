<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\Application;

enum CustomerSubaccountPermission: string
{
    case GameserversView = 'gameservers.view';
    case GameserversPower = 'gameservers.power';
    case GameserversConfiguration = 'gameservers.configuration';
    case GameserversFiles = 'gameservers.files';
    case GameserversBackups = 'gameservers.backups';
    case GameserversConsole = 'gameservers.console';
    case VirtualizationView = 'virtualization.view';
    case VirtualizationPower = 'virtualization.power';
    case VoiceView = 'voice.view';
    case VoiceManage = 'voice.manage';
    case HostingView = 'hosting.view';
    case HostingManage = 'hosting.manage';
    case DatabasesView = 'databases.view';
    case DatabasesManage = 'databases.manage';
    case MailView = 'mail.view';
    case MailManage = 'mail.manage';
    case TicketCreate = 'tickets.create';

    public function group(): string
    {
        return match ($this) {
            self::GameserversView, self::GameserversPower, self::GameserversConfiguration,
            self::GameserversFiles, self::GameserversBackups, self::GameserversConsole => 'gameservers',
            self::VirtualizationView, self::VirtualizationPower => 'virtualization',
            self::VoiceView, self::VoiceManage => 'voice',
            self::HostingView, self::HostingManage => 'hosting',
            self::DatabasesView, self::DatabasesManage => 'databases',
            self::MailView, self::MailManage => 'mail',
            self::TicketCreate => 'tickets',
        };
    }
}
