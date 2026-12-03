<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;

/** @psalm-import-type PortDefinition from MinecraftPortPlan */
final class WindroseSharedConfiguration
{
    public const string CONFIG_PATH = 'R5/ServerDescription.json';

    public const string LEGACY_WINE_START = "cd {{INSTANCE_DIR}} && xvfb-run --auto-servernum --server-args='-screen 0 1024x768x24' env WINE_NO_STRICT_PROT=1 taskset -c 0-11 wine R5/Binaries/Win64/WindroseServer-Win64-Shipping.exe -nullrhi -log";
    public const string LEGACY_WINE_INSTALL = 'bash -lc "set -e; steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 4129620 validate +quit; cd {{INSTANCE_DIR}}; export WINEPREFIX=\"{{INSTANCE_DIR}}/.wine\" WINEARCH=win64 WINEDEBUG=-all; if [ ! -d \"$WINEPREFIX\" ]; then wineboot --init >/dev/null 2>&1 || true; wineserver -w >/dev/null 2>&1 || true; fi; if [ ! -f R5/ServerDescription.json ]; then timeout 30s xvfb-run --auto-servernum --server-args=\"-screen 0 1024x768x24\" env WINE_NO_STRICT_PROT=1 taskset -c 0-11 wine R5/Binaries/Win64/WindroseServer-Win64-Shipping.exe -nullrhi -log >/dev/null 2>&1 || true; fi"';
    public const string LEGACY_WINE_UPDATE = 'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 4129620 +quit';
    private const string WINE_STEAM_COMMAND = 'steamcmd +@sSteamCmdForcePlatformType windows +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 4129620';
    public const string WINE_INSTALL = self::WINE_STEAM_COMMAND.' validate +quit';
    public const string WINE_UPDATE = self::WINE_STEAM_COMMAND.' +quit';
    public const string WINE_START = <<<'BASH'
cd -- {{arg:INSTANCE_DIR}} && exec xvfb-run --auto-servernum --server-args='-screen 0 1024x768x24' env WINEPREFIX="${HOME:?}/.wine" WINEARCH=win64 WINEDEBUG=-all WINE_NO_STRICT_PROT=1 wine R5/Binaries/Win64/WindroseServer-Win64-Shipping.exe -nullrhi -log
BASH;

    public static function matchesStockRuntime(Template $template): bool
    {
        return $template->getGameKey() === 'windrose'
            && $template->getSteamAppId() === 4129620
            && $template->getSupportedOs() === ['linux']
            && in_array(trim($template->getStartParams()), [self::LEGACY_WINE_START, self::WINE_START], true)
            && array_column($template->getRequiredPorts(), 'name') === ['game', 'beacon']
            && array_column($template->getRequiredPorts(), 'protocol') === ['udp', 'udp'];
    }

    public static function usesManagedStartup(Instance $instance): bool
    {
        return $instance->getStorageMode() === GameserverStorageMode::Shared && self::matchesStockRuntime($instance->getTemplate());
    }

    public static function matchesStockSteamCommands(Template $template): bool
    {
        return $template->getSniperProfile() === 'steam'
            && $template->getInstallResolver() === []
            && in_array(trim($template->getInstallCommand()), [self::LEGACY_WINE_INSTALL, self::WINE_INSTALL], true)
            && in_array(trim($template->getUpdateCommand()), [self::LEGACY_WINE_UPDATE, self::WINE_UPDATE], true);
    }

    public static function usesWineStartup(Instance $instance): bool
    {
        return $instance->getStorageMode() !== GameserverStorageMode::Shared
            && self::matchesStockRuntime($instance->getTemplate())
            && self::matchesStockSteamCommands($instance->getTemplate());
    }

    public static function managesConfig(Instance $instance, string $path): bool
    {
        return $path === self::CONFIG_PATH && (self::usesManagedStartup($instance) || self::usesWineStartup($instance));
    }

    public static function wineStartupParameters(Instance $instance, string $parameters): string
    {
        if (self::usesWineStartup($instance) && in_array(trim($parameters), [self::LEGACY_WINE_START, self::WINE_START], true)) {
            return self::WINE_START;
        }

        return $parameters;
    }

    public static function wineSteamCommand(Instance $instance, string $command): string
    {
        if (!self::usesWineStartup($instance)) {
            return $command;
        }

        return match (trim($command)) {
            self::LEGACY_WINE_INSTALL => self::WINE_INSTALL,
            self::LEGACY_WINE_UPDATE => self::WINE_UPDATE,
            default => $command,
        };
    }

    public static function startupParameters(): string
    {
        return 'exec {{arg:INSTANCE_DIR}}/R5/Binaries/Linux/WindroseServer-Linux-Shipping R5 -log';
    }

    /**
     * @param list<PortDefinition> $definitions
     * @return list<PortDefinition>
     */
    public static function portDefinitions(Template $template, GameserverStorageMode $mode, array $definitions): array
    {
        if ($mode === GameserverStorageMode::Shared && self::matchesStockRuntime($template)
            && array_column($definitions, 'name') === ['game', 'beacon']) {
            return [$definitions[0]];
        }

        return $definitions;
    }

    /**
     * @param list<array{role:string,protocol:string,port:int}> $reservations
     * @return list<array{role:string,protocol:string,port:int}>
     */
    public static function withTcpGamePort(Instance $instance, array $reservations): array
    {
        if (!self::usesManagedStartup($instance) && !self::usesWineStartup($instance)) {
            return $reservations;
        }

        $ports = array_column($reservations, 'port', 'role');
        if (isset($ports['game'])) {
            $reservations = array_values(array_filter($reservations, static fn (array $reservation): bool => $reservation['role'] !== 'game_tcp'));
            $reservations[] = ['role' => 'game_tcp', 'protocol' => 'tcp', 'port' => $ports['game']];
        }

        return $reservations;
    }
}
