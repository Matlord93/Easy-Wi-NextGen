<?php

declare(strict_types=1);

namespace App\Module\Core\Application;

use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Application\ArkSharedConfiguration;
use App\Module\Gameserver\Application\BohemiaSharedConfiguration;
use App\Module\Gameserver\Application\ConanEnhancedSharedConfiguration;
use App\Module\Gameserver\Application\Configuration\SourceServerSetup;
use App\Module\Gameserver\Application\HytaleSharedConfiguration;
use App\Module\Gameserver\Application\WindroseSharedConfiguration;

/**
 * @psalm-type TemplateSeed = array{
 *     game_key: string,
 *     display_name: string,
 *     description: string|null,
 *     steam_app_id: int|null,
 *     sniper_profile: string|null,
 *     required_ports: array<int, array<string, mixed>>,
 *     start_params: string,
 *     env_vars: array<int, array<string, mixed>>,
 *     config_files: array<int, array<string, mixed>>,
 *     plugin_paths: array<int, string>,
 *     fastdl_settings: array<string, mixed>,
 *     install_command: string,
 *     update_command: string,
 *     install_resolver: array<string, mixed>,
 *     allowed_switch_flags: array<int, string>,
 *     supported_os: array<int, string>|null,
 *     requirement_vars?: array<int, array<string, mixed>>,
 *     requirement_secrets?: array<int, array<string, mixed>>,
 *     requirements?: array<string, mixed>,
 *     port_profile?: array<int, array<string, mixed>>,
 *     shared_paths?: array<int, array<string, mixed>>,
 * }
 */
final class GameTemplateSeedCatalog
{
    /**
     * Select only official depot-only recipes whose persisted install behavior is unchanged.
     *
     * @return array{steam_app_id: int, platforms: non-empty-list<'linux'|'windows'>}|null
     */
    public function trustedDepotCacheRecipe(Template $template, bool $requireCanonicalStart = false): ?array
    {
        $steamAppId = $template->getSteamAppId();
        if ($steamAppId === null || $template->getSniperProfile() !== 'steam'
            || $template->getInstallResolver() !== [] || !in_array('linux', $template->getSupportedOs(), true)) {
            return null;
        }

        $gameKey = $template->getGameKey();
        if (in_array($gameKey, ['v_rising', 'enshrouded'], true)) {
            return $requireCanonicalStart && $this->matchesOfficialArchiveTemplate($template)
                ? ['steam_app_id' => $steamAppId, 'platforms' => ['windows']]
                : null;
        }
        if (in_array($gameKey, ['dayz', 'arma3'], true)) {
            return null;
        }
        if ($requireCanonicalStart && in_array($gameKey, ['satisfactory', 'valheim', 'project_zomboid'], true)) {
            $requiredPorts = $template->getRequiredPorts();
            if (count($requiredPorts) !== 2 || array_column($requiredPorts, 'name') !== ['game', 'query']) {
                return null;
            }
            if ($gameKey !== 'satisfactory' && array_column($requiredPorts, 'protocol') !== ['udp', 'udp']) {
                return null;
            }
        }
        if ($requireCanonicalStart && in_array($gameKey, ['ark', 'seven_days_to_die', 'squad'], true)) {
            $requiredPorts = $template->getRequiredPorts();
            if (array_column($requiredPorts, 'name') !== ['game', 'query', 'rcon']
                || array_column($requiredPorts, 'protocol') !== ['udp', 'udp', 'tcp']) {
                return null;
            }
        }
        if ($requireCanonicalStart && $gameKey === 'conan_exiles' && !ConanEnhancedSharedConfiguration::matchesStockRuntime($template)) {
            return null;
        }
        if ($requireCanonicalStart && $gameKey === 'ark' && !ArkSharedConfiguration::matchesStockRuntime($template)) {
            return null;
        }
        // The native L4D2 seed downloads Windows content before the Linux depot.
        $platforms = $gameKey === 'l4d2' ? ['windows', 'linux'] : ['linux'];
        $depotCommands = [];
        foreach ($platforms as $platform) {
            $platformOption = $gameKey === 'l4d2' ? ' +@sSteamCmdForcePlatformType '.$platform : '';
            $depotCommands[] = 'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}}'.$platformOption.' +app_update '.$steamAppId.' +quit';
        }
        $updateCommand = implode(' && ', $depotCommands);
        $installCommand = str_replace(' +quit', ' validate +quit', $updateCommand);
        if ($template->getInstallCommand() !== $installCommand || $template->getUpdateCommand() !== $updateCommand) {
            return null;
        }

        foreach ($this->listTemplates() as $seed) {
            if ($seed['game_key'] === $gameKey && $seed['steam_app_id'] === $steamAppId
                && $seed['sniper_profile'] === 'steam' && $seed['install_resolver'] === []
                && in_array('linux', $seed['supported_os'] ?? ['linux'], true)
                && $seed['install_command'] === $installCommand && $seed['update_command'] === $updateCommand
                && (!$requireCanonicalStart || in_array($gameKey, ['ark', 'conan_exiles'], true)
                    || trim($seed['start_params']) === trim($template->getStartParams()))) {
                return ['steam_app_id' => $steamAppId, 'platforms' => $platforms];
            }
        }

        return null;
    }

    public function matchesOfficialArchiveTemplate(Template $template): bool
    {
        if ($template->getInstallResolver() !== [] || !in_array('linux', $template->getSupportedOs(), true)) {
            return false;
        }
        if ($template->getGameKey() === 'windrose') {
            return WindroseSharedConfiguration::matchesStockRuntime($template)
                && WindroseSharedConfiguration::matchesStockSteamCommands($template);
        }
        $ports = $template->getRequiredPorts();
        foreach ($this->listTemplates() as $seed) {
            if ($seed['game_key'] === $template->getGameKey()
                && $seed['steam_app_id'] === $template->getSteamAppId()
                && $seed['sniper_profile'] === $template->getSniperProfile()
                && $seed['install_command'] === $template->getInstallCommand()
                && $seed['update_command'] === $template->getUpdateCommand()
                && (trim($seed['start_params']) === trim($template->getStartParams())
                    || BohemiaSharedConfiguration::matchesStockRuntime($template))
                && array_column($seed['required_ports'], 'name') === array_column($ports, 'name')
                && array_column($seed['required_ports'], 'protocol') === array_column($ports, 'protocol')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<TemplateSeed>
     */
    public function listTemplates(): array
    {
        $fastdl = $this->defaultFastdlSettings();

        $templates = [
            $this->template(
                'cs2',
                'Counter-Strike 2 Dedicated Server',
                'SteamCMD install with Metamod + CounterStrikeSharp ready.',
                730,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/game/cs2.sh -dedicated +ip 0.0.0.0 -port {{PORT_GAME}} -maxplayers {{MAX_PLAYERS}} +map {{MAP}} +servercfgfile server.cfg -condebug +sv_logfile 1 +game_type {{GAME_TYPE}} +game_mode {{GAME_MODE}} +sv_setsteamaccount {{STEAM_GSLT}} -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi CS2'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'STEAM_GSLT', 'value' => ''],
                    ['key' => 'MAX_PLAYERS', 'value' => '16'],
                    ['key' => 'MAP', 'value' => 'de_dust2'],
                    ['key' => 'GAME_TYPE', 'value' => '0'],
                    ['key' => 'GAME_MODE', 'value' => '0'],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'game/csgo/cfg/server.cfg',
                        'description' => 'Base server configuration',
                        'contents' => "hostname \"{{SERVER_NAME}}\"\nrcon_password \"{{RCON_PASSWORD}}\"\nsv_password \"{{SERVER_PASSWORD}}\"                // optional: Passwort für Spieler (leer = öffentlich)\ngame_type {{GAME_TYPE}}\ngame_mode {{GAME_MODE}}\n",
                    ],
                ],
                [
                    'game/csgo/addons/metamod',
                    'game/csgo/addons/counterstrikesharp',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 730 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 730 +quit',
                ['+map', '-maxplayers', '+game_type', '+game_mode'],
            ),
            $this->template(
                'csgo_legacy',
                'Counter-Strike: Global Offensive (Legacy)',
                'Legacy CS:GO server for legacy mod stacks.',
                740,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                    ['name' => 'tv', 'label' => 'SourceTV', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/srcds_run -game csgo -console -usercon -tickrate {{TICKRATE}} -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +rcon_port {{PORT_RCON}} +tv_port {{PORT_TV}} -maxplayers_override {{MAX_PLAYERS}} +map {{MAP}} +sv_setsteamaccount {{STEAM_GSLT}} +hostname "{{SERVER_NAME}}" +rcon_password "{{RCON_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi CSGO'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'MAX_PLAYERS', 'value' => '16'],
                    ['key' => 'MAP', 'value' => 'de_dust2'],
                    ['key' => 'TICKRATE', 'value' => '128'],
                    ['key' => 'STEAM_GSLT', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'csgo/cfg/server.cfg',
                        'description' => 'Base server configuration',
                        'contents' => "hostname \"{{SERVER_NAME}}\"\nrcon_password \"{{RCON_PASSWORD}}\"\nsv_password \"{{SERVER_PASSWORD}}\"\nsv_lan 0\n",
                    ],
                ],
                [
                    'csgo/addons/metamod',
                    'csgo/addons/sourcemod',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 740 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 740 +quit',
                ['+map', '+maxplayers', '+game_type', '+game_mode'],
            ),
            $this->template(
                'rust',
                'Rust Dedicated Server',
                'SteamCMD install with optional Oxide/uMod hooks.',
                258550,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/RustDedicated -batchmode +server.port {{PORT_GAME}} +server.queryport {{PORT_QUERY}} +rcon.port {{PORT_RCON}} +server.hostname "{{SERVER_NAME}}" +rcon.password "{{RCON_PASSWORD}}" +server.maxplayers 50',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Rust'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                ],
                [
                    [
                        'path' => 'server/cfg/server.cfg',
                        'description' => 'Server configuration overrides',
                    ],
                ],
                [
                    'oxide/plugins',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 258550 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 258550 +quit',
                ['+server.level', '+server.seed'],
            ),
            $this->template(
                'ark',
                'ARK: Survival Evolved',
                'SteamCMD install with default Linux server config paths.',
                376030,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                ArkSharedConfiguration::NATIVE_START,
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi ARK'],
                    ['key' => 'ADMIN_PASSWORD', 'value' => 'change-me'],
                ],
                [
                    [
                        'path' => 'ShooterGame/Saved/Config/LinuxServer/GameUserSettings.ini',
                        'description' => 'Server session settings',
                    ],
                    [
                        'path' => 'ShooterGame/Saved/Config/LinuxServer/Game.ini',
                        'description' => 'Gameplay rules',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 376030 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 376030 +quit',
                [],
            ),
            $this->template(
                'valheim',
                'Valheim Dedicated Server',
                'SteamCMD install with fixed start params.',
                896660,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/valheim_server.x86_64 -name "{{SERVER_NAME}}" -port {{PORT_GAME}} -world "{{WORLD_NAME}}" -password "{{SERVER_PASSWORD}}" -public 1',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Valheim'],
                    ['key' => 'WORLD_NAME', 'value' => 'Dedicated'],
                    ['key' => 'SERVER_PASSWORD', 'value' => 'change-me'],
                ],
                [],
                [],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 896660 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 896660 +quit',
                [],
            ),
            $this->template(
                'satisfactory',
                'Satisfactory Dedicated Server',
                'SteamCMD install with default server settings paths.',
                1690800,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/FactoryServer.sh -log -unattended',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Satisfactory'],
                ],
                [
                    [
                        'path' => 'FactoryGame/Saved/Config/LinuxServer/ServerSettings.ini',
                        'description' => 'Server settings',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 1690800 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 1690800 +quit',
                [],
            ),
            $this->template(
                'palworld',
                'Palworld Dedicated Server',
                'SteamCMD install with default Palworld settings.',
                2394010,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/PalServer.sh -useperfthreads -NoAsyncLoadingThread -UseMultithreadForDS -port {{PORT_GAME}} -queryport {{PORT_QUERY}} -servername "{{SERVER_NAME}}" -serverpassword "{{SERVER_PASSWORD}}"',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Palworld'],
                    ['key' => 'SERVER_PASSWORD', 'value' => 'change-me'],
                ],
                [
                    [
                        'path' => 'Pal/Saved/Config/LinuxServer/PalWorldSettings.ini',
                        'description' => 'Palworld server settings',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 2394010 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 2394010 +quit',
                [],
            ),
            $this->template(
                'palworld_windows',
                'Palworld Dedicated Server (Windows)',
                'SteamCMD install with Windows server binary.',
                2394010,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/PalServer.exe -port {{PORT_GAME}} -queryport {{PORT_QUERY}} -servername "{{SERVER_NAME}}" -serverpassword "{{SERVER_PASSWORD}}"',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Palworld'],
                    ['key' => 'SERVER_PASSWORD', 'value' => 'change-me'],
                ],
                [
                    [
                        'path' => 'Pal/Saved/Config/WindowsServer/PalWorldSettings.ini',
                        'description' => 'Palworld server settings',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 2394010 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 2394010 +quit',
                [],
            ),
            $this->template(
                'valheim_windows',
                'Valheim Dedicated Server (Windows)',
                'SteamCMD install with Windows server executable.',
                896660,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/valheim_server.exe -name "{{SERVER_NAME}}" -port {{PORT_GAME}} -world "{{WORLD_NAME}}" -password "{{SERVER_PASSWORD}}" -public 1',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Valheim'],
                    ['key' => 'WORLD_NAME', 'value' => 'Dedicated'],
                    ['key' => 'SERVER_PASSWORD', 'value' => 'change-me'],
                ],
                [],
                [],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 896660 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 896660 +quit',
                [],
            ),
            $this->template(
                'satisfactory_windows',
                'Satisfactory Dedicated Server (Windows)',
                'SteamCMD install with Windows server executable.',
                1690800,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/FactoryServer.exe -log -unattended',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Satisfactory'],
                ],
                [
                    [
                        'path' => 'FactoryGame/Saved/Config/WindowsServer/ServerSettings.ini',
                        'description' => 'Server settings',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 1690800 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 1690800 +quit',
                [],
            ),
            $this->template(
                'dayz',
                'DayZ Dedicated Server',
                'SteamCMD install with basic serverDZ.cfg.',
                223350,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/DayZServer -config=serverDZ.cfg -port={{PORT_GAME}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi DayZ'],
                ],
                [
                    [
                        'path' => 'serverDZ.cfg',
                        'description' => 'Server configuration',
                    ],
                ],
                [
                    'mods',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 223350 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 223350 +quit',
                [],
            ),
            $this->template(
                'dayz_windows',
                'DayZ Dedicated Server (Windows)',
                'SteamCMD install with Windows server binary.',
                223350,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/DayZServer_x64.exe -config=serverDZ.cfg -port={{PORT_GAME}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi DayZ'],
                ],
                [
                    [
                        'path' => 'serverDZ.cfg',
                        'description' => 'Server configuration',
                    ],
                ],
                [
                    'mods',
                ],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 223350 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 223350 +quit',
                [],
            ),
            $this->template(
                'v_rising',
                'V Rising Dedicated Server',
                'SteamCMD install with standard server config.',
                1829350,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/VRisingServer -persistentDataPath ./save-data -serverName "{{SERVER_NAME}}" -gamePort {{PORT_GAME}} -queryPort {{PORT_QUERY}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi V Rising'],
                ],
                [
                    [
                        'path' => 'save-data/Settings/ServerHostSettings.json',
                        'description' => 'Server host settings',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 1829350 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 1829350 +quit',
                [],
            ),
            $this->template(
                'v_rising_windows',
                'V Rising Dedicated Server (Windows)',
                'SteamCMD install with Windows server binary.',
                1829350,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/VRisingServer.exe -persistentDataPath .\\save-data -serverName "{{SERVER_NAME}}" -gamePort {{PORT_GAME}} -queryPort {{PORT_QUERY}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi V Rising'],
                ],
                [
                    [
                        'path' => 'save-data/Settings/ServerHostSettings.json',
                        'description' => 'Server host settings',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 1829350 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 1829350 +quit',
                [],
            ),
            $this->template(
                'enshrouded_windows',
                'Enshrouded Dedicated Server (Windows)',
                'SteamCMD install with Windows server binary.',
                2278520,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/enshrouded_server.exe -log',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Enshrouded'],
                ],
                [
                    [
                        'path' => 'enshrouded_server.json',
                        'description' => 'Server configuration',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 2278520 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 2278520 +quit',
                [],
            ),
            $this->template(
                'garrys_mod',
                "Garry's Mod Dedicated Server",
                'SteamCMD install with standard Source DS layout.',
                4020,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'tv', 'label' => 'SourceTV', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/srcds_run -game garrysmod -console -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +tv_port {{PORT_TV}} +map gm_construct +maxplayers {{MAX_PLAYERS}} +hostname "{{SERVER_NAME}}" +sv_password "{{SERVER_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Garry\'s Mod'],
                    ['key' => 'MAX_PLAYERS', 'value' => '24'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'garrysmod/cfg/server.cfg',
                        'description' => 'Base server configuration',
                        'contents' => "hostname \"{{SERVER_NAME}}\"\nsv_lan 0\n",
                    ],
                ],
                [
                    'garrysmod/addons',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 4020 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 4020 +quit',
                ['+map', '+maxplayers', '+game_type', '+game_mode'],
            ),
            $this->template(
                'terraria',
                'Terraria Dedicated Server',
                'SteamCMD install with config-based server setup.',
                105600,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/TerrariaServer.bin.x86_64 -config serverconfig.txt',
                [
                    ['key' => 'WORLD_NAME', 'value' => 'EasyWiWorld'],
                    ['key' => 'MAX_PLAYERS', 'value' => '16'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                ],
                [
                    [
                        'path' => 'serverconfig.txt',
                        'description' => 'Terraria server configuration',
                        'contents' => "world=worlds/{{WORLD_NAME}}.wld\nmaxplayers={{MAX_PLAYERS}}\nport={{PORT_GAME}}\npassword={{SERVER_PASSWORD}}\n",
                    ],
                ],
                [],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 105600 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 105600 +quit',
                [],
            ),
            $this->template(
                'seven_days_to_die',
                '7 Days to Die Dedicated Server',
                'SteamCMD install with XML-based configuration.',
                294420,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Steam (UDP) / Web Dashboard (TCP)', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'LiteNetLib (UDP) / Telnet (TCP)', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/startserver.sh -configfile=serverconfig.xml -quit -batchmode -nographics -dedicated',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi 7DTD'],
                    ['key' => 'MAX_PLAYERS', 'value' => '12'],
                ],
                [
                    [
                        'path' => 'serverconfig.xml',
                        'description' => 'Server configuration',
                    ],
                ],
                [
                    'Mods',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 294420 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 294420 +quit',
                [],
            ),
            $this->template(
                'factorio',
                'Factorio Dedicated Server',
                'SteamCMD install with JSON server settings.',
                427520,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/bin/x64/factorio --start-server save.zip --server-settings server-settings.json --port {{PORT_GAME}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Factorio'],
                ],
                [
                    [
                        'path' => 'server-settings.json',
                        'description' => 'Server settings',
                        'contents' => "{\n  \"name\": \"{{SERVER_NAME}}\",\n  \"description\": \"Easy-Wi Factorio Server\",\n  \"max_players\": 20\n}\n",
                    ],
                ],
                [],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 427520 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 427520 +quit',
                [],
            ),
            $this->template(
                'project_zomboid',
                'Project Zomboid Dedicated Server',
                'SteamCMD install with standard Linux server scripts.',
                380870,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/start-server.sh -servername "{{SERVER_NAME}}" -adminpassword "{{ADMIN_PASSWORD}}"',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Zomboid'],
                    ['key' => 'ADMIN_PASSWORD', 'value' => 'change-me'],
                ],
                [
                    [
                        'path' => 'Zomboid/Server/server.ini',
                        'description' => 'Server configuration',
                    ],
                ],
                [
                    'Zomboid/mods',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 380870 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 380870 +quit',
                [],
            ),
            $this->template(
                'project_zomboid_windows',
                'Project Zomboid Dedicated Server (Windows)',
                'SteamCMD install with Windows server scripts.',
                380870,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/StartServer64.bat -servername "{{SERVER_NAME}}" -adminpassword "{{ADMIN_PASSWORD}}"',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Zomboid'],
                    ['key' => 'ADMIN_PASSWORD', 'value' => 'change-me'],
                ],
                [
                    [
                        'path' => 'Zomboid/Server/server.ini',
                        'description' => 'Server configuration',
                    ],
                ],
                [
                    'Zomboid/mods',
                ],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 380870 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 380870 +quit',
                [],
            ),
            $this->template(
                'conan_exiles',
                'Conan Exiles Dedicated Server',
                'SteamCMD install with default Linux config paths.',
                443030,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                ConanEnhancedSharedConfiguration::NATIVE_START,
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Conan Exiles'],
                ],
                [
                    [
                        'path' => 'ConanSandbox/Saved/Config/LinuxServer/ServerSettings.ini',
                        'description' => 'Server settings',
                    ],
                ],
                [
                    'ConanSandbox/Mods',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 443030 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 443030 +quit',
                [],
            ),
            $this->template(
                'conan_exiles_windows',
                'Conan Exiles Dedicated Server (Windows)',
                'SteamCMD install with Windows config paths.',
                443030,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/ConanSandboxServer.exe -log -Port={{PORT_GAME}} -QueryPort={{PORT_QUERY}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Conan Exiles'],
                ],
                [
                    [
                        'path' => 'ConanSandbox/Saved/Config/WindowsServer/ServerSettings.ini',
                        'description' => 'Server settings',
                    ],
                ],
                [
                    'ConanSandbox/Mods',
                ],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 443030 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 443030 +quit',
                [],
            ),
            $this->template(
                'arma3',
                'Arma 3 Dedicated Server',
                'SteamCMD install with standard Linux server config.',
                233780,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/arma3server_x64 -config=server.cfg -port={{PORT_GAME}} -name=server',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Arma 3'],
                ],
                [
                    [
                        'path' => 'server.cfg',
                        'description' => 'Server configuration',
                        'contents' => "hostname=\"{{SERVER_NAME}}\";\nmaxPlayers=40;\n",
                    ],
                ],
                [
                    'mods',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 233780 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 233780 +quit',
                [],
            ),
            $this->template(
                'arma3_windows',
                'Arma 3 Dedicated Server (Windows)',
                'SteamCMD install with Windows server config.',
                233780,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/arma3server_x64.exe -config=server.cfg -port={{PORT_GAME}} -name=server',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Arma 3'],
                ],
                [
                    [
                        'path' => 'server.cfg',
                        'description' => 'Server configuration',
                        'contents' => "hostname=\"{{SERVER_NAME}}\"\nmaxPlayers=40;\n",
                    ],
                ],
                [
                    'mods',
                ],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 233780 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 233780 +quit',
                [],
            ),
            $this->template(
                'cs2_windows',
                'Counter-Strike 2 Dedicated Server (Windows)',
                'SteamCMD install with Windows server binary.',
                730,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/game/bin/win64/cs2.exe -dedicated +ip 0.0.0.0 -port {{PORT_GAME}} -maxplayers {{MAX_PLAYERS}} +map {{MAP}} +servercfgfile server.cfg -condebug +sv_logfile 1 +game_type {{GAME_TYPE}} +game_mode {{GAME_MODE}} +sv_setsteamaccount {{STEAM_GSLT}} -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi CS2'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'STEAM_GSLT', 'value' => ''],
                    ['key' => 'MAX_PLAYERS', 'value' => '16'],
                    ['key' => 'MAP', 'value' => 'de_dust2'],
                    ['key' => 'TICKRATE', 'value' => '128'],
                    ['key' => 'GAME_TYPE', 'value' => '0'],
                    ['key' => 'GAME_MODE', 'value' => '0'],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'game/csgo/cfg/server.cfg',
                        'description' => 'Base server configuration',
                        'contents' => "hostname \"{{SERVER_NAME}}\"\nrcon_password \"{{RCON_PASSWORD}}\"\nsv_password \"{{SERVER_PASSWORD}}\"                // optional: Passwort für Spieler (leer = öffentlich)\ngame_type {{GAME_TYPE}}\ngame_mode {{GAME_MODE}}\n",
                    ],
                ],
                [
                    'game/csgo/addons/metamod',
                    'game/csgo/addons/counterstrikesharp',
                ],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 730 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 730 +quit',
                ['+map', '-maxplayers', '+game_type', '+game_mode'],
            ),
            $this->template(
                'csgo_legacy_windows',
                'Counter-Strike: Global Offensive (Legacy, Windows)',
                'Legacy CSGO dedicated server template for Windows.',
                740,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                    ['name' => 'tv', 'label' => 'SourceTV', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/srcds.exe -game csgo -console -usercon -tickrate 128 -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +rcon_port {{PORT_RCON}} +tv_port {{PORT_TV}} +map de_dust2 +sv_setsteamaccount {{STEAM_GSLT}} +hostname "{{SERVER_NAME}}" +rcon_password "{{RCON_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi CSGO'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'STEAM_GSLT', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'csgo/cfg/server.cfg',
                        'description' => 'Base server configuration',
                        'contents' => "hostname \"{{SERVER_NAME}}\"\nrcon_password \"{{RCON_PASSWORD}}\"\nsv_password \"{{SERVER_PASSWORD}}\"\nsv_lan 0\n",
                    ],
                ],
                [
                    'csgo/addons/metamod',
                    'csgo/addons/sourcemod',
                ],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 740 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 740 +quit',
                ['+map', '+maxplayers'],
            ),
            $this->template(
                'tf2',
                'Team Fortress 2 Dedicated Server',
                'SteamCMD install with base server config.',
                232250,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/srcds_run -game tf -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +rcon_port {{PORT_RCON}} +map ctf_2fort +maxplayers {{MAX_PLAYERS}} +hostname "{{SERVER_NAME}}" +rcon_password "{{RCON_PASSWORD}}" +sv_password "{{SERVER_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi TF2'],
                    ['key' => 'MAX_PLAYERS', 'value' => '24'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'tf/cfg/server.cfg',
                        'description' => 'Base server configuration',
                    ],
                ],
                [
                    'tf/addons/metamod',
                    'tf/addons/sourcemod',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232250 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232250 +quit',
                ['+map', '+maxplayers'],
            ),
            $this->template(
                'tf2_windows',
                'Team Fortress 2 Dedicated Server (Windows)',
                'SteamCMD install with Windows server binary.',
                232250,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/srcds.exe -game tf -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +rcon_port {{PORT_RCON}} +map ctf_2fort +maxplayers {{MAX_PLAYERS}} +hostname "{{SERVER_NAME}}" +rcon_password "{{RCON_PASSWORD}}" +sv_password "{{SERVER_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi TF2'],
                    ['key' => 'MAX_PLAYERS', 'value' => '24'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'tf/cfg/server.cfg',
                        'description' => 'Base server configuration',
                    ],
                ],
                [
                    'tf/addons/metamod',
                    'tf/addons/sourcemod',
                ],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232250 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232250 +quit',
                ['+map', '+maxplayers'],
            ),
            $this->template(
                'css',
                'Counter-Strike: Source Dedicated Server',
                'SteamCMD install with base server config.',
                232330,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                    ['name' => 'tv', 'label' => 'SourceTV', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/srcds_run -game cstrike -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +rcon_port {{PORT_RCON}} +map de_dust2 +maxplayers {{MAX_PLAYERS}} +hostname "{{SERVER_NAME}}" +rcon_password "{{RCON_PASSWORD}}" +sv_password "{{SERVER_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi CSS'],
                    ['key' => 'MAX_PLAYERS', 'value' => '24'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'cstrike/cfg/server.cfg',
                        'description' => 'Base server configuration',
                    ],
                ],
                [
                    'cstrike/addons/metamod',
                    'cstrike/addons/sourcemod',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232330 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232330 +quit',
                ['+map', '+maxplayers'],
            ),
            $this->template(
                'css_windows',
                'Counter-Strike: Source Dedicated Server (Windows)',
                'SteamCMD install with Windows server binary.',
                232330,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                    ['name' => 'tv', 'label' => 'SourceTV', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/srcds.exe -game cstrike -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +rcon_port {{PORT_RCON}} +map de_dust2 +maxplayers {{MAX_PLAYERS}} +hostname "{{SERVER_NAME}}" +rcon_password "{{RCON_PASSWORD}}" +sv_password "{{SERVER_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi CSS'],
                    ['key' => 'MAX_PLAYERS', 'value' => '24'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'cstrike/cfg/server.cfg',
                        'description' => 'Base server configuration',
                    ],
                ],
                [
                    'cstrike/addons/metamod',
                    'cstrike/addons/sourcemod',
                ],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232330 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232330 +quit',
                ['+map', '+maxplayers'],
            ),
            $this->template(
                'hl2dm',
                'Half-Life 2: Deathmatch Dedicated Server',
                'SteamCMD install with base server config.',
                232370,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                SourceServerSetup::HL2DM_LINUX_START,
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi HL2DM'],
                    ['key' => 'MAX_PLAYERS', 'value' => '24'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'hl2mp/cfg/server.cfg',
                        'description' => 'Base server configuration',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232370 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232370 +quit',
                ['+map', '+maxplayers'],
            ),
            $this->template(
                'hl2dm_windows',
                'Half-Life 2: Deathmatch Dedicated Server (Windows)',
                'SteamCMD install with Windows server binary.',
                232370,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/srcds.exe -game hl2mp -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +rcon_port {{PORT_RCON}} +map dm_lockdown +maxplayers {{MAX_PLAYERS}} +hostname "{{SERVER_NAME}}" +rcon_password "{{RCON_PASSWORD}}" +sv_password "{{SERVER_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi HL2DM'],
                    ['key' => 'MAX_PLAYERS', 'value' => '24'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'hl2mp/cfg/server.cfg',
                        'description' => 'Base server configuration',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232370 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232370 +quit',
                ['+map', '+maxplayers'],
            ),
            $this->template(
                'l4d2',
                'Left 4 Dead 2 Dedicated Server',
                'SteamCMD install with base server config.',
                222860,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/srcds_run -game left4dead2 -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +rcon_port {{PORT_RCON}} +map c1m1_hotel +maxplayers {{MAX_PLAYERS}} +hostname "{{SERVER_NAME}}" +rcon_password "{{RCON_PASSWORD}}" +sv_password "{{SERVER_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi L4D2'],
                    ['key' => 'MAX_PLAYERS', 'value' => '8'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'left4dead2/cfg/server.cfg',
                        'description' => 'Base server configuration',
                    ],
                ],
                [
                    'left4dead2/addons/metamod',
                    'left4dead2/addons/sourcemod',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +@sSteamCmdForcePlatformType windows +app_update 222860 validate +quit && steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +@sSteamCmdForcePlatformType linux +app_update 222860 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +@sSteamCmdForcePlatformType windows +app_update 222860 +quit && steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +@sSteamCmdForcePlatformType linux +app_update 222860 +quit',
                ['+map', '+maxplayers'],
            ),
            $this->template(
                'l4d2_windows',
                'Left 4 Dead 2 Dedicated Server (Windows)',
                'SteamCMD install with Windows server binary.',
                222860,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/srcds.exe -game left4dead2 -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +rcon_port {{PORT_RCON}} +map c1m1_hotel +maxplayers {{MAX_PLAYERS}} +hostname "{{SERVER_NAME}}" +rcon_password "{{RCON_PASSWORD}}" +sv_password "{{SERVER_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi L4D2'],
                    ['key' => 'MAX_PLAYERS', 'value' => '8'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'left4dead2/cfg/server.cfg',
                        'description' => 'Base server configuration',
                    ],
                ],
                [
                    'left4dead2/addons/metamod',
                    'left4dead2/addons/sourcemod',
                ],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 222860 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 222860 +quit',
                ['+map', '+maxplayers'],
            ),
            $this->template(
                'l4d',
                'Left 4 Dead Dedicated Server',
                'SteamCMD install with base server config.',
                222840,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/srcds_run -game left4dead -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +rcon_port {{PORT_RCON}} +map l4d_hospital01_apartment +maxplayers {{MAX_PLAYERS}} +hostname "{{SERVER_NAME}}" +rcon_password "{{RCON_PASSWORD}}" +sv_password "{{SERVER_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi L4D'],
                    ['key' => 'MAX_PLAYERS', 'value' => '8'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'left4dead/cfg/server.cfg',
                        'description' => 'Base server configuration',
                    ],
                ],
                [
                    'left4dead/addons/metamod',
                    'left4dead/addons/sourcemod',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 222840 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 222840 +quit',
                ['+map', '+maxplayers'],
            ),
            $this->template(
                'l4d_windows',
                'Left 4 Dead Dedicated Server (Windows)',
                'SteamCMD install with Windows server binary.',
                222840,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/srcds.exe -game left4dead -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +rcon_port {{PORT_RCON}} +map l4d_hospital01_apartment +maxplayers {{MAX_PLAYERS}} +hostname "{{SERVER_NAME}}" +rcon_password "{{RCON_PASSWORD}}" +sv_password "{{SERVER_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi L4D'],
                    ['key' => 'MAX_PLAYERS', 'value' => '8'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'left4dead/cfg/server.cfg',
                        'description' => 'Base server configuration',
                    ],
                ],
                [
                    'left4dead/addons/metamod',
                    'left4dead/addons/sourcemod',
                ],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 222840 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 222840 +quit',
                ['+map', '+maxplayers'],
            ),
            $this->template(
                'dods',
                'Day of Defeat: Source Dedicated Server',
                'SteamCMD install with base server config.',
                232290,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/srcds_run -game dod -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +rcon_port {{PORT_RCON}} +map dod_anzio +maxplayers {{MAX_PLAYERS}} +hostname "{{SERVER_NAME}}" +rcon_password "{{RCON_PASSWORD}}" +sv_password "{{SERVER_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi DoD:S'],
                    ['key' => 'MAX_PLAYERS', 'value' => '24'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'dod/cfg/server.cfg',
                        'description' => 'Base server configuration',
                    ],
                ],
                [
                    'dod/addons/metamod',
                    'dod/addons/sourcemod',
                ],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232290 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232290 +quit',
                ['+map', '+maxplayers'],
            ),
            $this->template(
                'dods_windows',
                'Day of Defeat: Source Dedicated Server (Windows)',
                'SteamCMD install with Windows server binary.',
                232290,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/srcds.exe -game dod -port {{PORT_GAME}} +sv_queryport {{PORT_QUERY}} +rcon_port {{PORT_RCON}} +map dod_anzio +maxplayers {{MAX_PLAYERS}} +hostname "{{SERVER_NAME}}" +rcon_password "{{RCON_PASSWORD}}" +sv_password "{{SERVER_PASSWORD}}" -authkey {{AUTHKEY}} +host_workshop_map {{WORKSHOP_MAP}}',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi DoD:S'],
                    ['key' => 'MAX_PLAYERS', 'value' => '24'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                    ['key' => 'AUTHKEY', 'value' => ''],
                    ['key' => 'WORKSHOP_MAP', 'value' => ''],
                ],
                [
                    [
                        'path' => 'dod/cfg/server.cfg',
                        'description' => 'Base server configuration',
                    ],
                ],
                [
                    'dod/addons/metamod',
                    'dod/addons/sourcemod',
                ],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232290 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 232290 +quit',
                ['+map', '+maxplayers'],
            ),
            $this->template(
                'minecraft_vanilla_all',
                'Minecraft Java (Vanilla)',
                'Vanilla Minecraft with selectable versions via catalog.',
                null,
                null,
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'tcp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                "set_property() { local f=\"\$1\" k=\"\$2\" v=\"\$3\"; touch \"\$f\"; { grep -v \"^\${k}=\" \"\$f\" 2>/dev/null || true; printf '%s=%s\\n' \"\$k\" \"\$v\"; } > \"\${f}.tmp\" && mv \"\${f}.tmp\" \"\$f\"; }; set_property server.properties motd \"{{SERVER_NAME}}\"; set_property server.properties server-port \"{{PORT_GAME}}\"; set_property server.properties max-players \"{{MAX_PLAYERS}}\"; set_property server.properties enable-rcon \"true\"; set_property server.properties rcon.password \"{{RCON_PASSWORD}}\"; set_property server.properties rcon.port \"{{PORT_RCON}}\"; set_property server.properties server-password \"{{SERVER_PASSWORD}}\"; {{JAVA_BIN}} -Xms{{JAVA_XMS}} -Xmx{{JAVA_XMX}} -jar {{INSTANCE_DIR}}/server.jar nogui",
                [
                    ['key' => 'JAVA_XMS', 'value' => '1G'],
                    ['key' => 'JAVA_XMX', 'value' => '2G'],
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Minecraft'],
                    ['key' => 'MAX_PLAYERS', 'value' => '20'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                ],
                [
                    [
                        'path' => 'eula.txt',
                        'description' => 'Minecraft EULA acceptance',
                        'contents' => "eula=true\n",
                    ],
                    [
                        'path' => 'server.properties',
                        'description' => 'Base server settings',
                        'contents' => "motd={{SERVER_NAME}}\nview-distance=10\nserver-port={{PORT_GAME}}\nmax-players={{MAX_PLAYERS}}\nenable-rcon=true\nrcon.password={{RCON_PASSWORD}}\nrcon.port={{PORT_RCON}}\nserver-password={{SERVER_PASSWORD}}\n",
                    ],
                ],
                [],
                $fastdl,
                'echo "Install handled by catalog resolver."',
                'echo "Update handled by catalog resolver."',
                [],
                ['type' => 'minecraft_vanilla'],
                ['linux', 'windows'],
            ),
            $this->template(
                'minecraft_paper_all',
                'Minecraft Java (Paper)',
                'PaperMC Minecraft with selectable versions/builds via catalog.',
                null,
                null,
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'tcp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                "set_property() { local f=\"\$1\" k=\"\$2\" v=\"\$3\"; touch \"\$f\"; { grep -v \"^\${k}=\" \"\$f\" 2>/dev/null || true; printf '%s=%s\\n' \"\$k\" \"\$v\"; } > \"\${f}.tmp\" && mv \"\${f}.tmp\" \"\$f\"; }; set_property server.properties motd \"{{SERVER_NAME}}\"; set_property server.properties server-port \"{{PORT_GAME}}\"; set_property server.properties max-players \"{{MAX_PLAYERS}}\"; set_property server.properties enable-rcon \"true\"; set_property server.properties rcon.password \"{{RCON_PASSWORD}}\"; set_property server.properties rcon.port \"{{PORT_RCON}}\"; set_property server.properties server-password \"{{SERVER_PASSWORD}}\"; {{JAVA_BIN}} -Xms{{JAVA_XMS}} -Xmx{{JAVA_XMX}} -jar {{INSTANCE_DIR}}/server.jar nogui",
                [
                    ['key' => 'JAVA_XMS', 'value' => '1G'],
                    ['key' => 'JAVA_XMX', 'value' => '2G'],
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Minecraft'],
                    ['key' => 'MAX_PLAYERS', 'value' => '20'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                ],
                [
                    [
                        'path' => 'eula.txt',
                        'description' => 'Minecraft EULA acceptance',
                        'contents' => "eula=true\n",
                    ],
                    [
                        'path' => 'server.properties',
                        'description' => 'Base server settings',
                        'contents' => "motd={{SERVER_NAME}}\nview-distance=10\nserver-port={{PORT_GAME}}\nmax-players={{MAX_PLAYERS}}\nenable-rcon=true\nrcon.password={{RCON_PASSWORD}}\nrcon.port={{PORT_RCON}}\nserver-password={{SERVER_PASSWORD}}\n",
                    ],
                ],
                [],
                $fastdl,
                'echo "Install handled by catalog resolver."',
                'echo "Update handled by catalog resolver."',
                [],
                ['type' => 'papermc_paper'],
                ['linux', 'windows'],
            ),
            $this->template(
                'minecraft_bedrock',
                'Minecraft Bedrock',
                'Bedrock dedicated server with EULA acceptance.',
                null,
                null,
                [
                    ['name' => 'game', 'label' => 'Game (UDP)', 'protocol' => 'udp'],
                    ['name' => 'gamev6', 'label' => 'Game IPv6 (UDP)', 'protocol' => 'udp'],
                ],
                "set_property() { local f=\"\$1\" k=\"\$2\" v=\"\$3\"; touch \"\$f\"; { grep -v \"^\${k}=\" \"\$f\" 2>/dev/null || true; printf '%s=%s\\n' \"\$k\" \"\$v\"; } > \"\${f}.tmp\" && mv \"\${f}.tmp\" \"\$f\"; }; set_property server.properties server-name \"{{SERVER_NAME}}\"; set_property server.properties server-port \"{{PORT_GAME}}\"; set_property server.properties server-portv6 \"{{PORT_GAMEV6}}\"; set_property server.properties max-players \"{{MAX_PLAYERS}}\"; set_property server.properties server-password \"{{SERVER_PASSWORD}}\"; set_property server.properties online-mode \"true\"; {{INSTANCE_DIR}}/bedrock_server",
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Bedrock'],
                    ['key' => 'MAX_PLAYERS', 'value' => '10'],
                    ['key' => 'SERVER_PASSWORD', 'value' => ''],
                ],
                [
                    [
                        'path' => 'server.properties',
                        'description' => 'Base server settings',
                        'contents' => "server-name={{SERVER_NAME}}\nserver-port={{PORT_GAME}}\nserver-portv6={{PORT_GAMEV6}}\nmax-players={{MAX_PLAYERS}}\nserver-password={{SERVER_PASSWORD}}\nonline-mode=true\n",
                    ],
                    [
                        'path' => 'allowlist.json',
                        'description' => 'Allowlist (optional)',
                        'contents' => "[]\n",
                    ],
                ],
                [],
                $fastdl,
                'echo "Install handled by catalog resolver."',
                'echo "Update handled by catalog resolver."',
                [],
                ['type' => 'minecraft_bedrock'],
                ['linux'],
            ),
            $this->template(
                'hytale',
                'Hytale Dedicated Server',
                'Hytale dedicated server with downloader-based installation.',
                null,
                null,
                [
                    ['name' => 'game', 'label' => 'Game (QUIC)', 'protocol' => 'udp'],
                ],
                HytaleSharedConfiguration::STOCK_START,
                [
                    ['key' => 'SERVER_MEMORY', 'value' => '2048'],
                    ['key' => 'USE_AOT_CACHE', 'value' => '1'],
                    ['key' => 'HYTALE_ALLOW_OP', 'value' => '0'],
                    ['key' => 'HYTALE_ACCEPT_EARLY_PLUGINS', 'value' => '0'],
                    ['key' => 'DISABLE_SENTRY', 'value' => '0'],
                    ['key' => 'HYTALE_AUTH_MODE', 'value' => 'authenticated'],
                    ['key' => 'HYTALE_PATCHLINE', 'value' => 'release'],
                    ['key' => 'INSTALL_SOURCEQUERY_PLUGIN', 'value' => '1'],
                    ['key' => 'QUERY_PORT', 'value' => ''],
                ],
                [],
                [],
                $fastdl,
                self::hytaleDownloadCommand(true),
                self::hytaleDownloadCommand(false),
                [],
                [],
                ['linux'],
            ),
            $this->template(
                'ark_windows',
                'ARK: Survival Evolved (Windows)',
                'SteamCMD install with Windows server binary.',
                376030,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/ShooterGameServer.exe TheIsland?SessionName={{SERVER_NAME}}?Port={{PORT_GAME}}?QueryPort={{PORT_QUERY}}?RCONPort={{PORT_RCON}}?MaxPlayers=70?listen -log',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi ARK'],
                ],
                [
                    [
                        'path' => 'ShooterGame/Saved/Config/WindowsServer/GameUserSettings.ini',
                        'description' => 'Server session settings',
                    ],
                    [
                        'path' => 'ShooterGame/Saved/Config/WindowsServer/Game.ini',
                        'description' => 'Gameplay rules',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 376030 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 376030 +quit',
                [],
            ),
            $this->template(
                'rust_windows',
                'Rust Dedicated Server (Windows)',
                'SteamCMD install with Windows server binary.',
                258550,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/RustDedicated.exe -batchmode +server.port {{PORT_GAME}} +server.queryport {{PORT_QUERY}} +rcon.port {{PORT_RCON}} +server.hostname "{{SERVER_NAME}}" +rcon.password "{{RCON_PASSWORD}}" +server.maxplayers 50',
                [
                    ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi Rust'],
                    ['key' => 'RCON_PASSWORD', 'value' => 'change-me'],
                ],
                [
                    [
                        'path' => 'server/cfg/server.cfg',
                        'description' => 'Server configuration overrides',
                    ],
                ],
                [
                    'oxide/plugins',
                ],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 258550 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 258550 +quit',
                ['+server.level', '+server.seed'],
            ),
            $this->template(
                'enshrouded',
                'Enshrouded Dedicated Server',
                'SteamCMD install with Linux server binary.',
                2278520,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/enshrouded_server -log',
                [],
                [
                    [
                        'path' => 'enshrouded_server.json',
                        'description' => 'Server configuration',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 2278520 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 2278520 +quit',
                [],
            ),
            $this->template(
                'squad',
                'Squad Dedicated Server',
                'SteamCMD install with default server config.',
                403240,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/SquadGameServer.sh Port={{PORT_GAME}} QueryPort={{PORT_QUERY}} RCONPort={{PORT_RCON}} -log -MaxPlayers={{MAX_PLAYERS}}',
                [
                    ['key' => 'MAX_PLAYERS', 'value' => '80'],
                ],
                [
                    [
                        'path' => 'SquadGame/ServerConfig/Server.cfg',
                        'description' => 'Server configuration',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 403240 validate +quit',
                'steamcmd +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 403240 +quit',
                [],
            ),
            $this->template(
                'squad_windows',
                'Squad Dedicated Server (Windows)',
                'SteamCMD install with Windows server binary.',
                403240,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'],
                    ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/SquadGameServer.exe Port={{PORT_GAME}} QueryPort={{PORT_QUERY}} RCONPort={{PORT_RCON}} -log -MaxPlayers={{MAX_PLAYERS}}',
                [
                    ['key' => 'MAX_PLAYERS', 'value' => '80'],
                ],
                [
                    [
                        'path' => 'SquadGame/ServerConfig/Server.cfg',
                        'description' => 'Server configuration',
                    ],
                ],
                [],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 403240 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 403240 +quit',
                [],
            ),
            $this->template(
                'fivem',
                'FiveM (FXServer)',
                'Download latest FXServer artifacts and run server.cfg.',
                null,
                null,
                [
                    ['name' => 'game_udp', 'label' => 'Game (UDP)', 'protocol' => 'udp'],
                    ['name' => 'game_tcp', 'label' => 'Game (TCP)', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/run.sh +exec server.cfg',
                [
                    ['key' => 'MAX_PLAYERS', 'value' => '16'],
                ],
                [
                    [
                        'path' => 'server.cfg',
                        'description' => 'Base FXServer configuration',
                        'contents' => "endpoint_add_tcp \"0.0.0.0:{{PORT_GAME_TCP}}\"\nendpoint_add_udp \"0.0.0.0:{{PORT_GAME_UDP}}\"\nsv_hostname \"Easy-Wi FiveM\"\nsv_maxclients {{MAX_PLAYERS}}\nsv_licenseKey \"\"\n",
                    ],
                ],
                [],
                $fastdl,
                'cd {{INSTANCE_DIR}} && mkdir -p ./ && curl -sSL https://runtime.fivem.net/artifacts/fivem/build_proot_linux/master/ | grep -oP \'href="[^"]+fx.tar.xz"\' | tail -1 | cut -d\'"\' -f2 | xargs -I {} curl -L -o fx.tar.xz https://runtime.fivem.net/artifacts/fivem/build_proot_linux/master/{} && tar -xf fx.tar.xz && chmod +x run.sh',
                'cd {{INSTANCE_DIR}} && mkdir -p ./ && curl -sSL https://runtime.fivem.net/artifacts/fivem/build_proot_linux/master/ | grep -oP \'href="[^"]+fx.tar.xz"\' | tail -1 | cut -d\'"\' -f2 | xargs -I {} curl -L -o fx.tar.xz https://runtime.fivem.net/artifacts/fivem/build_proot_linux/master/{} && tar -xf fx.tar.xz && chmod +x run.sh',
                [],
            ),
            $this->template(
                'windrose',
                'Windrose Dedicated Server (Linux via Wine)',
                'Install the Windows dedicated server via SteamCMD and run it headless on Linux with Wine Stable. Requires AVX2-capable CPU.',
                4129620,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'beacon', 'label' => 'Beacon (Invite)', 'protocol' => 'udp'],
                ],
                WindroseSharedConfiguration::WINE_START,
                [
                    ['key' => 'MAX_PLAYERS', 'value' => '8'],
                ],
                [
                    [
                        'path' => 'R5/ServerDescription.json',
                        'description' => 'Windrose server configuration',
                        'contents' => <<<'JSON'
{
  "Version": 1,
  "ServerDescription_Persistent": {
    "ServerName": "Easy-Wi Windrose",
    "MaxPlayerCount": {{MAX_PLAYERS}},
    "IsPasswordProtected": false,
    "Password": "",
    "UseDirectConnection": true,
    "DirectConnectionServerPort": {{PORT_GAME}},
    "CanLaunchMultipleServerInstances": true
  }
}
JSON,
                    ],
                ],
                [],
                $fastdl,
                WindroseSharedConfiguration::WINE_INSTALL,
                WindroseSharedConfiguration::WINE_UPDATE,
                [],
                [],
                ['linux'],
            ),
            $this->template(
                'windrose_windows',
                'Windrose Dedicated Server (Windows)',
                'Install and run the Windows dedicated server via SteamCMD. Requires AVX2-capable CPU.',
                4129620,
                'steam',
                [
                    ['name' => 'game', 'label' => 'Game', 'protocol' => 'udp'],
                    ['name' => 'beacon', 'label' => 'Beacon (Invite)', 'protocol' => 'udp'],
                ],
                '{{INSTANCE_DIR}}/R5/Binaries/Win64/WindroseServer-Win64-Shipping.exe',
                [
                    ['key' => 'MAX_PLAYERS', 'value' => '8'],
                ],
                [
                    [
                        'path' => 'R5/ServerDescription.json',
                        'description' => 'Windrose server configuration (generated after first start)',
                        'contents' => "{
  \"ServerName\": \"Easy-Wi Windrose\",
  \"MaxPlayerCount\": {{MAX_PLAYERS}},
  \"IsPasswordProtected\": false,
  \"Password\": \"\",
  \"UseDirectConnection\": true,
  \"DirectConnectionServerPort\": {{PORT_GAME}},
  \"BeaconPort\": {{PORT_BEACON}}
}
",
                    ],
                ],
                [],
                $fastdl,
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 4129620 validate +quit',
                'steamcmd.exe +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 4129620 +quit',
                [],
            ),
            $this->template(
                'fivem_windows',
                'FiveM (FXServer) (Windows)',
                'Download latest FXServer Windows artifacts and run server.cfg.',
                null,
                null,
                [
                    ['name' => 'game_udp', 'label' => 'Game (UDP)', 'protocol' => 'udp'],
                    ['name' => 'game_tcp', 'label' => 'Game (TCP)', 'protocol' => 'tcp'],
                ],
                '{{INSTANCE_DIR}}/FXServer.exe +exec server.cfg',
                [],
                [
                    [
                        'path' => 'server.cfg',
                        'description' => 'Base FXServer configuration',
                        'contents' => "endpoint_add_tcp \"0.0.0.0:{{PORT_GAME_TCP}}\"\nendpoint_add_udp \"0.0.0.0:{{PORT_GAME_UDP}}\"\nsv_hostname \"Easy-Wi FiveM\"\n",
                    ],
                ],
                [],
                $fastdl,
                'powershell -Command "$ProgressPreference = \'SilentlyContinue\'; $page = Invoke-WebRequest -UseBasicParsing https://runtime.fivem.net/artifacts/fivem/build_server_windows/master/; $match = ($page.Links | Where-Object href -match \'server.zip\' | Select-Object -Last 1).href; Invoke-WebRequest -UseBasicParsing -OutFile server.zip (\"https://runtime.fivem.net/artifacts/fivem/build_server_windows/master/$match\"); Expand-Archive -Force server.zip ."',
                'powershell -Command "$ProgressPreference = \'SilentlyContinue\'; $page = Invoke-WebRequest -UseBasicParsing https://runtime.fivem.net/artifacts/fivem/build_server_windows/master/; $match = ($page.Links | Where-Object href -match \'server.zip\' | Select-Object -Last 1).href; Invoke-WebRequest -UseBasicParsing -OutFile server.zip (\"https://runtime.fivem.net/artifacts/fivem/build_server_windows/master/$match\"); Expand-Archive -Force server.zip ."',
                [],
            ),
        ];

        foreach (['spigot' => 'Spigot', 'bungeecord' => 'BungeeCord Proxy'] as $channel => $name) {
            $templates[] = $this->template(
                'minecraft_'.$channel.'_all', 'Minecraft '.$name,
                'Automatically managed '.$name.' with selectable versions/builds and Java provisioning.',
                null, null, [['name' => 'game', 'label' => $channel === 'bungeecord' ? 'Proxy (TCP)' : 'Game (TCP)', 'protocol' => 'tcp']],
                '{{JAVA_BIN}} -Xms{{JAVA_XMS}} -Xmx{{JAVA_XMX}} -jar {{INSTANCE_DIR}}/server.jar'.($channel === 'spigot' ? ' nogui' : ''),
                [['key' => 'JAVA_XMS', 'value' => '512M'], ['key' => 'JAVA_XMX', 'value' => '1G'], ['key' => 'SERVER_NAME', 'value' => 'Easy-Wi '.$name], ['key' => 'MAX_PLAYERS', 'value' => '20']],
                [['path' => $channel === 'bungeecord' ? 'config.yml' : 'server.properties', 'description' => 'Server settings (network ports are managed by the panel)']],
                [], $fastdl, 'echo "Install handled by catalog resolver."', 'echo "Update handled by catalog resolver."', [], ['type' => 'minecraft_'.$channel], ['linux'],
            );
        }
        // Properties are written atomically by the agent, not shell fragments on each start.
        foreach ($templates as &$minecraftTemplate) {
            if (in_array($minecraftTemplate['game_key'], ['minecraft_vanilla_all', 'minecraft_paper_all'], true)) {
                $minecraftTemplate['start_params'] = '{{JAVA_BIN}} -Xms{{JAVA_XMS}} -Xmx{{JAVA_XMX}} -jar {{INSTANCE_DIR}}/server.jar nogui';
            } elseif ($minecraftTemplate['game_key'] === 'minecraft_bedrock') {
                $minecraftTemplate['start_params'] = 'LD_LIBRARY_PATH={{INSTANCE_DIR}} {{INSTANCE_DIR}}/bedrock_server';
            }
        }
        unset($minecraftTemplate);

        $catalog = $this->sharedPathCatalog();
        foreach ($templates as &$tpl) {
            $correctedFiles = [];
            foreach ($tpl['config_files'] as $file) {
                $path = \App\Infrastructure\Config\JsonMap::strings($file)['path'] ?? '';
                foreach (\App\Module\Gameserver\Application\Configuration\GameSetupProfiles::configurationPaths($tpl['game_key'], $path) as $correctedPath) {
                    $correctedFiles[] = array_replace($file, ['path' => $correctedPath, 'description' => $correctedPath !== $path ? basename($correctedPath) : ($file['description'] ?? basename($correctedPath))]);
                }
            }
            $tpl['config_files'] = $correctedFiles;
            $gameKey = $tpl['game_key'];
            if ($gameKey !== '' && isset($catalog[$gameKey])) {
                $tpl['shared_paths'] = $catalog[$gameKey];
            }
        }
        unset($tpl);

        foreach ($templates as &$sourceTemplate) {
            $sourceGame = preg_replace('/_windows$/D', '', $sourceTemplate['game_key']);
            if (!in_array($sourceGame, ['cs2', 'csgo_legacy', 'css', 'tf2', 'hl2dm', 'l4d', 'l4d2', 'dods', 'garrys_mod'], true)) {
                continue;
            }
            $optional = \App\Module\Gameserver\Application\Configuration\SourceServerSetup::optionalArgumentsForGame($sourceTemplate['game_key']);
            $optionalKeys = ['STEAM_GSLT', 'AUTHKEY', 'WORKSHOP_MAP', 'WORKSHOP_COLLECTION', 'GAMEMODE'];
            foreach (['STEAM_GSLT' => '+sv_setsteamaccount', 'AUTHKEY' => '-authkey', 'WORKSHOP_MAP' => '+host_workshop_map'] as $key => $flag) {
                $sourceTemplate['start_params'] = preg_replace('/\s+'.preg_quote($flag, '/').'\s+\{\{'.$key.'\}\}/', '', $sourceTemplate['start_params']) ?? $sourceTemplate['start_params'];
            }
            foreach ($optional as $key => $flag) {
                $sourceTemplate['start_params'] .= ' '.$flag.' {{'.$key.'}}';
            }
            $sourceTemplate['env_vars'] = array_values(array_filter($sourceTemplate['env_vars'], static fn (array $entry): bool => !in_array($entry['key'] ?? '', $optionalKeys, true)));
            foreach (array_keys($optional) as $key) {
                $sourceTemplate['env_vars'][] = ['key' => $key, 'value' => ''];
            }
            if (!preg_match('/(?:^|\s)[+-]ip\s+/', $sourceTemplate['start_params'])) {
                $sourceTemplate['start_params'] .= ' +ip 0.0.0.0';
            }
            $sourceTemplate['start_params'] .= ' +exec server.cfg';
        }
        unset($sourceTemplate);

        return $templates;
    }

    private static function hytaleDownloadCommand(bool $install): string
    {
        $command = 'set -eu; cd -- {{arg:INSTANCE_DIR}}; umask 077; tmp=$(mktemp -d .hytale-download-XXXXXXXX);'
            .' trap \'rm -rf -- "$tmp"\' 0;';
        if ($install) {
            $command .= ' curl -fsSL --proto \'=https\' --proto-redir \'=https\' -o "$tmp/downloader.zip" https://downloader.hytale.com/hytale-downloader.zip;'
                .' mkdir -p hytale-downloader;'
                .' unzip -p "$tmp/downloader.zip" hytale-downloader-linux-amd64 > "$tmp/downloader";'
                .' install -m 700 "$tmp/downloader" hytale-downloader/hytale-downloader-linux;';
        }

        return $command.' ./hytale-downloader/hytale-downloader-linux -patchline {{arg:HYTALE_PATCHLINE}} -download-path "$PWD/$tmp/game.zip"'
            .' -credentials-path "$PWD/.hytale-downloader-credentials.json" -skip-update-check;'
            .' unzip -o "$tmp/game.zip"; test -s Server/HytaleServer.jar; test -s Assets.zip';
    }

    /**
     * @param array<int, array<string, mixed>> $requiredPorts
     * @param array<int, array<string, mixed>> $envVars
     * @param array<int, array<string, mixed>> $configFiles
     * @param array<int, string> $pluginPaths
     * @param array<string, mixed> $fastdlSettings
     * @param array<int, string> $allowedSwitchFlags
     * @param array<string, mixed> $installResolver
     * @param array<int, string>|null $supportedOs
     * @return TemplateSeed
     */
    private function template(
        string $gameKey,
        string $displayName,
        ?string $description,
        ?int $steamAppId,
        ?string $sniperProfile,
        array $requiredPorts,
        string $startParams,
        array $envVars,
        array $configFiles,
        array $pluginPaths,
        array $fastdlSettings,
        string $installCommand,
        string $updateCommand,
        array $allowedSwitchFlags,
        array $installResolver = [],
        ?array $supportedOs = null,
    ): array {
        return [
            'game_key' => $gameKey,
            'display_name' => $displayName,
            'description' => $description,
            'steam_app_id' => $steamAppId,
            'sniper_profile' => $sniperProfile,
            'required_ports' => $requiredPorts,
            'start_params' => $startParams,
            'env_vars' => $envVars,
            'config_files' => $configFiles,
            'plugin_paths' => $pluginPaths,
            'fastdl_settings' => $fastdlSettings,
            'install_command' => $installCommand,
            'update_command' => $updateCommand,
            'install_resolver' => $installResolver,
            'allowed_switch_flags' => $allowedSwitchFlags,
            'supported_os' => $supportedOs,
        ];
    }

    /**
     * @return array{enabled: bool, base_url: string, root_path: string}
     */
    private function defaultFastdlSettings(): array
    {
        return [
            'enabled' => false,
            'base_url' => '',
            'root_path' => '',
        ];
    }

    /**
     * @return array<string,
     * list<array{source:string,target:string,mode:string,readonly:bool}>|list<array<string, mixed>>>
     */
    private function sharedPathCatalog(): array
    {
        $sym = static fn (string $path): array => [
            'source' => $path,
            'target' => $path,
            'mode' => 'symlink',
            'readonly' => true,
        ];

        $binPlatform = [$sym('bin'), $sym('platform')];
        $cs2BinPlatform = [
            ['source' => 'game/bin', 'target' => 'bin', 'mode' => 'bind', 'readonly' => true],
            ['source' => 'game/platform', 'target' => 'platform', 'mode' => 'bind', 'readonly' => true],
            ['source' => 'game/core', 'target' => 'core', 'mode' => 'bind', 'readonly' => true],
            ['source' => 'game/csgo', 'target' => 'csgo', 'mode' => 'overlay', 'readonly' => true, 'exclude' => ['cfg', 'gameinfo.gi', 'gameinfo_branchspecific.gi']],
            ['source' => 'game/csgo_community_addons', 'target' => 'csgo_community_addons', 'mode' => 'bind', 'readonly' => true],
            ['source' => 'game/csgo_core', 'target' => 'csgo_core', 'mode' => 'bind', 'readonly' => true],
            ['source' => 'game/csgo_imported', 'target' => 'csgo_imported', 'mode' => 'bind', 'readonly' => true],
            ['source' => 'game/csgo_lv', 'target' => 'csgo_lv', 'mode' => 'bind', 'readonly' => true],
            ['source' => 'game/thirdpartylegalnotices.txt', 'target' => 'thirdpartylegalnotices.txt', 'mode' => 'bind', 'readonly' => true],
        ];
        $engineBinaries = [$sym('Engine/Binaries')];
        $rustManaged = [$sym('RustDedicated_Data/Managed')];

        return [
            // CS2 / Source 2
            'cs2' => $cs2BinPlatform,
            'cs2_windows' => $cs2BinPlatform,

            // Source 1 engine family
            'csgo_legacy' => $binPlatform,
            'csgo_legacy_windows' => $binPlatform,
            'css' => $binPlatform,
            'css_windows' => $binPlatform,
            'tf2' => $binPlatform,
            'tf2_windows' => $binPlatform,
            'hl2dm' => $binPlatform,
            'hl2dm_windows' => $binPlatform,
            'l4d' => $binPlatform,
            'l4d_windows' => $binPlatform,
            'l4d2' => $binPlatform,
            'l4d2_windows' => $binPlatform,
            'dods' => $binPlatform,
            'dods_windows' => $binPlatform,
            'garrys_mod' => $binPlatform,

            // Rust (.NET managed assemblies)
            'rust' => $rustManaged,
            'rust_windows' => $rustManaged,

            // Unreal Engine games (engine binaries)
            'ark' => $engineBinaries,
            'ark_windows' => $engineBinaries,
            'satisfactory' => $engineBinaries,
            'satisfactory_windows' => $engineBinaries,
            'palworld' => $engineBinaries,
            'palworld_windows' => $engineBinaries,
            'conan_exiles' => $engineBinaries,
            'conan_exiles_windows' => $engineBinaries,
            'squad' => [$sym('SquadGame/Content/Paks')],
            'squad_windows' => [$sym('SquadGame/Content/Paks')],

            // Unity games (managed assemblies)
            'valheim' => [$sym('valheim_server_Data/Managed')],
            'valheim_windows' => [$sym('valheim_server_Data/Managed')],
            'v_rising' => [$sym('VRisingServer_Data/Managed')],
            'v_rising_windows' => [$sym('VRisingServer_Data/Managed')],

            // Minecraft
            'minecraft_vanilla_all' => [$sym('libraries')],
            'minecraft_paper_all' => [$sym('libraries')],
            'minecraft_bedrock' => [$sym('behavior_packs'), $sym('resource_packs')],

            // Other
            'arma3' => [$sym('dta'), $sym('addons')],
            'arma3_windows' => [$sym('dta'), $sym('addons')],
            'factorio' => [$sym('data')],
            'terraria' => [$sym('Content')],
            'project_zomboid' => [$sym('java')],
            'project_zomboid_windows' => [$sym('java')],
            'windrose' => [$sym('R5/Content/Paks')],
            'windrose_windows' => [$sym('R5/Content/Paks')],
            'hytale' => [$sym('hytale-downloader')],

            // FiveM, 7 Days to Die, DayZ, Enshrouded: no safe static shared paths
        ];
    }

}
