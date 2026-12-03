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
use App\Module\Gameserver\Application\HytaleSharedConfiguration;
use App\Module\Gameserver\Application\MinecraftPortPlan;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use PHPUnit\Framework\TestCase;

final class HytaleSharedConfigurationTest extends TestCase
{
    public function testLicensedSharedRuntimeUsesPrivateServerDirectoryAndUdpPort(): void
    {
        $instance = $this->instance();
        $instance->setStorageMode(GameserverStorageMode::Shared);
        $command = GameSetupProfiles::startupParameters($instance);

        self::assertStringContainsString('cd -- {{arg:INSTANCE_DIR}}/Server', $command);
        self::assertStringContainsString('umask 077', $command);
        self::assertStringContainsString('unset HYTALE_SERVER_SESSION_TOKEN HYTALE_SERVER_IDENTITY_TOKEN HYTALE_SERVER_AUDIENCE', $command);
        self::assertStringContainsString('HYTALE_DISABLE_UPDATES=true', $command);
        self::assertStringContainsString('-Xmx3072M', $command);
        self::assertStringContainsString('-jar HytaleServer.jar', $command);
        self::assertStringContainsString('--auth-mode {{arg:HYTALE_AUTH_MODE}} --assets ../Assets.zip --bind 0.0.0.0:{{PORT_GAME}}', $command);
        self::assertSame(['game' => 'udp'], array_column(MinecraftPortPlan::forInstance($instance), 'protocol', 'name'));

        $instance->setSetupVars(['SERVER_MEMORY' => '1024']);
        self::assertStringContainsString('-Xmx1024M', GameSetupProfiles::startupParameters($instance));
    }

    public function testManagedLauncherIsLimitedToTheStockLinuxSharedTemplate(): void
    {
        $instance = $this->instance();
        $instance->setStorageMode(GameserverStorageMode::Dedicated);
        self::assertSame(HytaleSharedConfiguration::STOCK_START, GameSetupProfiles::startupParameters($instance));

        $instance->setStorageMode(GameserverStorageMode::Shared);
        $instance->getTemplate()->setStartParams('/opt/custom/start.sh');
        self::assertSame('/opt/custom/start.sh', GameSetupProfiles::startupParameters($instance));
    }

    private function instance(): Instance
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $row): bool => $row['game_key'] === 'hytale');
        self::assertNotNull($seed);
        $template = new Template(
            'hytale', $seed['display_name'], null, null, null, $seed['required_ports'],
            $seed['start_params'], $seed['env_vars'], [], [], [], $seed['install_command'],
            $seed['update_command'], [], [], supportedOs: ['linux'],
        );

        return new Instance(
            new User('hytale@example.test', UserType::Customer), $template, new Agent('test-node', []),
            1, 4096, 10, null, InstanceStatus::Stopped, InstanceUpdatePolicy::Manual,
        );
    }
}
