<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Infrastructure\Config\JsonMap;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;

final class HytaleSharedConfiguration
{
    public const string STOCK_START = 'java=java; if command -v java25 >/dev/null 2>&1; then java=java25; fi; exec "$java" $( (({{USE_AOT_CACHE}})) && test -f Server/HytaleServer.aot && printf %s "-XX:AOTCache=Server/HytaleServer.aot" ) -Xms128M $( (({{SERVER_MEMORY}})) && printf %s "-Xmx{{SERVER_MEMORY}}M" ) -jar Server/HytaleServer.jar $( (({{HYTALE_ALLOW_OP}})) && printf %s "--allow-op" ) $( (({{HYTALE_ACCEPT_EARLY_PLUGINS}})) && printf %s "--accept-early-plugins" ) $( (({{DISABLE_SENTRY}})) && printf %s "--disable-sentry" ) --auth-mode {{arg:HYTALE_AUTH_MODE}} --assets Assets.zip --bind 0.0.0.0:{{PORT_GAME}}';

    public static function matchesStockRuntime(Template $template): bool
    {
        return $template->getGameKey() === 'hytale'
            && $template->getSteamAppId() === null
            && $template->getInstallResolver() === []
            && in_array('linux', $template->getSupportedOs(), true)
            && trim($template->getStartParams()) === self::STOCK_START
            && array_column($template->getRequiredPorts(), 'name') === ['game']
            && array_column($template->getRequiredPorts(), 'protocol') === ['udp'];
    }

    public static function startupParameters(Instance $instance, string $parameters): string
    {
        if ($instance->getStorageMode() !== GameserverStorageMode::Shared || !self::matchesStockRuntime($instance->getTemplate())) {
            return $parameters;
        }

        // Netty QUIC and the JVM need native space inside the booked process limit.
        $heapMiB = max(128, intdiv($instance->getRamLimit() * 3, 4));
        $requested = filter_var(JsonMap::strings($instance->getSetupVars())['SERVER_MEMORY'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 128]]);
        if (is_int($requested)) {
            $heapMiB = min($heapMiB, $requested);
        }

        return str_replace('__HEAP_MIB__', (string) $heapMiB, <<<'BASH'
set -eu
cd -- {{arg:INSTANCE_DIR}}/Server
umask 077
unset HYTALE_SERVER_SESSION_TOKEN HYTALE_SERVER_IDENTITY_TOKEN HYTALE_SERVER_AUDIENCE
export HYTALE_DISABLE_UPDATES=true
java=
for candidate in java25 java; do
    version=$("$candidate" -version 2>&1) || continue
    case "$version" in
        *'openjdk version "25.'*|*'openjdk version "25"'*|*'java version "25.'*|*'java version "25"'*)
            java=$candidate
            break
            ;;
    esac
done
if [[ -z "$java" ]]; then
    printf '%s\n' 'Hytale Shared Storage requires Java 25. Install Java 25 through the gameserver role or the system package manager.' >&2
    exit 1
fi
jvm=(-Xms128M -Xmx__HEAP_MIB__M)
options=()
if [[ {{arg:USE_AOT_CACHE}} == 1 && -f HytaleServer.aot ]]; then jvm+=(-XX:AOTCache=HytaleServer.aot); fi
if [[ {{arg:HYTALE_ALLOW_OP}} == 1 ]]; then options+=(--allow-op); fi
if [[ {{arg:HYTALE_ACCEPT_EARLY_PLUGINS}} == 1 ]]; then options+=(--accept-early-plugins); fi
if [[ {{arg:DISABLE_SENTRY}} == 1 ]]; then options+=(--disable-sentry); fi
exec "$java" "${jvm[@]}" -jar HytaleServer.jar "${options[@]}" --auth-mode {{arg:HYTALE_AUTH_MODE}} --assets ../Assets.zip --bind 0.0.0.0:{{PORT_GAME}}
BASH);
    }
}
