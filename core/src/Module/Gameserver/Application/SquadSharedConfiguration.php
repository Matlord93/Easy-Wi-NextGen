<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Domain\Entity\PortBlock;

/** @psalm-import-type PortDefinition from MinecraftPortPlan */
final class SquadSharedConfiguration
{
    public const string RCON_CONFIG_PATH = 'SquadGame/ServerConfig/Rcon.cfg';

    private const string STOCK_ARGUMENTS = ' Port={{PORT_GAME}} QueryPort={{PORT_QUERY}} RCONPort={{PORT_RCON}} -log -MaxPlayers={{MAX_PLAYERS}}';
    private const string STOCK_START = '{{INSTANCE_DIR}}/SquadGameServer.sh'.self::STOCK_ARGUMENTS;
    private const string STEAM_COMMAND = 'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 403240';
    // The launcher needs a shell and resolves its relative path from the game directory.
    private const string STANDALONE_LAUNCHER = 'cd -- {{arg:INSTANCE_DIR}} && exec /bin/sh ./SquadGameServer.sh';
    private const int PORT_COUNT = 6;

    /** @param list<array{role: string, protocol: string, port: int}> $reservations */
    public static function usesManagedPorts(Instance $instance, array $reservations = []): bool
    {
        $mode = $instance->getStorageMode();

        return self::matchesStockTemplate($instance->getTemplate(), $mode)
            && ($mode === GameserverStorageMode::Shared || self::hasManagedLayout(array_column($reservations, 'port', 'role')));
    }

    private static function matchesStockTemplate(Template $template, GameserverStorageMode $mode): bool
    {
        $platforms = $template->getSupportedOs();

        return $template->getGameKey() === 'squad'
            && $template->getSteamAppId() === 403240
            && trim($template->getStartParams()) === self::STOCK_START
            && array_column($template->getRequiredPorts(), 'name') === ['game', 'query', 'rcon']
            && array_column($template->getRequiredPorts(), 'protocol') === ['udp', 'udp', 'tcp']
            && ($mode === GameserverStorageMode::Shared || (
                ($platforms === [] || in_array('linux', $platforms, true))
                && $template->getSniperProfile() === 'steam'
                && $template->getInstallResolver() === []
                && trim($template->getInstallCommand()) === self::STEAM_COMMAND.' validate +quit'
                && trim($template->getUpdateCommand()) === self::STEAM_COMMAND.' +quit'
            ));
    }

    public static function startupParameters(Instance $instance): string
    {
        $launcher = $instance->getStorageMode() === GameserverStorageMode::Shared
            ? 'exec {{arg:INSTANCE_DIR}}/SquadGame/Binaries/Linux/SquadGameServer SquadGame'
            : self::STANDALONE_LAUNCHER;

        return $launcher.' Port={{PORT_GAME}} QueryPort={{PORT_QUERY}}'
            .' RCONPORT={{PORT_RCON}} beaconport={{PORT_BEACON}} FIXEDMAXPLAYERS='.$instance->getCurrentSlots().' RANDOM=NONE -log';
    }

    public static function legacyStartupParameters(Instance $instance, string $parameters): string
    {
        $mode = $instance->getStorageMode();
        if ($mode === GameserverStorageMode::Shared || !self::matchesStockTemplate($instance->getTemplate(), $mode)
            || trim($parameters) !== self::STOCK_START) {
            return $parameters;
        }

        return self::STANDALONE_LAUNCHER.self::STOCK_ARGUMENTS;
    }

    public static function managesRconFile(Instance $instance, string $path): bool
    {
        // Use the strict stock Linux classifier for the editor in every storage mode.
        if (!self::matchesStockTemplate($instance->getTemplate(), GameserverStorageMode::Dedicated)) {
            return false;
        }

        $segments = array_map('trim', explode('/', str_replace('\\', '/', $path)));

        return implode('/', array_filter($segments, static fn (string $segment): bool => $segment !== '' && $segment !== '.')) === self::RCON_CONFIG_PATH;
    }

    /** @return array{path: string, label: string, format: string, schema: array<string, array<string, mixed>>} */
    public static function rconFileDefinition(): array
    {
        return [
            'path' => self::RCON_CONFIG_PATH,
            'label' => 'RCON-Fernverwaltung',
            'format' => 'ini',
            'schema' => [
                'Password' => [
                    'label' => 'RCON-Passwort',
                    'description' => 'Schützt die Fernverwaltung. Ein leeres Passwort deaktiviert RCON.',
                    'category' => 'Sicherheit',
                    'type' => 'password',
                ],
                'MaxConnections' => [
                    'label' => 'Gleichzeitige RCON-Verbindungen',
                    'description' => 'Maximale Anzahl gleichzeitiger Verbindungen zur Fernverwaltung.',
                    'category' => 'Verbindungen',
                    'type' => 'integer',
                ],
                'MaxConnectionsFromSameHost' => [
                    'label' => 'RCON-Verbindungen je IP-Adresse',
                    'description' => 'Maximale Anzahl gleichzeitiger Verbindungen von derselben IP-Adresse.',
                    'category' => 'Verbindungen',
                    'type' => 'integer',
                ],
                'ConnectionTimeout' => [
                    'label' => 'Leerlauf-Zeitlimit (Sekunden)',
                    'description' => 'Zeit bis zum Trennen einer inaktiven Verbindung. 0 deaktiviert das Zeitlimit.',
                    'category' => 'Verbindungen',
                    'type' => 'integer',
                    'min' => 0,
                    'max' => 86400,
                ],
                'AuthenticationTimeout' => [
                    'label' => 'Anmelde-Zeitlimit (Sekunden)',
                    'description' => 'Zeit für die Anmeldung nach dem Verbindungsaufbau. 0 deaktiviert das Zeitlimit.',
                    'category' => 'Sicherheit',
                    'type' => 'integer',
                    'min' => 0,
                    'max' => 3600,
                ],
                'SecondsBeforeTimeoutCheck' => [
                    'label' => 'Keepalive-Intervall (Sekunden)',
                    'description' => 'Wartezeit vor der TCP-Prüfung einer inaktiven Verbindung.',
                    'category' => 'Verbindungen',
                    'type' => 'integer',
                    'min' => 30,
                    'max' => 3600,
                ],
            ],
        ];
    }

    /**
     * @param list<PortDefinition> $definitions
     * @return list<PortDefinition>
     */
    public static function portDefinitions(Template $template, GameserverStorageMode $mode, array $definitions, ?int $existingPortCount = null): array
    {
        if (!self::matchesStockTemplate($template, $mode) || array_column($definitions, 'name') !== ['game', 'query', 'rcon']) {
            return $definitions;
        }
        if ($mode !== GameserverStorageMode::Shared && $existingPortCount !== null && $existingPortCount < self::PORT_COUNT) {
            // Existing short leases retain their original role assignments.
            return $definitions;
        }

        return [
            $definitions[0],
            ['name' => 'game_follower', 'label' => 'Game (UDP +1)', 'protocol' => 'udp'],
            $definitions[1],
            ['name' => 'query_follower', 'label' => 'Query (+1)', 'protocol' => 'udp'],
            $definitions[2],
            ['name' => 'beacon', 'label' => 'Beacon', 'protocol' => 'udp'],
        ];
    }

    /**
     * @param list<array{role: string, protocol: string, port: int}> $reservations
     * @return list<array{role: string, protocol: string, port: int}>
     */
    public static function withAdditionalProtocols(Instance $instance, array $reservations): array
    {
        if (!self::matchesStockTemplate($instance->getTemplate(), $instance->getStorageMode())) {
            return $reservations;
        }
        $ports = array_column($reservations, 'port', 'role');
        if (!self::hasManagedLayout($ports)) {
            return $reservations;
        }

        foreach (['query' => 'tcp', 'query_follower' => 'tcp', 'rcon' => 'udp', 'beacon' => 'tcp'] as $role => $protocol) {
            $additionalRole = $role.'_'.$protocol;
            if (isset($ports[$role]) && !isset($ports[$additionalRole])) {
                $reservations[] = ['role' => $additionalRole, 'protocol' => $protocol, 'port' => $ports[$role]];
            }
        }

        return $reservations;
    }

    public static function reservedQueryPort(Instance $instance, ?PortBlock $block): ?int
    {
        if (!self::matchesStockTemplate($instance->getTemplate(), $instance->getStorageMode()) || $block === null
            || $block->getEndPort() - $block->getStartPort() + 1 < self::PORT_COUNT) {
            return null;
        }

        return $block->getStartPort() + 2;
    }

    /** @param array<array-key, int> $ports */
    private static function hasManagedLayout(array $ports): bool
    {
        return isset($ports['game'], $ports['game_follower'], $ports['query'], $ports['query_follower'], $ports['rcon'], $ports['beacon'])
            && [$ports['game_follower'], $ports['query'], $ports['query_follower'], $ports['rcon'], $ports['beacon']]
                === range($ports['game'] + 1, $ports['game'] + self::PORT_COUNT - 1);
    }
}
