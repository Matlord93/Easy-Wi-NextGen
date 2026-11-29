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

            return $ports;
        }

        $block = $this->blocks->findByInstance($instance);
        if ($block === null || $block->getInstance()?->getId() !== $instance->getId()
            || $block->getPool()->getNode()->getId() !== $nodeId) {
            return [];
        }

        $definitions = MinecraftPortPlan::forInstance($instance);
        $ports = $block->getPorts();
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

        return SevenDaysToDiePorts::withTcpServices($template, MinecraftPortPlan::withBedrockSignaling($template, $reservations));
    }
}
