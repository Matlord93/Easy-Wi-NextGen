<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application\Configuration;

use App\Infrastructure\Config\JsonMap;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Application\ArkSharedConfiguration;
use App\Module\Gameserver\Application\BohemiaSharedConfiguration;
use App\Module\Gameserver\Application\ConanEnhancedSharedConfiguration;
use App\Module\Gameserver\Application\FiveMSharedConfiguration;
use App\Module\Gameserver\Application\HytaleSharedConfiguration;
use App\Module\Gameserver\Application\OfficialArchiveGameConfiguration;
use App\Module\Gameserver\Application\WineSharedConfiguration;
use App\Module\Gameserver\Application\SatisfactoryPorts;
use App\Module\Gameserver\Application\SevenDaysToDiePorts;
use App\Module\Gameserver\Application\SquadSharedConfiguration;
use App\Module\Gameserver\Application\WindroseSharedConfiguration;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;

/** Built-in descriptions are scoped to a game and a real configuration file. */
final class GameSetupProfiles
{
    public const string PALWORLD_START = '{{INSTANCE_DIR}}/PalServer.sh -useperfthreads -NoAsyncLoadingThread -UseMultithreadForDS -port {{PORT_GAME}} -queryport {{PORT_QUERY}} -servername "{{SERVER_NAME}}" -serverpassword "{{SERVER_PASSWORD}}"';
    private const string PROJECT_ZOMBOID_START = '{{INSTANCE_DIR}}/start-server.sh -servername "{{SERVER_NAME}}" -adminpassword "{{ADMIN_PASSWORD}}"';

    /** @return list<string> */
    public static function configurationPaths(string $gameKey, string $path): array
    {
        if (preg_match('/^satisfactory(?:_windows)?$/D', $gameKey) && preg_match('#^FactoryGame/Saved/Config/(?:LinuxServer|WindowsServer)/ServerSettings[.]ini$#D', $path)) {
            $directory = dirname($path);

            return [$directory.'/Game.ini', $directory.'/Engine.ini'];
        }

        if (preg_match('/^v_rising(?:_windows)?$/D', $gameKey) && 'save-data/Settings/ServerHostSettings.json' === $path) {
            return [$path, 'save-data/Settings/ServerGameSettings.json'];
        }

        return [$path];
    }

    public static function hasNativeStartup(Template $template): bool
    {
        return SourceServerSetup::supports($template) || ValheimServerSetup::supports($template);
    }

    /** @return array<string,array{label:string,type:string,required:bool,scope:string,validation:array<string,mixed>,helptext:string}> */
    public static function nativeStartupFields(Template $template): array
    {
        return array_replace(SourceServerSetup::fields($template), ValheimServerSetup::fields($template));
    }

    /** @return array<string,string> */
    public static function startupDefaults(Instance $instance): array
    {
        return array_replace(SourceServerSetup::defaults($instance), ValheimServerSetup::defaults($instance));
    }

    /** @param list<array{role: string, protocol: string, port: int}> $reservations */
    public static function startupParameters(Instance $instance, array $reservations = []): string
    {
        $parameters = SourceServerSetup::parameters($instance);
        $template = $instance->getTemplate();
        if ($template->getGameKey() === 'dayz' && $template->getSteamAppId() === 223350
            && trim($parameters) === '{{INSTANCE_DIR}}/DayZServer_x64 -config=serverDZ.cfg -port={{PORT_GAME}}') {
            $parameters = '{{INSTANCE_DIR}}/DayZServer -config=serverDZ.cfg -port={{PORT_GAME}}';
        }
        $parameters = ValheimServerSetup::parameters($instance, $parameters);
        $parameters = VRisingHostConfiguration::parameters($instance, $parameters);
        $parameters = VRisingWineConfiguration::startupParameters($instance, $parameters);
        $parameters = self::sharedDepotStartupParameters($instance, $parameters, $reservations);

        return self::startParams($instance->getTemplate()->getGameKey(), $parameters, $instance->getCurrentSlots());
    }

    /** @param list<array{role: string, protocol: string, port: int}> $reservations */
    public static function sharedDepotStartupParameters(Instance $instance, string $parameters, array $reservations = []): string
    {
        if (BohemiaSharedConfiguration::usesManagedStartup($instance)) {
            return BohemiaSharedConfiguration::startupParameters($instance);
        }
        if (SatisfactoryPorts::usesManagedPorts($instance)) {
            if ($instance->getStorageMode() === GameserverStorageMode::Shared) {
                // Attach the engine directly so the agent's interrupt reaches it through the service wrapper.
                return 'exec /bin/sh -c \'handler="${1%/*}/crashpad_handler"; if [ -f "$handler" ] && [ ! -L "$handler" ] && [ ! -x "$handler" ]; then chmod u+x -- "$handler"; fi; exec "$@"\''
                    .' sh {{arg:INSTANCE_DIR}}/Engine/Binaries/Linux/FactoryServer-Linux-Shipping FactoryGame -log -unattended -Port={{PORT_GAME}} -ReliablePort={{PORT_QUERY}}';
            }

            return 'exec /bin/sh {{arg:INSTANCE_DIR}}/FactoryServer.sh -log -unattended -Port={{PORT_GAME}} -ReliablePort={{PORT_QUERY}}';
        }
        $parameters = ArkSharedConfiguration::startupParameters($instance, $parameters);
        if (SquadSharedConfiguration::usesManagedPorts($instance, $reservations)) {
            return SquadSharedConfiguration::startupParameters($instance);
        }
        $parameters = SquadSharedConfiguration::legacyStartupParameters($instance, $parameters);
        $parameters = ConanEnhancedSharedConfiguration::startupParameters($instance, $parameters);
        if (WindroseSharedConfiguration::usesManagedStartup($instance)) {
            return WindroseSharedConfiguration::startupParameters();
        }

        $parameters = WindroseSharedConfiguration::wineStartupParameters($instance, $parameters);
        $parameters = WineSharedConfiguration::startupParameters($instance, $parameters);
        $template = $instance->getTemplate();
        if ($template->getGameKey() === 'palworld' && $template->getSteamAppId() === 2394010
            && trim($parameters) === self::PALWORLD_START) {
            // Older caches may only contain the SteamCMD SDK. Palworld applies names and passwords from its instance INI.
            $prepare = <<<'SH'
                cd -- {{arg:INSTANCE_DIR}} || exit
                publish_missing() {
                    destination=$1
                    shift
                    if [ -e "$destination" ] || [ -L "$destination" ]; then
                        return 0
                    fi
                    mkdir -p -- "${destination%/*}" || return
                    tmp=$(mktemp "$destination.easywi.XXXXXX") || return
                    trap 'rm -f -- "$tmp"' 0
                    "$@" "$tmp" || return
                    if ! ln -T -- "$tmp" "$destination" 2>/dev/null && [ ! -e "$destination" ] && [ ! -L "$destination" ]; then
                        printf 'Could not publish %s\n' "$destination" >&2
                        return 1
                    fi
                    rm -f -- "$tmp" || return
                    trap - 0
                }
                ini_string() {
                    printf '%s' "$1" | tr '\r\n' '  ' | sed 's/[\\"]/\\&/g'
                }
                initial_settings() {
                    name=$(ini_string "$1") || return
                    password=$(ini_string "$2") || return
                    printf '[/Script/Pal.PalGameWorldSettings]\nOptionSettings=(ServerName="%s",ServerPassword="%s",ServerPlayerMaxNum=%s)\n' \
                        "$name" "$password" "$3" > "$4"
                }
                fallback=.steam/sdk64/steamclient.so
                if [ ! -f linux64/steamclient.so ] && [ -f "$fallback" ] && [ ! -L "$fallback" ]; then
                    publish_missing Pal/Binaries/Linux/steamclient.so cp --reflink=auto -- "$fallback" || exit
                fi
                SH;
            $slots = $instance->getCurrentSlots();
            $initialize = 'publish_missing Pal/Saved/Config/LinuxServer/PalWorldSettings.ini initial_settings {{arg:SERVER_NAME}} {{arg:SERVER_PASSWORD}} '.$slots.' || exit';

            return $prepare."\n".$initialize."\n".str_replace(
                ['{{INSTANCE_DIR}}/PalServer.sh', '-port ', '-queryport ', ' -servername "{{SERVER_NAME}}" -serverpassword "{{SERVER_PASSWORD}}"'],
                ['exec /bin/sh ./PalServer.sh', '-port=', '-queryport=', ''],
                trim($parameters),
            ).' -players='.$slots;
        }
        $sevenDaysStart = SevenDaysToDiePorts::startupParameters($template, $instance->getStorageMode(), $parameters);
        if ($sevenDaysStart !== null) {
            return $sevenDaysStart;
        }
        if ($instance->getStorageMode() !== GameserverStorageMode::Shared) {
            return $parameters;
        }

        if (FiveMSharedConfiguration::usesManagedStartup($instance)) {
            return FiveMSharedConfiguration::startupParameters();
        }
        if ($template->getGameKey() === 'hytale') {
            return HytaleSharedConfiguration::startupParameters($instance, $parameters);
        }

        if ($template->getGameKey() === 'valheim' && $template->getSteamAppId() === 896660
            && trim($template->getStartParams()) === ValheimServerSetup::STOCK_LINUX_START) {
            $parameters = str_replace(
                ['{{INSTANCE_DIR}}/valheim_server.x86_64', '"{{SERVER_NAME}}"', '"{{WORLD_NAME}}"', '"{{SERVER_PASSWORD}}"'],
                ['{{arg:INSTANCE_DIR}}/valheim_server.x86_64', '{{arg:SERVER_NAME}}', '{{arg:WORLD_NAME}}', '{{depot-password:SERVER_PASSWORD}}'],
                trim($parameters),
            );
            // SteamCMD's installed SDK supports the interface requested by the current game build.
            return 'SteamAppId=892970 LD_LIBRARY_PATH=./.steam/sdk64:./linux64:./docker exec '.$parameters
                .' -nographics -batchmode -savedir {{arg:INSTANCE_DIR}}/.config/unity3d/IronGate/Valheim';
        }

        if ($template->getGameKey() === 'project_zomboid' && $template->getSteamAppId() === 380870
            && trim($parameters) === self::PROJECT_ZOMBOID_START) {
            // The vendor wrapper splits its own path and masks the server's exit status.
            return <<<'SH'
                cd -- {{arg:INSTANCE_DIR}} || exit
                if ! ./jre64/bin/java -version >/dev/null 2>&1; then
                    printf '%s\n' 'The bundled Project Zomboid Java could not start.' >&2
                    exit 1
                fi
                export PATH="$PWD/jre64/bin:$PATH"
                export LD_LIBRARY_PATH="./linux64:.:./jre64/lib:./jre64/lib/amd64${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
                if [ -f ./jre64/lib/libjsig.so ]; then
                    export LD_PRELOAD="${LD_PRELOAD:+$LD_PRELOAD:}./jre64/lib/libjsig.so"
                fi
                exec ./ProjectZomboid64 -servername server -adminpassword {{depot-password:ADMIN_PASSWORD}} -port {{PORT_GAME}} -udpport {{PORT_QUERY}} -cachedir={{arg:INSTANCE_DIR}}/Zomboid
                SH;
        }

        return OfficialArchiveGameConfiguration::startupParameters($instance, $parameters);
    }

    /** @var array<string,mixed>|null */
    private static ?array $catalog = null;

    /** @return array<string,mixed> */
    private static function profile(string $gameKey): array
    {
        if (null === self::$catalog) {
            $content = file_get_contents(dirname(__DIR__, 5).'/config/gameserver/setup_profiles.json');
            if (false === $content) {
                throw new \RuntimeException('Die Spielprofile konnten nicht geladen werden.');
            }
            self::$catalog = JsonMap::fromValue(json_decode($content, true, 64, JSON_THROW_ON_ERROR)) ?? [];
        }
        $aliases = JsonMap::strings(JsonMap::fromValue(self::$catalog['aliases'] ?? null) ?? []);
        $profiles = JsonMap::fromValue(self::$catalog['profiles'] ?? null) ?? [];
        $base = preg_replace('/_windows$/D', '', strtolower($gameKey)) ?? strtolower($gameKey);

        return JsonMap::fromValue($profiles[$aliases[$base] ?? $base] ?? null) ?? [];
    }

    /** @return array{title:string,description:string,startup_only:bool} */
    public static function summary(string $gameKey): array
    {
        $profile = self::profile($gameKey);
        $text = JsonMap::strings($profile);

        $titles = JsonMap::strings(JsonMap::fromValue(self::$catalog['titles'] ?? null) ?? []);
        $base = preg_replace('/_windows$/D', '', strtolower($gameKey)) ?? strtolower($gameKey);

        return ['title' => $titles[$base] ?? $text['title'] ?? $gameKey, 'description' => $text['description'] ?? 'Einstellungen aus den am Spieltemplate hinterlegten Dateien.', 'startup_only' => true === ($profile['startup_only'] ?? false)];
    }

    /** @return array<string,mixed> */
    public static function file(string $gameKey, string $path): array
    {
        $files = JsonMap::fromValue(self::profile($gameKey)['files'] ?? null) ?? [];
        $name = strtolower(basename(str_replace('\\', '/', $path)));
        if (!isset($files[$name]) && isset($files['server.cfg']) && preg_match('/^gamemode_[a-z0-9_]+[.]cfg$/D', $name) && in_array(preg_replace('/_windows$/D', '', strtolower($gameKey)), ['cs2', 'csgo_legacy'], true)) {
            $name = 'server.cfg';
        }

        return JsonMap::fromValue($files[$name] ?? null) ?? [];
    }

    public static function format(string $gameKey, string $path): ?string
    {
        return JsonMap::strings(self::file($gameKey, $path))['format'] ?? null;
    }

    /** @return array<string,mixed> */
    public static function field(string $gameKey, string $path, string $key): array
    {
        $fields = JsonMap::fromValue(self::file($gameKey, $path)['fields'] ?? null) ?? [];
        $key = strtolower($key);
        $tail = preg_replace('/^.*[.]/', '', $key) ?? $key;
        $indexed = preg_replace('/(?<=[.])[0-9]+(?=[.]|$)/', '*', $key) ?? $key;

        return JsonMap::fromValue($fields[$key] ?? $fields[$indexed] ?? $fields[$tail] ?? null) ?? [];
    }

    /** @return array<string,mixed> */
    public static function startup(string $gameKey, string $key): array
    {
        $fields = JsonMap::fromValue(self::profile($gameKey)['startup_fields'] ?? null) ?? [];

        return JsonMap::fromValue($fields[$key] ?? null) ?? [];
    }

    /** Keep legacy hard-coded slot arguments consistent with the saved player limit. */
    public static function startParams(string $gameKey, string $parameters, int $slots): string
    {
        $base = preg_replace('/_windows$/D', '', strtolower($gameKey)) ?? strtolower($gameKey);
        $pattern = match ($base) {
            'rust' => '/(\+server[.]maxplayers\s+)(?:[0-9]+|\{\{MAX_PLAYERS\}\})/D',
            'ark' => '/([?&]MaxPlayers=)(?:[0-9]+|\{\{MAX_PLAYERS\}\})/i',
            default => null,
        };
        if (null === $pattern) {
            return $parameters;
        }

        return preg_replace_callback($pattern, static fn (array $match): string => $match[1].$slots, $parameters) ?? $parameters;
    }

    public static function isAdminOnly(Template $template, string $variable): bool
    {
        if (in_array(strtolower($template->getGameKey()), ['v_rising', 'v_rising_windows'], true) && (str_starts_with(strtoupper($variable), 'VR_RCON_') || in_array(strtoupper($variable), ['ADDRESS', 'VR_ADDRESS', 'VR_BIND_ADDRESS', 'VR_MAX_USERS', 'VR_MAX_ADMINS'], true))) {
            return true;
        }
        if ('' === $variable) {
            return false;
        }
        $requirements = array_merge($template->getRequirementVars(), $template->getRequirementSecrets());
        foreach (array_keys($requirements) as $index) {
            $text = JsonMap::strings($requirements[$index]);
            if (trim($text['key'] ?? '') === $variable && 'admin_only' === strtolower(trim($text['scope'] ?? 'customer_allowed'))) {
                return true;
            }
        }

        return false;
    }

    public static function managed(string $gameKey, string $path, string $key, ?Template $template = null): bool
    {
        $field = self::field($gameKey, $path, $key);
        if (true === ($field['readonly'] ?? false)) {
            return true;
        }
        if (null !== $template) {
            if ('serverhostsettings.json' === strtolower(basename(str_replace('\\', '/', $path))) && in_array(strtolower($key), ['maxconnectedusers', 'maxconnectedadmins'], true) && VRisingHostConfiguration::hasCapacityOverride($template)) {
                return true;
            }
            $variable = JsonMap::strings($field)['startup_var'] ?? '';
            if (self::isAdminOnly($template, $variable)) {
                return true;
            }
            if (GameConfigurationFields::slots($key)) {
                foreach (['MAX_PLAYERS', 'MAXPLAYERS', 'SLOTS', 'SV_MAXPLAYERS'] as $slotVariable) {
                    if (self::isAdminOnly($template, $slotVariable)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
