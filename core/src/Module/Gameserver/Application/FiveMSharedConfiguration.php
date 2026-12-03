<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;

final class FiveMSharedConfiguration
{
    public const string STOCK_START = '{{INSTANCE_DIR}}/run.sh +exec server.cfg';

    public static function usesManagedStartup(Instance $instance): bool
    {
        return $instance->getStorageMode() === GameserverStorageMode::Shared
            && self::matchesStockRuntime($instance->getTemplate());
    }

    public static function matchesStockRuntime(Template $template): bool
    {
        $ports = $template->getRequiredPorts();

        return $template->getGameKey() === 'fivem'
            && $template->getSteamAppId() === null
            && $template->getInstallResolver() === []
            && in_array('linux', $template->getSupportedOs(), true)
            && trim($template->getStartParams()) === self::STOCK_START
            && array_column($ports, 'name') === ['game_udp', 'game_tcp']
            && array_column($ports, 'protocol') === ['udp', 'tcp'];
    }

    public static function startupParameters(): string
    {
        return 'exec {{arg:INSTANCE_DIR}}/run.sh +exec server.cfg';
    }

    /**
     * @param list<array{name:string,protocol:string,...<array-key,mixed>}> $definitions
     * @return list<array{name:string,protocol:string,...<array-key,mixed>}>
     */
    public static function portDefinitions(Template $template, GameserverStorageMode $mode, array $definitions): array
    {
        if ($mode === GameserverStorageMode::Shared && self::matchesStockRuntime($template)
            && array_column($definitions, 'name') === ['game_udp', 'game_tcp']) {
            return [$definitions[0]];
        }

        return $definitions;
    }

    /**
     * @param list<array{role:string,protocol:string,port:int}> $reservations
     * @return list<array{role:string,protocol:string,port:int}>
     */
    public static function withTcpEndpoint(Instance $instance, array $reservations): array
    {
        if (!self::usesManagedStartup($instance)) {
            return $reservations;
        }

        $ports = array_column($reservations, 'port', 'role');
        if (isset($ports['game_udp'])) {
            $reservations = array_values(array_filter($reservations, static fn (array $reservation): bool => $reservation['role'] !== 'game_tcp'));
            $reservations[] = ['role' => 'game_tcp', 'protocol' => 'tcp', 'port' => $ports['game_udp']];
        }

        return $reservations;
    }
}
