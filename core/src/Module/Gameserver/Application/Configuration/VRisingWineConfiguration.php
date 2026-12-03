<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application\Configuration;

use App\Infrastructure\Config\JsonMap;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;

final class VRisingWineConfiguration
{
    private const string STOCK_START = '{{INSTANCE_DIR}}/VRisingServer -persistentDataPath ./save-data -serverName "{{SERVER_NAME}}" -gamePort {{PORT_GAME}} -queryPort {{PORT_QUERY}}';
    private const string STEAM_COMMAND = 'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 1829350';

    public static function usesWine(Instance $instance): bool
    {
        $template = $instance->getTemplate();
        if ($instance->getStorageMode() === GameserverStorageMode::Shared
            || $template->getGameKey() !== 'v_rising' || $template->getSteamAppId() !== 1829350) {
            return false;
        }
        $node = $instance->getNode();
        $os = JsonMap::strings($node->getLastHeartbeatStats())['os'] ?? JsonMap::strings($node->getMetadata())['os'] ?? 'linux';

        return strtolower($os) === 'linux'
            && trim($template->getStartParams()) === self::STOCK_START
            && $template->getInstallCommand() === self::STEAM_COMMAND.' validate +quit'
            && $template->getUpdateCommand() === self::STEAM_COMMAND.' +quit'
            && array_column($template->getRequiredPorts(), 'name') === ['game', 'query']
            && array_column($template->getRequiredPorts(), 'protocol') === ['udp', 'udp'];
    }

    public static function startupParameters(Instance $instance, string $parameters): string
    {
        if (!self::usesWine($instance)) {
            return $parameters;
        }

        return 'exec env WINEPREFIX="${HOME:?}/.wine-vrising" WINEDEBUG=-all WINEDLLOVERRIDES=\'mscoree,mshtml=\' xvfb-run -a wine ./VRisingServer.exe'
            .' -batchmode -nographics -persistentDataPath ./save-data -serverName {{arg:SERVER_NAME}} -gamePort {{PORT_GAME}} -queryPort {{PORT_QUERY}}';
    }
}
