<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Module\Core\Application\GameTemplateSeedCatalog;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\InstanceJobPayloadBuilder;
use App\Module\Gameserver\Application\MinecraftPortPlan;
use App\Module\Gameserver\Application\Query\InstanceQueryResolver;
use App\Module\Gameserver\Application\TemplateInstallResolverInterface;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use App\Module\Ports\Infrastructure\Repository\PortBlockFinderInterface;
use App\Repository\SharedStorageTemplateLocatorInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ConanEnhancedPortPlanTest extends TestCase
{
    #[TestWith([GameserverStorageMode::Dedicated])]
    #[TestWith([GameserverStorageMode::Auto])]
    public function testLinuxConanReservesADistinctPingerWhenTheBlockCanFitIt(GameserverStorageMode $mode): void
    {
        $instance = $this->instance('conan_exiles');
        $instance->setStorageMode($mode);
        $instance->getTemplate()->setRequirements(['query' => ['query_port_behavior' => 'explicit']]);
        self::assertSame(['game', 'pinger', 'query'], array_column(MinecraftPortPlan::forInstance($instance), 'name'));

        $pool = new PortPool($instance->getNode(), 'pool', 'GAME_UDP', 27021, 27024);
        foreach ([2, 3, 4] as $width) {
            $legacy = $width === 2;
            $expected = $legacy ? ['game' => 27021, 'query' => 27022] : ['game' => 27021, 'pinger' => 27022, 'query' => 27023];
            $block = new PortBlock($pool, $instance->getCustomer(), 27021, 27020 + $width);
            $block->assignInstance($instance);
            $blocks = $this->createStub(PortBlockFinderInterface::class);
            $blocks->method('findByInstance')->willReturn($block);
            $builder = new InstanceJobPayloadBuilder(
                $this->createStub(TemplateInstallResolverInterface::class),
                $blocks,
                $this->createStub(SharedStorageTemplateLocatorInterface::class),
            );

            foreach ([$builder->buildSniperInstallPayload($instance), $builder->buildSniperUpdatePayload($instance), $builder->buildRuntimePayload($instance)] as $payload) {
                self::assertSame(array_values($expected), $payload['ports']);
                self::assertSame($expected, array_column($payload['port_reservations'], 'port', 'role'));
                self::assertSame(array_fill(0, count($expected), 'udp'), array_column($payload['port_reservations'], 'protocol'));
                self::assertSame(implode(',', array_keys($expected)), $payload['required_ports']);
            }

            $resolver = new InstanceQueryResolver();
            $instance->setSetupVars([]);
            self::assertSame($expected['query'], $resolver->resolve($instance, $block)->getPort());
            $instance->setSetupVars(['SV_QUERYPORT' => '27015']);
            self::assertSame($legacy ? 27015 : 27023, $resolver->resolve($instance, $block)->getPort());
        }
    }

    public function testCustomLinuxAndWindowsTemplatesKeepTheirPortDefinitions(): void
    {
        $custom = $this->instance('conan_exiles');
        $custom->getTemplate()->setStartParams('/opt/conan/custom-start');
        $windows = $this->instance('conan_exiles_windows');
        foreach ([$custom, $windows] as $instance) {
            self::assertSame(['game', 'query'], array_column(MinecraftPortPlan::forInstance($instance), 'name'));
            self::assertSame(['game', 'query'], array_column(MinecraftPortPlan::forInstance($instance, 4), 'name'));
        }
    }

    private function instance(string $gameKey): Instance
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === $gameKey);
        self::assertNotNull($seed);
        $template = new Template(
            $gameKey, $seed['display_name'], null, $seed['steam_app_id'], 'steam', $seed['required_ports'],
            $seed['start_params'], $seed['env_vars'], [], [], [], '', '', [], [],
            supportedOs: str_ends_with($gameKey, '_windows') ? ['windows'] : ['linux'],
        );
        $node = new Agent('node-conan', []);
        $node->recordHeartbeat([], '1.0.0', '203.0.113.9');

        return new Instance(
            new User('conan@example.test', UserType::Customer), $template, $node,
            1, 8192, 20, null, InstanceStatus::Stopped, InstanceUpdatePolicy::Manual,
        );
    }
}
