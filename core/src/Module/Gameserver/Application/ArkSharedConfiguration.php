<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Domain\Entity\PortBlock;

final class ArkSharedConfiguration
{
    public const string LEGACY_START = '{{INSTANCE_DIR}}/ShooterGameServer TheIsland?SessionName={{SERVER_NAME}}?Port={{PORT_GAME}}?QueryPort={{PORT_QUERY}}?RCONPort={{PORT_RCON}}?MaxPlayers=70?listen -log';
    private const string NATIVE_DIRECTORY = 'cd -- {{arg:INSTANCE_DIR}}/ShooterGame/Binaries/Linux';
    private const string NATIVE_START_COMMAND = "exec ./ShooterGameServer 'TheIsland?SessionName='{{ark-session:SERVER_NAME}}'"
        .'?Port={{PORT_GAME}}?QueryPort={{PORT_QUERY}}';
    // Steam's Linux depot does not always mark the binary executable.
    public const string NATIVE_START = self::NATIVE_DIRECTORY
        .' && (test -x ./ShooterGameServer || chmod u+x -- ./ShooterGameServer) && '
        .self::NATIVE_START_COMMAND."?RCONPort={{PORT_RCON}}?MaxPlayers=70?listen' -log";

    public static function usesManagedPorts(Instance $instance): bool
    {
        return self::usesSharedStockTemplate($instance->getTemplate(), $instance->getStorageMode());
    }

    private static function usesSharedStockTemplate(Template $template, GameserverStorageMode $mode): bool
    {
        return $mode === GameserverStorageMode::Shared && self::matchesStockRuntime($template);
    }

    public static function matchesStockRuntime(Template $template): bool
    {
        return $template->getGameKey() === 'ark'
            && $template->getSteamAppId() === 376030
            && in_array('linux', $template->getSupportedOs(), true)
            && in_array(trim($template->getStartParams()), [self::LEGACY_START, self::NATIVE_START], true)
            && array_column($template->getRequiredPorts(), 'name') === ['game', 'query', 'rcon']
            && array_column($template->getRequiredPorts(), 'protocol') === ['udp', 'udp', 'tcp'];
    }

    public static function startupParameters(Instance $instance, string $parameters): string
    {
        if (!self::matchesStockRuntime($instance->getTemplate())
            || !in_array(trim($parameters), [self::LEGACY_START, self::NATIVE_START], true)) {
            return $parameters;
        }

        if ($instance->getStorageMode() !== GameserverStorageMode::Shared) {
            return str_replace('?MaxPlayers=70?', '?MaxPlayers='.$instance->getCurrentSlots().'?', self::NATIVE_START);
        }

        return self::NATIVE_DIRECTORY.' && '.self::NATIVE_START_COMMAND.'?RCONEnabled=True?RCONPort={{PORT_RCON}}'
            .'?MaxPlayers='.$instance->getCurrentSlots()
            ."?listen?ServerAdminPassword='{{depot-password:ARK_ADMIN_PASSWORD}} -log";
    }

    /**
     * @param list<array{name: string, protocol: string, ...<array-key, mixed>}> $definitions
     * @return list<array{name: string, protocol: string, ...<array-key, mixed>}>
     */
    public static function portDefinitions(Template $template, GameserverStorageMode $mode, array $definitions): array
    {
        if (!self::usesSharedStockTemplate($template, $mode) || array_column($definitions, 'name') !== ['game', 'query', 'rcon']) {
            return $definitions;
        }

        // The middle number serves RCON over TCP and the mandatory game peer over UDP.
        return [$definitions[0], $definitions[2], $definitions[1]];
    }

    /**
     * @param list<array{role: string, protocol: string, port: int}> $reservations
     * @return list<array{role: string, protocol: string, port: int}>
     */
    public static function withPeerPort(Instance $instance, array $reservations): array
    {
        if (!self::usesManagedPorts($instance)) {
            return $reservations;
        }

        $ports = array_column($reservations, 'port', 'role');
        if (isset($ports['peer']) || !isset($ports['game'], $ports['rcon'], $ports['query'])
            || $ports['rcon'] !== $ports['game'] + 1 || $ports['query'] !== $ports['game'] + 2) {
            return $reservations;
        }

        $reservations[] = ['role' => 'peer', 'protocol' => 'udp', 'port' => $ports['rcon']];

        return $reservations;
    }

    /** @return array{game: int, query: int}|null */
    public static function reservedGameAndQueryPorts(Instance $instance, ?PortBlock $block): ?array
    {
        if ($block === null || $block->getEndPort() - $block->getStartPort() < 2 || !self::matchesStockRuntime($instance->getTemplate())) {
            return null;
        }

        $game = $block->getStartPort();
        // Follow the existing reservation order used by the launcher's PORT_QUERY.
        $queryOffset = $instance->getStorageMode() === GameserverStorageMode::Shared ? 2 : 1;

        return ['game' => $game, 'query' => $game + $queryOffset];
    }
}
