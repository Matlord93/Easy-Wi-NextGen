<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Domain\Entity\PortBlock;

final class ConanEnhancedSharedConfiguration
{
    private const string EXECUTABLE = '{{arg:INSTANCE_DIR}}/ConanSandbox/Binaries/Linux/ConanSandboxServer-Linux-Shipping';
    public const string NATIVE_START = self::EXECUTABLE.' ConanSandbox -log -stdout -FullStdOutLogOutput -Port={{PORT_GAME}} -QueryPort={{PORT_QUERY}}';
    public const string LEGACY_START = '{{INSTANCE_DIR}}/ConanSandboxServer -log -Port={{PORT_GAME}} -QueryPort={{PORT_QUERY}}';

    public static function usesManagedPorts(Instance $instance): bool
    {
        return $instance->getStorageMode() === GameserverStorageMode::Shared && self::matchesStockRuntime($instance->getTemplate());
    }

    public static function matchesStockRuntime(Template $template): bool
    {
        return $template->getGameKey() === 'conan_exiles'
            && $template->getSteamAppId() === 443030
            && in_array('linux', $template->getSupportedOs(), true)
            && in_array(trim($template->getStartParams()), [self::LEGACY_START, self::NATIVE_START], true)
            && array_column($template->getRequiredPorts(), 'name') === ['game', 'query']
            && array_column($template->getRequiredPorts(), 'protocol') === ['udp', 'udp'];
    }

    public static function startupParameters(Instance $instance, string $parameters): string
    {
        if (!self::matchesStockRuntime($instance->getTemplate())
            || !in_array(trim($parameters), [self::LEGACY_START, self::NATIVE_START], true)) {
            return $parameters;
        }
        if ($instance->getStorageMode() !== GameserverStorageMode::Shared) {
            return 'test -x '.self::EXECUTABLE.' || chmod u+x -- '.self::EXECUTABLE." || exit \$?\nexec ".self::NATIVE_START;
        }

        return 'exec '.self::NATIVE_START.' -RconPort={{PORT_RCON}} -MaxPlayers='.$instance->getCurrentSlots()
            ." '-ini:Engine:[/Script/ConanSandbox.SystemSettings]:ModFileDownload.DownloadPortOffset=0'";
    }

    /**
     * @param list<array{name: string, protocol: string, ...<array-key, mixed>}> $definitions
     * @return list<array{name: string, protocol: string, ...<array-key, mixed>}>
     */
    public static function portDefinitions(Template $template, GameserverStorageMode $mode, array $definitions, ?int $existingPortCount = null): array
    {
        if (!self::matchesStockRuntime($template) || array_column($definitions, 'name') !== ['game', 'query']) {
            return $definitions;
        }
        if ($mode !== GameserverStorageMode::Shared && $existingPortCount === 2) {
            // Existing two-port leases keep their original role assignments.
            return $definitions;
        }

        $ports = [
            $definitions[0],
            ['name' => 'pinger', 'label' => 'Pinger (UDP +1)', 'protocol' => 'udp'],
            $definitions[1],
        ];
        if ($mode === GameserverStorageMode::Shared) {
            $ports[] = ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'];
        }

        return $ports;
    }

    /**
     * @param list<array{role: string, protocol: string, port: int}> $reservations
     * @return list<array{role: string, protocol: string, port: int}>
     */
    public static function withModDownloadPort(Instance $instance, array $reservations): array
    {
        if (!self::usesManagedPorts($instance)) {
            return $reservations;
        }
        $ports = array_column($reservations, 'port', 'role');
        if (!isset($ports['game'], $ports['pinger'], $ports['query'], $ports['rcon']) || isset($ports['mod_download'])
            || $ports['pinger'] !== $ports['game'] + 1 || $ports['query'] !== $ports['game'] + 2
            || $ports['rcon'] !== $ports['game'] + 3) {
            return $reservations;
        }

        // The default mod download listener shares the game port over TCP.
        $reservations[] = ['role' => 'mod_download', 'protocol' => 'tcp', 'port' => $ports['game']];

        return $reservations;
    }

    /** @return array{game: int, query: int}|null */
    public static function reservedGameAndQueryPorts(Instance $instance, ?PortBlock $block): ?array
    {
        if ($block === null || !self::matchesStockRuntime($instance->getTemplate())) {
            return null;
        }

        $game = $block->getStartPort();
        $width = $block->getEndPort() - $game + 1;
        if ($width < 3) {
            return null;
        }
        $definitions = MinecraftPortPlan::forInstance($instance, $width);
        $queryIndex = array_search('query', array_column($definitions, 'name'), true);
        if ($queryIndex === false || $width < count($definitions)) {
            return null;
        }

        return ['game' => $game, 'query' => $game + $queryIndex];
    }
}
