<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Domain\Entity\PortBlock;

/** @psalm-import-type PortDefinition from MinecraftPortPlan */
final class BohemiaSharedConfiguration
{
    private const string DAYZ_START = '{{INSTANCE_DIR}}/DayZServer -config=serverDZ.cfg -port={{PORT_GAME}}';
    private const string LEGACY_DAYZ_START = '{{INSTANCE_DIR}}/DayZServer_x64 -config=serverDZ.cfg -port={{PORT_GAME}}';
    private const string ARMA_START = '{{INSTANCE_DIR}}/arma3server_x64 -config=server.cfg -port={{PORT_GAME}} -name=server';

    public static function matchesStockRuntime(Template $template): bool
    {
        $ports = $template->getRequiredPorts();
        if (array_column($ports, 'name') !== ['game', 'query'] || array_column($ports, 'protocol') !== ['udp', 'udp']) {
            return false;
        }

        return match ($template->getGameKey()) {
            'dayz' => $template->getSteamAppId() === 223350
                && in_array(trim($template->getStartParams()), [self::DAYZ_START, self::LEGACY_DAYZ_START], true),
            'arma3' => $template->getSteamAppId() === 233780 && trim($template->getStartParams()) === self::ARMA_START,
            default => false,
        };
    }

    public static function usesManagedStartup(Instance $instance): bool
    {
        return $instance->getStorageMode() === GameserverStorageMode::Shared && self::matchesStockRuntime($instance->getTemplate());
    }

    public static function startupParameters(Instance $instance): string
    {
        // The unit gives every server its own HOME and working directory.
        // Use the Steam runtime shipped with each game inside that directory.
        $steamClient = 'mkdir -p -- .steam/sdk64 && ln -sfnT -- ../../';
        if ($instance->getTemplate()->getGameKey() === 'dayz') {
            return $steamClient.'steamclient.so .steam/sdk64/steamclient.so'
                .' && LD_LIBRARY_PATH=./ exec ./DayZServer -config=serverDZ.cfg -port={{PORT_GAME}}'
                .' -profiles=profiles -BEpath=battleye -doLogs -adminLog';
        }

        return $steamClient.'linux64/steamclient.so .steam/sdk64/steamclient.so'
            .' && LD_LIBRARY_PATH=./linux64:./ exec ./arma3server_x64 -config=server.cfg -port={{PORT_GAME}} -name=server';
    }

    /**
     * @param list<PortDefinition> $definitions
     * @return list<PortDefinition>
     */
    public static function portDefinitions(Template $template, GameserverStorageMode $mode, array $definitions): array
    {
        if ($template->getGameKey() !== 'dayz' || $mode !== GameserverStorageMode::Shared || !self::matchesStockRuntime($template)
            || array_column($definitions, 'name') !== ['game', 'query']) {
            return $definitions;
        }

        return [
            $definitions[0],
            ['name' => 'steam_network', 'label' => 'Steam networking (UDP +1)', 'protocol' => 'udp'],
            ['name' => 'client', 'label' => 'Client (UDP +2)', 'protocol' => 'udp'],
            $definitions[1],
        ];
    }

    /** @return array{game:int,query:int}|null */
    public static function reservedGameAndQueryPorts(Instance $instance, ?PortBlock $block): ?array
    {
        if ($block === null || !self::usesManagedStartup($instance)) {
            return null;
        }
        $start = $block->getStartPort();
        $dayZ = $instance->getTemplate()->getGameKey() === 'dayz';
        if ($block->getEndPort() - $start < ($dayZ ? 3 : 4)) {
            return null;
        }

        return ['game' => $start, 'query' => $start + ($dayZ ? 3 : 1)];
    }
}
