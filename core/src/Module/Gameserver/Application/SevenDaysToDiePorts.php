<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Domain\Entity\PortBlock;

final class SevenDaysToDiePorts
{
    public const string STOCK_START = '{{INSTANCE_DIR}}/startserver.sh -configfile=serverconfig.xml -quit -batchmode -nographics -dedicated';
    private const string NATIVE_START = 'LD_LIBRARY_PATH=. exec {{arg:INSTANCE_DIR}}/7DaysToDieServer.x86_64'
        .' -logfile - -configfile=serverconfig.xml -quit -batchmode -nographics -dedicated';
    private const string NATIVE_OUTPUT = <<<'SH'
        output_log="./output_log__$(date +%Y-%m-%d__%H-%M-%S).txt"
        trap '' HUP
        exec > >(trap '' TERM INT; exec tee -a --output-error=warn -- "$output_log") 2>&1
        trap - HUP
        SH;

    public static function usesSharedConfig(Template $template, GameserverStorageMode $mode): bool
    {
        return GameserverStorageMode::Shared === $mode && self::usesStockStartup($template);
    }

    public static function startupParameters(Template $template, GameserverStorageMode $mode, string $parameters): ?string
    {
        if (!self::usesStockStartup($template) || trim($parameters) !== self::STOCK_START) {
            return null;
        }

        // Keep the logger running when an early engine exit closes the controlling terminal.
        $saveDirectory = GameserverStorageMode::Shared === $mode ? ' -UserDataFolder={{arg:INSTANCE_DIR}}/.local/share/7DaysToDie' : '';

        return self::NATIVE_OUTPUT."\n".self::NATIVE_START.$saveDirectory;
    }

    private static function usesStockStartup(Template $template): bool
    {
        return 'seven_days_to_die' === $template->getGameKey() && 294420 === $template->getSteamAppId()
            && trim($template->getStartParams()) === self::STOCK_START;
    }

    public static function usesDefaultConfig(Template $template): bool
    {
        return 'seven_days_to_die' === $template->getGameKey()
            && 1 === preg_match('/^\{\{INSTANCE_DIR\}\}\/startserver\.sh\s+-configfile=serverconfig\.xml(?:\s+-(?:quit|batchmode|nographics|dedicated))*$/D', trim($template->getStartParams()));
    }

    public static function reservedGamePort(Template $template, ?PortBlock $block): ?int
    {
        return self::usesDefaultConfig($template) ? $block?->getStartPort() : null;
    }

    /**
     * @param list<array{role:string,protocol:string,port:int}> $reservations
     * @return list<array{role:string,protocol:string,port:int}>
     */
    public static function withTcpServices(Template $template, array $reservations, GameserverStorageMode $mode): array
    {
        if (!self::usesDefaultConfig($template)) {
            return $reservations;
        }
        $ports = array_column($reservations, 'port', 'role');
        $shared = self::usesSharedConfig($template, $mode);
        if (count($ports) !== ($shared ? 4 : 3) || !isset($ports['game'], $ports['query'], $ports['rcon'])
            || $ports['query'] !== $ports['game'] + 1 || $ports['rcon'] !== $ports['game'] + 2
            || ($shared && ($ports['game_follower'] ?? null) !== $ports['game'] + 3)) {
            return $reservations;
        }

        // The UDP followers already belong to the instance's exclusive block.
        // TCP listeners can use the same numbers as UDP without a conflict.
        foreach ($reservations as $index => $reservation) {
            if ('rcon' === $reservation['role']) {
                $reservations[$index] = ['role' => 'litenetlib', 'protocol' => 'udp', 'port' => $reservation['port']];
            }
        }
        $reservations[] = ['role' => 'game_tcp', 'protocol' => 'tcp', 'port' => $ports['game']];
        $reservations[] = ['role' => 'webdashboard', 'protocol' => 'tcp', 'port' => $ports['query']];
        $reservations[] = ['role' => 'telnet', 'protocol' => 'tcp', 'port' => $ports['rcon']];

        return $reservations;
    }
}
