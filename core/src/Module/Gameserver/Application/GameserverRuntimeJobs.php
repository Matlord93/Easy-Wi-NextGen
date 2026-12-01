<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

final class GameserverRuntimeJobs
{
    public const array REQUIRING_ACTIVE_SERVICE = [
        'instance.create',
        'instance.start',
        'instance.restart',
        'instance.reinstall',
        'instance.backup.restore',
        'sniper.install',
        'sniper.shared_update',
        'sniper.update',
        'windows.service.start',
        'windows.service.restart',
        GameserverGameSwitcher::JOB_TYPE,
    ];
}
