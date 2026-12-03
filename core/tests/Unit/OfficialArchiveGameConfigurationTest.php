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
use App\Module\Gameserver\Application\Configuration\GameSetupProfiles;
use App\Module\Gameserver\Application\MinecraftPortPlan;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use PHPUnit\Framework\TestCase;

final class OfficialArchiveGameConfigurationTest extends TestCase
{
    public function testOfficialArchiveProfilesBindExpectedProtocolAndLauncherToSharedStorage(): void
    {
        foreach (['terraria' => 'tcp', 'factorio' => 'udp'] as $gameKey => $protocol) {
            $instance = $this->instance($gameKey);
            $instance->setCurrentSlots(12);
            $stock = $instance->getTemplate()->getStartParams();
            $instance->setStorageMode(GameserverStorageMode::Shared);

            self::assertSame(
                'exec ./easywi-'.$gameKey.'-start.sh {{PORT_GAME}} 12',
                GameSetupProfiles::startupParameters($instance),
            );
            self::assertSame(['game' => $protocol], array_column(MinecraftPortPlan::forInstance($instance), 'protocol', 'name'));

            $instance->setStorageMode(GameserverStorageMode::Dedicated);
            self::assertSame($stock, GameSetupProfiles::startupParameters($instance));
            self::assertSame(['game' => $protocol], array_column(MinecraftPortPlan::forInstance($instance), 'protocol', 'name'));

            $instance->setStorageMode(GameserverStorageMode::Shared);
            $instance->getTemplate()->setStartParams($stock.' -custom');
            self::assertSame($stock.' -custom', GameSetupProfiles::startupParameters($instance));
        }
    }

    private function instance(string $gameKey): Instance
    {
        $catalog = new GameTemplateSeedCatalog();
        $seed = array_find($catalog->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === $gameKey);
        self::assertNotNull($seed);
        $template = new Template(
            $gameKey, $seed['display_name'], null, $seed['steam_app_id'], 'steam', $seed['required_ports'],
            $seed['start_params'], $seed['env_vars'], [], [], [], '', '', [], [],
        );

        return new Instance(
            new User('archive@example.test', UserType::Customer), $template, new Agent('test-node', []),
            1, 2048, 10, null, InstanceStatus::Stopped, InstanceUpdatePolicy::Manual,
        );
    }
}
