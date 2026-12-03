<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Ports\Infrastructure\Repository\PortAllocationRepository;
use App\Module\Ports\Infrastructure\Repository\PortBlockFinderInterface;

final readonly class OpnsenseInstancePorts
{
    public function __construct(
        private PortAllocationRepository $allocations,
        private PortBlockFinderInterface $blocks,
    ) {
    }

    /** @return list<array{role: string, protocol: string, port: int}> */
    public function forInstance(Instance $instance): array
    {
        if ($instance->getId() === null || $instance->getStatus() === InstanceStatus::Suspended) {
            return [];
        }

        $nodeId = $instance->getNode()->getId();
        $allocations = $this->allocations->findByInstance($instance);
        if ($allocations !== []) {
            $ports = [];
            foreach ($allocations as $allocation) {
                if ($allocation->getNode()->getId() === $nodeId) {
                    $ports[] = [
                        'role' => $allocation->getRoleKey(),
                        'protocol' => strtolower($allocation->getProto()),
                        'port' => $allocation->getPort(),
                    ];
                }
            }

            $ports = MinecraftPortPlan::withHl2dmRcon($instance->getTemplate(), $ports);
            $ports = SquadSharedConfiguration::withAdditionalProtocols($instance, $ports);
            $ports = ConanEnhancedSharedConfiguration::withModDownloadPort($instance, $ports);
            $ports = FiveMSharedConfiguration::withTcpEndpoint($instance, $ports);
            $ports = WindroseSharedConfiguration::withTcpGamePort($instance, $ports);

            return ArkSharedConfiguration::withPeerPort($instance, SatisfactoryPorts::withTcpServices($instance, $ports));
        }

        $block = $this->blocks->findByInstance($instance);
        if ($block === null || $block->getInstance()?->getId() !== $instance->getId()
            || $block->getPool()->getNode()->getId() !== $nodeId) {
            return [];
        }

        $ports = $block->getPorts();
        $definitions = MinecraftPortPlan::forInstance($instance, count($ports));
        if (count($ports) < count($definitions)) {
            return [];
        }

        $reservations = [];
        foreach ($definitions as $index => $definition) {
            $reservations[] = [
                'role' => $definition['name'],
                'protocol' => strtolower($definition['protocol']),
                'port' => $ports[$index],
            ];
        }

        $template = $instance->getTemplate();
        $reservations = MinecraftPortPlan::withBedrockSignaling($template, $reservations);
        $reservations = MinecraftPortPlan::withHl2dmRcon($template, $reservations);
        $reservations = SevenDaysToDiePorts::withTcpServices($template, $reservations, $instance->getStorageMode());
        $reservations = SquadSharedConfiguration::withAdditionalProtocols($instance, $reservations);
        $reservations = ConanEnhancedSharedConfiguration::withModDownloadPort($instance, $reservations);
        $reservations = FiveMSharedConfiguration::withTcpEndpoint($instance, $reservations);
        $reservations = WindroseSharedConfiguration::withTcpGamePort($instance, $reservations);

        return ArkSharedConfiguration::withPeerPort($instance, SatisfactoryPorts::withTcpServices($instance, $reservations));
    }
}
