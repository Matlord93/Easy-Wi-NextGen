<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Application\Configuration\SourceServerSetup;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Config\ScalarValue;

/** @psalm-type PortDefinition = array{name: string, protocol: string, ...<array-key, mixed>} */
final class MinecraftPortPlan
{
    /** @return list<PortDefinition> */
    public static function definitions(Template $template, array $settings, GameserverStorageMode $mode = GameserverStorageMode::Auto, ?int $existingPortCount = null): array
    {
        if (SevenDaysToDiePorts::usesSharedConfig($template, $mode)) {
            $ports = self::normalizeDefinitions($template->getRequiredPorts());
            if (array_column($ports, 'name') === ['game', 'query', 'rcon']) {
                $ports[] = ['name' => 'game_follower', 'label' => 'Game (UDP +3)', 'protocol' => 'udp'];
            }

            return $ports;
        }
        if (!array_key_exists('EASYWI_MINECRAFT_MANAGED_PORTS', $settings)) {
            return self::templateDefinitions($template, $mode, $existingPortCount);
        }
        $type = $template->getInstallResolver()['type'] ?? '';
        if (!in_array($type, ['minecraft_vanilla', 'papermc_paper', 'minecraft_spigot', 'minecraft_bedrock', 'minecraft_bungeecord'], true)) {
            return self::templateDefinitions($template, $mode, $existingPortCount);
        }
        $ports = [['name' => 'game', 'label' => 'Game', 'protocol' => 'minecraft_bedrock' === $type ? 'udp' : 'tcp']];
        if ('minecraft_bedrock' === $type) {
            $ports[] = ['name' => 'gamev6', 'label' => 'Game IPv6', 'protocol' => 'udp'];

            return $ports;
        }
        if ('minecraft_bungeecord' !== $type && ($settings['EASYWI_MINECRAFT_RCON'] ?? '') === '1') {
            $ports[] = ['name' => 'rcon', 'label' => 'RCON', 'protocol' => 'tcp'];
        }
        if (($settings['EASYWI_MINECRAFT_QUERY'] ?? '') === '1') {
            $ports[] = ['name' => 'query', 'label' => 'Query', 'protocol' => 'udp'];
        }

        return $ports;
    }

    /** @return list<PortDefinition> */
    private static function templateDefinitions(Template $template, GameserverStorageMode $mode, ?int $existingPortCount): array
    {
        $definitions = self::normalizeDefinitions($template->getRequiredPorts());
        $definitions = BohemiaSharedConfiguration::portDefinitions($template, $mode, $definitions);
        $definitions = ArkSharedConfiguration::portDefinitions($template, $mode, $definitions);
        $definitions = ConanEnhancedSharedConfiguration::portDefinitions($template, $mode, $definitions, $existingPortCount);
        $definitions = FiveMSharedConfiguration::portDefinitions($template, $mode, $definitions);
        $definitions = OfficialArchiveGameConfiguration::portDefinitions($template, $definitions);
        $definitions = WineSharedConfiguration::portDefinitions($template, $mode, $definitions);
        $definitions = SquadSharedConfiguration::portDefinitions($template, $mode, $definitions, $existingPortCount);
        $definitions = WindroseSharedConfiguration::portDefinitions($template, $mode, $definitions);
        if (self::usesArma3FixedPorts($template)) {
            $definitions[] = ['name' => 'steam_master', 'label' => 'Steam master (UDP +2)', 'protocol' => 'udp'];
            $definitions[] = ['name' => 'voice_reserved', 'label' => 'VoN reserved (UDP +3)', 'protocol' => 'udp'];
            $definitions[] = ['name' => 'battleye', 'label' => 'BattlEye (UDP +4)', 'protocol' => 'udp'];
        }

        return $definitions;
    }

    private static function usesArma3FixedPorts(Template $template): bool
    {
        return $template->getGameKey() === 'arma3'
            && $template->getSteamAppId() === 233780
            && trim($template->getStartParams()) === '{{INSTANCE_DIR}}/arma3server_x64 -config=server.cfg -port={{PORT_GAME}} -name=server'
            && array_column($template->getRequiredPorts(), 'name') === ['game', 'query']
            && array_column($template->getRequiredPorts(), 'protocol') === ['udp', 'udp'];
    }

    /**
     * Bedrock may use UDP RakNet or TCP signaling plus UDP NetherNet.
     * @param list<array{role: string, protocol: string, port: int}> $reservations
     * @return list<array{role: string, protocol: string, port: int}>
     */
    public static function withBedrockSignaling(Template $template, array $reservations): array
    {
        if (($template->getInstallResolver()['type'] ?? '') !== 'minecraft_bedrock') {
            return $reservations;
        }
        foreach ($reservations as $reservation) {
            if ('signaling' === $reservation['role']) {
                return $reservations;
            }
        }
        foreach ($reservations as $reservation) {
            if ('game' === $reservation['role']) {
                $reservations[] = ['role' => 'signaling', 'protocol' => 'tcp', 'port' => $reservation['port']];
                break;
            }
        }

        return $reservations;
    }

    /**
     * @param list<array{role: string, protocol: string, port: int}> $reservations
     * @return list<array{role: string, protocol: string, port: int}>
     */
    public static function withHl2dmRcon(Template $template, array $reservations): array
    {
        if (!SourceServerSetup::matchesStockLinuxHl2dm($template)) {
            return $reservations;
        }

        $ports = array_column($reservations, 'port', 'role');
        $protocols = array_column($reservations, 'protocol', 'role');
        $game = $ports['game'] ?? null;
        if ($game === null || ($ports['query'] ?? null) !== $game + 1 || ($ports['rcon'] ?? null) !== $game + 2
            || ($protocols['game'] ?? null) !== 'udp' || ($protocols['query'] ?? null) !== 'udp' || ($protocols['rcon'] ?? null) !== 'tcp') {
            return $reservations;
        }
        foreach ($reservations as $index => $reservation) {
            if ($reservation['role'] === 'rcon') {
                $reservations[$index]['port'] = $game;
                break;
            }
        }

        return $reservations;
    }

    /** @return list<PortDefinition> */
    public static function forInstance(Instance $instance, ?int $existingPortCount = null): array
    {
        $template = $instance->getTemplate();
        $definitions = self::definitions($template, $instance->getSetupVars(), $instance->getStorageMode(), $existingPortCount);
        if ($existingPortCount === 2 && $instance->getStorageMode() !== GameserverStorageMode::Shared && self::usesArma3FixedPorts($template)) {
            // Existing two-number blocks keep their addresses until an operator replaces the lease.
            return array_slice($definitions, 0, 2);
        }

        return $definitions;
    }

    /**
     * @template TKey of array-key
     * @template TValue
     * @param array<TKey, TValue> $existing
     * @return array<TKey|string, TValue|string>
     */
    public static function settings(Template $template, bool $rcon, bool $query, array $existing = []): array
    {
        $type = $template->getInstallResolver()['type'] ?? '';
        if (!in_array($type, ['minecraft_vanilla', 'papermc_paper', 'minecraft_spigot', 'minecraft_bedrock', 'minecraft_bungeecord'], true)) {
            return $existing;
        }
        $rcon = $rcon && !in_array($type, ['minecraft_bedrock', 'minecraft_bungeecord'], true);
        $existing['EASYWI_MINECRAFT_MANAGED_PORTS'] = '1';
        $existing['EASYWI_MINECRAFT_RCON'] = $rcon ? '1' : '0';
        $existing['EASYWI_MINECRAFT_QUERY'] = $query && 'minecraft_bedrock' !== $type ? '1' : '0';
        if ($rcon && '' === trim(ScalarValue::text($existing['RCON_PASSWORD'] ?? null))) {
            $existing['RCON_PASSWORD'] = bin2hex(random_bytes(24));
        }

        return $existing;
    }
    /**
     * @param array<array-key, mixed> $definitions
     * @return list<PortDefinition>
     */
    private static function normalizeDefinitions(array $definitions): array
    {
        $ports = [];
        foreach (array_keys($definitions) as $key) {
            $port = JsonArray::fromValue($definitions[$key]);
            $strings = JsonMap::strings($port);
            if ($port === null || !isset($strings['name']) || $strings['name'] === '') {
                throw new \InvalidArgumentException('Template port definition requires a name.');
            }
            $port['name'] = $strings['name'];
            $port['protocol'] = $strings['protocol'] ?? 'udp';
            $ports[] = $port;
        }

        return $ports;
    }
}
