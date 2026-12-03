<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Infrastructure\Config\JsonMap;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Application\Configuration\VRisingWineConfiguration;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Domain\Entity\PortBlock;

/** @psalm-import-type PortDefinition from MinecraftPortPlan */
final class WineSharedConfiguration
{
    private const array STOCK = [
        'v_rising' => [
            'app' => 1829350,
            'start' => '{{INSTANCE_DIR}}/VRisingServer -persistentDataPath ./save-data -serverName "{{SERVER_NAME}}" -gamePort {{PORT_GAME}} -queryPort {{PORT_QUERY}}',
            'slots' => 128,
        ],
        'enshrouded' => [
            'app' => 2278520,
            'start' => '{{INSTANCE_DIR}}/enshrouded_server -log',
            'slots' => 16,
        ],
    ];

    public static function matchesStockTemplate(Template $template): bool
    {
        $stock = self::STOCK[$template->getGameKey()] ?? null;
        if ($stock === null || $template->getSteamAppId() !== $stock['app']
            || trim($template->getStartParams()) !== $stock['start']
            || $template->getSniperProfile() !== 'steam'
            || !in_array('linux', $template->getSupportedOs(), true)
            || $template->getInstallResolver() !== []
            || array_column($template->getRequiredPorts(), 'name') !== ['game', 'query']
            || array_column($template->getRequiredPorts(), 'protocol') !== ['udp', 'udp']) {
            return false;
        }

        $command = 'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update '.$stock['app'];

        return $template->getInstallCommand() === $command.' validate +quit'
            && $template->getUpdateCommand() === $command.' +quit';
    }

    private static function active(Instance $instance): bool
    {
        $template = $instance->getTemplate();
        if (!self::matchesStockTemplate($template)) {
            return false;
        }
        if ($instance->getStorageMode() === GameserverStorageMode::Shared) {
            return true;
        }
        $node = $instance->getNode();
        $os = JsonMap::strings($node->getLastHeartbeatStats())['os'] ?? JsonMap::strings($node->getMetadata())['os'] ?? 'linux';

        return $template->getGameKey() === 'enshrouded' && strtolower($os) === 'linux';
    }

    public static function startupParameters(Instance $instance, string $parameters): string
    {
        if (!self::active($instance)) {
            return $parameters;
        }

        return match ($instance->getTemplate()->getGameKey()) {
            'v_rising' => 'exec env WINEPREFIX="${HOME:?}/.wine-vrising" WINEDEBUG=-all WINEDLLOVERRIDES=\'mscoree,mshtml=\' xvfb-run -a wine ./VRisingServer.exe'
                .' -batchmode -nographics -persistentDataPath ./save-data -serverName {{arg:SERVER_NAME}} -gamePort {{PORT_GAME}} -queryPort {{PORT_QUERY}} -rconPort {{PORT_RCON}}',
            'enshrouded' => 'exec env WINEPREFIX="${HOME:?}/.wine-enshrouded" WINEDEBUG=-all WINEDLLOVERRIDES=\'mscoree,mshtml=\' xvfb-run -a wine ./enshrouded_server.exe',
            default => $parameters,
        };
    }

    /** @return array{wine_shared_slots?:string, enshrouded_wine_slots?:string, v_rising_wine_slots?:string, game_key?:string, steam_app_id?:string} */
    public static function payload(Instance $instance): array
    {
        $standaloneVRising = VRisingWineConfiguration::usesWine($instance);
        if (!$standaloneVRising && !self::active($instance)) {
            return [];
        }
        $game = $instance->getTemplate()->getGameKey();
        $limit = self::STOCK[$game]['slots'];
        $slots = (string) max(1, min($limit, $instance->getCurrentSlots() ?: $instance->getMaxSlots()));

        if ($standaloneVRising) {
            return ['v_rising_wine_slots' => $slots];
        }
        if ($instance->getStorageMode() === GameserverStorageMode::Shared) {
            return ['wine_shared_slots' => $slots];
        }

        return ['game_key' => $game, 'steam_app_id' => (string) self::STOCK[$game]['app'], 'enshrouded_wine_slots' => $slots];
    }

    /**
     * @param list<PortDefinition> $definitions
     * @return list<PortDefinition>
     */
    public static function portDefinitions(Template $template, GameserverStorageMode $mode, array $definitions): array
    {
        if ($mode !== GameserverStorageMode::Shared || !self::matchesStockTemplate($template)
            || array_column($definitions, 'name') !== ['game', 'query']) {
            return $definitions;
        }
        if ($template->getGameKey() === 'enshrouded') {
            // Recent server builds share the same UDP port for Steam query and gameplay.
            return [$definitions[0]];
        }

        return [...$definitions, ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp']];
    }

    /** @return array{game:int,query:int}|null */
    public static function reservedGameAndQueryPorts(Instance $instance, ?PortBlock $block): ?array
    {
        if ($block === null || !self::active($instance)) {
            return null;
        }
        $game = $block->getStartPort();
        $query = $instance->getTemplate()->getGameKey() === 'v_rising' ? $game + 1 : $game;

        $last = $instance->getTemplate()->getGameKey() === 'v_rising' ? $query + 1 : $query;

        return $last <= $block->getEndPort() ? ['game' => $game, 'query' => $query] : null;
    }
}
