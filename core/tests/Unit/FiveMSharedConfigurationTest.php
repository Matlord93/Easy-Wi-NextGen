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
use App\Module\Gameserver\Application\FiveMSharedConfiguration;
use App\Module\Gameserver\Application\MinecraftPortPlan;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use PHPUnit\Framework\TestCase;

final class FiveMSharedConfigurationTest extends TestCase
{
    public function testSharedInstanceUsesTheReservedPortOnBothProtocols(): void
    {
        $template = new Template('fivem', 'FiveM', null, null, null, [
            ['name' => 'game_udp', 'protocol' => 'udp'],
            ['name' => 'game_tcp', 'protocol' => 'tcp'],
        ], FiveMSharedConfiguration::STOCK_START, [], [], [], [], '', '', [], [], supportedOs: ['linux']);
        $instance = new Instance(new User('depot@example.test', UserType::Customer), $template, new Agent('test-node', []), 1, 2048, 10, null, InstanceStatus::Stopped, InstanceUpdatePolicy::Manual);
        $instance->setStorageMode(GameserverStorageMode::Shared);

        self::assertSame(['game_udp'], array_column(MinecraftPortPlan::forInstance($instance), 'name'));
        $udp = ['role' => 'game_udp', 'protocol' => 'udp', 'port' => 30120];
        $tcp = ['role' => 'game_tcp', 'protocol' => 'tcp', 'port' => 30120];
        self::assertSame([$udp, $tcp], FiveMSharedConfiguration::withTcpEndpoint($instance, [$udp]));
        self::assertSame([$udp, $tcp], FiveMSharedConfiguration::withTcpEndpoint($instance, [$udp, $tcp]));
        self::assertSame(FiveMSharedConfiguration::startupParameters(), GameSetupProfiles::startupParameters($instance));

        $instance->setStorageMode(GameserverStorageMode::Dedicated);
        self::assertSame(['game_udp', 'game_tcp'], array_column(MinecraftPortPlan::forInstance($instance), 'name'));
        self::assertSame([$udp], FiveMSharedConfiguration::withTcpEndpoint($instance, [$udp]));
        self::assertSame(FiveMSharedConfiguration::STOCK_START, GameSetupProfiles::startupParameters($instance));
    }

    public function testFxServerLicenseKeyIsAnInstanceConfigurationField(): void
    {
        $field = GameSetupProfiles::file('fivem', 'server.cfg')['fields']['sv_licensekey'] ?? null;

        self::assertIsArray($field);
        self::assertSame('password', $field['type']);
        self::assertTrue($field['addable']);
        self::assertSame('sv_licenseKey', $field['write_key']);
    }

    public function testHytaleProvisioningUsesTheOfficialDownloaderOptionsAndQuicPort(): void
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === 'hytale');

        self::assertNotNull($seed);
        self::assertSame(['udp'], array_column($seed['required_ports'], 'protocol'));
        self::assertStringContainsString(' -patchline {{arg:HYTALE_PATCHLINE}} -download-path ', $seed['install_command']);
        self::assertStringContainsString(' -patchline {{arg:HYTALE_PATCHLINE}} -download-path ', $seed['update_command']);
        self::assertStringContainsString('umask 077', $seed['install_command']);
        self::assertStringContainsString('command -v java25', $seed['start_params']);
    }
}
