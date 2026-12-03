<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\Instance;
use App\Module\Ports\Domain\Entity\PortBlock;

final class SatisfactoryPorts
{
    public const string QUERY_TYPE = 'satisfactory';
    public const string QUERY_CAPABILITY = 'gameserver_query_satisfactory';

    public static function usesManagedPorts(Instance $instance): bool
    {
        $template = $instance->getTemplate();

        return $template->getGameKey() === 'satisfactory' && $template->getSteamAppId() === 1690800
            && trim($template->getStartParams()) === '{{INSTANCE_DIR}}/FactoryServer.sh -log -unattended'
            && array_column($template->getRequiredPorts(), 'name') === ['game', 'query'];
    }

    public static function reservedGamePort(Instance $instance, ?PortBlock $block): ?int
    {
        return $block !== null && self::usesManagedPorts($instance) ? $block->getStartPort() : null;
    }

    /**
     * @param list<array{role:string,protocol:string,port:int}> $reservations
     * @return list<array{role:string,protocol:string,port:int}>
     */
    public static function withTcpServices(Instance $instance, array $reservations): array
    {
        if (!self::usesManagedPorts($instance)) {
            return $reservations;
        }

        $ports = array_column($reservations, 'port', 'role');
        if (!isset($ports['game'], $ports['query']) || $ports['game'] === $ports['query']) {
            return $reservations;
        }

        // The second reserved slot supplies PORT_QUERY for the reliable TCP listener.
        foreach ($reservations as $index => $reservation) {
            $reservations[$index] = match ($reservation['role']) {
                'game' => ['role' => 'game', 'protocol' => 'udp', 'port' => $ports['game']],
                'query' => ['role' => 'query', 'protocol' => 'tcp', 'port' => $ports['query']],
                'game_tcp' => ['role' => 'game_tcp', 'protocol' => 'tcp', 'port' => $ports['game']],
                default => $reservation,
            };
        }
        if (!isset($ports['game_tcp'])) {
            $reservations[] = ['role' => 'game_tcp', 'protocol' => 'tcp', 'port' => $ports['game']];
        }

        return $reservations;
    }
}
