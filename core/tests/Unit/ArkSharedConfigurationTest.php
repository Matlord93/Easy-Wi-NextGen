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
use App\Module\Gameserver\Application\ArkSharedConfiguration;
use App\Module\Gameserver\Application\Configuration\GameSetupProfiles;
use App\Module\Gameserver\Application\MinecraftPortPlan;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ArkSharedConfigurationTest extends TestCase
{
    #[TestWith([ArkSharedConfiguration::LEGACY_START])]
    #[TestWith([ArkSharedConfiguration::NATIVE_START])]
    public function testStockArkUsesItsNativeLinuxExecutableAndEachStorageModeKeepsItsPortLayout(string $storedStartup): void
    {
        $instance = $this->instance('ark');
        $instance->getTemplate()->setStartParams($storedStartup);
        $instance->setCurrentSlots(24);

        $directory = 'cd -- {{arg:INSTANCE_DIR}}/ShooterGame/Binaries/Linux';
        $native = "exec ./ShooterGameServer 'TheIsland?SessionName='{{ark-session:SERVER_NAME}}'"
            .'?Port={{PORT_GAME}}?QueryPort={{PORT_QUERY}}';
        $dedicated = $directory.' && (test -x ./ShooterGameServer || chmod u+x -- ./ShooterGameServer) && '
            .$native."?RCONPort={{PORT_RCON}}?MaxPlayers=24?listen' -log";
        foreach ([GameserverStorageMode::Dedicated, GameserverStorageMode::Auto] as $mode) {
            $instance->setStorageMode($mode);
            self::assertSame($dedicated, GameSetupProfiles::startupParameters($instance));
            self::assertSame($dedicated, GameSetupProfiles::sharedDepotStartupParameters($instance, $storedStartup));
            self::assertSame(['game', 'query', 'rcon'], array_column(MinecraftPortPlan::forInstance($instance), 'name'));
        }

        $instance->setStorageMode(GameserverStorageMode::Shared);
        self::assertSame(
            $directory.' && '.$native.'?RCONEnabled=True?RCONPort={{PORT_RCON}}'
                ."?MaxPlayers=24?listen?ServerAdminPassword='{{depot-password:ARK_ADMIN_PASSWORD}} -log",
            GameSetupProfiles::startupParameters($instance),
        );
        self::assertSame(['game', 'rcon', 'query'], array_column(MinecraftPortPlan::forInstance($instance), 'name'));
    }

    public function testCustomAndWindowsLaunchersKeepTheirStartupParameters(): void
    {
        $instance = $this->instance('ark');
        $instance->getTemplate()->setStartParams('/opt/ark/custom-start -custom-map');
        self::assertSame('/opt/ark/custom-start -custom-map', GameSetupProfiles::startupParameters($instance));

        $windows = $this->instance('ark_windows');
        $original = $windows->getTemplate()->getStartParams();
        self::assertStringContainsString('/ShooterGameServer.exe ', $original);
        self::assertSame($original, GameSetupProfiles::sharedDepotStartupParameters($windows, $original));

        $instance->getTemplate()->setStartParams(ArkSharedConfiguration::LEGACY_START);
        $instance->getTemplate()->setSupportedOs(['windows']);
        self::assertSame(ArkSharedConfiguration::LEGACY_START, GameSetupProfiles::sharedDepotStartupParameters($instance, ArkSharedConfiguration::LEGACY_START));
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

        return new Instance(
            new User('ark@example.test', UserType::Customer), $template, new Agent('node-ark', []),
            1, 8192, 20, null, InstanceStatus::Stopped, InstanceUpdatePolicy::Manual, 64,
        );
    }
}
