<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Application\Contracts\RentalCapacity;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Ports\Application\GamePortPoolPolicy;
use App\Module\Ports\Application\PortCheckUnavailable;
use App\Module\Ports\Application\PortLeaseManagerInterface;
use App\Module\Ports\Domain\Entity\PortAllocation;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use App\Module\Ports\Infrastructure\Repository\PortBlockRepositoryInterface;
use App\Module\Ports\Infrastructure\Repository\PortPoolRepositoryInterface;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class GameserverSwitchPortReservation
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PortBlockRepositoryInterface $portBlocks,
        private PortPoolRepositoryInterface $portPools,
        private PortLeaseManagerInterface $leases,
        private RentalCapacity $capacity,
    ) {
    }

    /**
     * Reserve one exclusive range large enough for each game in turn.
     * The original start port remains assigned when an existing range grows.
     *
     * @param list<Template> $alternatives
     */
    public function reserveForGames(Instance $instance, array $alternatives, ?int $quotedCount = null): void
    {
        $currentWidth = count(MinecraftPortPlan::forInstance($instance));
        $needed = $currentWidth;
        foreach ($alternatives as $template) {
            $needed = max($needed, GameserverSwitchCompatibility::requiredPortCount($template, $instance->getStorageMode()));
        }
        if ($quotedCount !== null && $needed > $quotedCount) {
            throw new \DomainException('customer_game_switch_ports');
        }
        $width = max($needed, $quotedCount ?? 0);
        if ($width === 0) {
            return;
        }

        $this->entityManager->getConnection()->transactional(function () use ($instance, $alternatives, $currentWidth, $quotedCount, $width): void {
            if ($quotedCount === null) {
                // Checkout acquires the sales-capacity lock before the host lock as well.
                $this->capacity->assertAdditionalGameserverPorts($instance, $width);
            }
            $this->entityManager->lock($instance->getNode(), LockMode::PESSIMISTIC_WRITE);
            $block = $this->portBlocks->findByInstance($instance);
            if ($block !== null) {
                $this->entityManager->refresh($block);
            }
            if ($this->hasSeparateAllocations($instance)) {
                foreach ($alternatives as $template) {
                    $this->assertSeparateAllocationsCompatible($instance, $template);
                }
                if ($block === null) {
                    throw new \DomainException('customer_game_switch_separate_ports');
                }
            }
            $templates = $currentWidth > 0 ? [$instance->getTemplate()] : [];
            foreach ($alternatives as $alternative) {
                if (GameserverSwitchCompatibility::requiredPortCount($alternative, $instance->getStorageMode()) > 0) {
                    $templates[] = $alternative;
                }
            }

            $pools = $this->commonPools($instance->getNode(), $templates);
            if ($pools === [] || ($block !== null && !in_array($block->getPool(), $pools, true))) {
                throw new \DomainException('customer_game_switch_port_pool');
            }

            if ($block !== null) {
                $this->expandBlock($block, $width);
            } else {
                if ($instance->getAssignedPort() !== null) {
                    throw new \DomainException('customer_game_switch_separate_ports');
                }
                $block = $this->allocateBlock($instance, $pools, $width);
                $block->assignInstance($instance);
                $instance->setPortBlockId($block->getId());
            }
            if ($instance->getAssignedPort() === null) {
                $instance->setAssignedPort($block->getStartPort());
            }
            $this->entityManager->flush();
        });
    }

    public function assertSwitchPorts(Instance $source, Instance $target): void
    {
        if ($this->hasSeparateAllocations($source)) {
            $this->assertSeparateAllocationsCompatible($source, $target->getTemplate());
        }
        $width = count(MinecraftPortPlan::forInstance($target));
        if ($width === 0) {
            return;
        }
        $block = $this->portBlocks->findByInstance($source);
        if ($block === null || count($block->getPorts()) < $width) {
            throw new \DomainException('customer_game_switch_ports');
        }
        if (!in_array($block->getPool(), $this->commonPools($source->getNode(), [$target->getTemplate()]), true)) {
            throw new \DomainException('customer_game_switch_port_pool');
        }
    }

    private function hasSeparateAllocations(Instance $instance): bool
    {
        return $this->entityManager->getRepository(PortAllocation::class)->count(['instance' => $instance]) > 0;
    }

    private function assertSeparateAllocationsCompatible(Instance $source, Template $target): void
    {
        if (!GameserverSwitchCompatibility::separatePortAssignmentsCompatible($source, $target)) {
            throw new \DomainException('customer_game_switch_separate_ports');
        }
    }

    /**
     * @param list<Template> $templates
     * @return list<PortPool>
     */
    private function commonPools(Agent $node, array $templates): array
    {
        $pools = $this->portPools->findBy(['node' => $node]);
        $common = $pools;
        foreach ($templates as $template) {
            $eligible = GamePortPoolPolicy::select($pools, $template);
            $common = array_values(array_filter($common, static fn (PortPool $pool): bool => in_array($pool, $eligible, true)));
        }

        return $common;
    }

    private function expandBlock(PortBlock $block, int $width): void
    {
        if (count($block->getPorts()) >= $width) {
            return;
        }
        try {
            $this->leases->extendBlock($block, $width);
        } catch (\RuntimeException $error) {
            throw new \DomainException('customer_game_switch_ports_unavailable', previous: $error);
        }
    }

    /** @param list<PortPool> $pools */
    private function allocateBlock(Instance $instance, array $pools, int $width): PortBlock
    {
        foreach ($pools as $pool) {
            try {
                return $this->leases->allocateBlock($pool, $instance->getCustomer(), $width);
            } catch (PortCheckUnavailable $error) {
                throw new \DomainException('customer_game_switch_ports_unavailable', previous: $error);
            } catch (\RuntimeException) {
                // Try the next eligible pool when this range is occupied.
            }
        }

        throw new \DomainException('customer_game_switch_ports_unavailable');
    }
}
