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
use App\Module\Gameserver\Application\Configuration\GameConfigDocument;
use App\Module\Gameserver\Application\Configuration\GameSetupProfiles;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class SharedDepotStartupParametersTest extends TestCase
{
    public function testValheimUsesTheDepotLibrariesAndInstanceSaveDirectoryWithCustomerSettings(): void
    {
        $instance = $this->instance('valheim');
        $instance->setSetupVars(['VALHEIM_PUBLIC' => '0', 'VALHEIM_CROSSPLAY' => '1']);

        $start = GameSetupProfiles::startupParameters($instance);

        self::assertStringStartsWith('SteamAppId=892970 LD_LIBRARY_PATH=./.steam/sdk64:./linux64:./docker exec {{arg:INSTANCE_DIR}}/valheim_server.x86_64 ', $start);
        self::assertStringContainsString('-port {{PORT_GAME}}', $start);
        self::assertStringContainsString('-name {{arg:SERVER_NAME}}', $start);
        self::assertStringContainsString('-world {{arg:WORLD_NAME}}', $start);
        self::assertStringContainsString('-password {{depot-password:SERVER_PASSWORD}}', $start);
        self::assertStringContainsString('-public {{VALHEIM_PUBLIC}} -crossplay', $start);
        self::assertStringEndsWith('-nographics -batchmode -savedir {{arg:INSTANCE_DIR}}/.config/unity3d/IronGate/Valheim', $start);
    }

    public function testProjectZomboidBindsTheAllocatedUdpPortsAndUsesTheConfiguredSaveProfile(): void
    {
        $instance = $this->instance('project_zomboid');

        $start = GameSetupProfiles::startupParameters($instance);

        self::assertStringStartsWith('cd -- {{arg:INSTANCE_DIR}} || exit', $start);
        self::assertStringContainsString('if ! ./jre64/bin/java -version', $start);
        self::assertStringEndsWith('exec ./ProjectZomboid64 -servername server -adminpassword {{depot-password:ADMIN_PASSWORD}} -port {{PORT_GAME}} -udpport {{PORT_QUERY}} -cachedir={{arg:INSTANCE_DIR}}/Zomboid', $start);
        $instance->setStorageMode(GameserverStorageMode::Dedicated);
        self::assertSame($instance->getTemplate()->getStartParams(), GameSetupProfiles::startupParameters($instance));
    }

    #[TestWith([false, null, 'fallback runtime', false])]
    #[TestWith([true, null, null, false])]
    #[TestWith([false, 'custom runtime', 'custom runtime', true])]
    public function testPalworldPreparesItsMissingFilesAndStartsWithTheConfiguredLimit(bool $hasPublisherLibrary, ?string $installedRuntime, ?string $expectedRuntime, bool $hasCustomSettings): void
    {
        $directory = sys_get_temp_dir().'/easywi  palworld-'.bin2hex(random_bytes(8));
        $filesystem = new Filesystem();
        $target = $directory.'/Pal/Binaries/Linux/steamclient.so';
        $settings = $directory.'/Pal/Saved/Config/LinuxServer/PalWorldSettings.ini';
        try {
            $filesystem->mkdir(dirname($target));
            $filesystem->dumpFile($directory.'/PalServer.sh', "#!/bin/sh\nprintf '%s\\n' \"\$PWD\" \"\$0\" \"\$@\"\n");
            $filesystem->dumpFile($directory.'/.steam/sdk64/steamclient.so', 'fallback runtime');
            if ($hasPublisherLibrary) {
                $filesystem->dumpFile($directory.'/linux64/steamclient.so', 'publisher runtime');
            }
            if ($installedRuntime !== null) {
                $filesystem->dumpFile($target, $installedRuntime);
            }
            if ($hasCustomSettings) {
                $filesystem->dumpFile($settings, 'custom settings');
            }

            $instance = $this->instance('palworld');
            $instance->setMaxSlots(24);
            $instance->setCurrentSlots(19);
            $name = 'Test "world" \'name\' \\ & $';
            $password = 'test-only "pass" \\ & $';
            $process = Process::fromShellCommandline(strtr(GameSetupProfiles::startupParameters($instance), [
                '{{arg:INSTANCE_DIR}}' => escapeshellarg($directory),
                '{{PORT_GAME}}' => '20001',
                '{{PORT_QUERY}}' => '20002',
                '{{arg:SERVER_NAME}}' => escapeshellarg($name),
                '{{arg:SERVER_PASSWORD}}' => escapeshellarg($password),
            ]));
            $process->mustRun();
            self::assertStringStartsWith($directory."\n./PalServer.sh\n", $process->getOutput());
            self::assertStringContainsString("-port=20001\n-queryport=20002\n", $process->getOutput());
            self::assertStringContainsString("\n-players=19\n", $process->getOutput());
            self::assertSame($expectedRuntime, is_file($target) ? file_get_contents($target) : null);
            self::assertFalse(is_link($target));
            self::assertSame([], glob($target.'.easywi.*'));
            $content = file_get_contents($settings);
            self::assertIsString($content);
            if ($hasCustomSettings) {
                self::assertSame('custom settings', $content);
            } else {
                self::assertSame([
                    '/Script/Pal.PalGameWorldSettings.OptionSettings.ServerName' => $name,
                    '/Script/Pal.PalGameWorldSettings.OptionSettings.ServerPassword' => $password,
                    '/Script/Pal.PalGameWorldSettings.OptionSettings.ServerPlayerMaxNum' => '19',
                ], GameConfigDocument::values($content, 'unreal'));
            }
            self::assertFalse(is_link($settings));
            self::assertSame([], glob($settings.'.easywi.*'));
        } finally {
            $filesystem->remove($directory);
        }
    }

    public function testOfficialStandalonePalworldUsesTheCurrentSlotsAndCustomStartsArePreserved(): void
    {
        $instance = $this->instance('palworld');
        $instance->setStorageMode(GameserverStorageMode::Dedicated);
        $instance->setMaxSlots(12);
        $instance->setCurrentSlots(30);

        self::assertStringEndsWith(' -players=12', GameSetupProfiles::startupParameters($instance));

        $customStart = $instance->getTemplate()->getStartParams().' -players=8';
        $instance->getTemplate()->setStartParams($customStart);

        self::assertSame($customStart, GameSetupProfiles::startupParameters($instance));
    }

    public function testStandaloneAndCustomizedStartupCommandsRetainTheirOwnArguments(): void
    {
        foreach (['valheim', 'project_zomboid'] as $gameKey) {
            $instance = $this->instance($gameKey);
            $nativeStart = $instance->getTemplate()->getStartParams();
            $instance->setStorageMode(GameserverStorageMode::Dedicated);
            self::assertSame($nativeStart, GameSetupProfiles::startupParameters($instance));

            $instance->setStorageMode(GameserverStorageMode::Shared);
            $instance->getTemplate()->setStartParams($nativeStart.' -custom');
            self::assertSame($nativeStart.' -custom', GameSetupProfiles::startupParameters($instance));
        }
    }

    private function instance(string $gameKey): Instance
    {
        $seed = array_find((new GameTemplateSeedCatalog())->listTemplates(), static fn (array $candidate): bool => $candidate['game_key'] === $gameKey);
        self::assertNotNull($seed);
        $template = new Template(
            $gameKey, $seed['display_name'], null, $seed['steam_app_id'], 'steam', $seed['required_ports'],
            $seed['start_params'], $seed['env_vars'], [], [], [], '', '', [], [],
        );
        $instance = new Instance(new User('depot@example.test', UserType::Customer), $template, new Agent('test-node', []), 1, 2048, 10, null, InstanceStatus::Stopped, InstanceUpdatePolicy::Manual);
        $instance->setStorageMode(GameserverStorageMode::Shared);

        return $instance;
    }
}
