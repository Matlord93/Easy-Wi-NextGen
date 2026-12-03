<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Module\Core\Application\GameTemplateSeedCatalog;
use App\Module\Core\Domain\Entity\Template;
use PHPUnit\Framework\TestCase;

final class GameTemplateSeedCatalogTest extends TestCase
{
    private GameTemplateSeedCatalog $catalog;

    /** @var array<string, array<string, mixed>> */
    private array $templates;

    protected function setUp(): void
    {
        $this->catalog = new GameTemplateSeedCatalog();
        $this->templates = [];
        foreach ($this->catalog->listTemplates() as $tpl) {
            $key = $tpl['game_key'] ?? '';
            if ($key !== '') {
                $this->templates[$key] = $tpl;
            }
        }
    }

    public function testSelectsNativeSourceDepotRecipesWithTheirPlatformOrder(): void
    {
        $cs2 = $this->createDepotTemplate('cs2');
        $cs2->setStartParams($cs2->getStartParams().' +exec custom.cfg');
        self::assertSame(['steam_app_id' => 730, 'platforms' => ['linux']], $this->catalog->trustedDepotCacheRecipe($cs2));
        self::assertSame(
            ['steam_app_id' => 222860, 'platforms' => ['windows', 'linux']],
            $this->catalog->trustedDepotCacheRecipe($this->createDepotTemplate('l4d2')),
        );
    }

    public function testSkipsCustomInstallersAndUnsupportedTemplates(): void
    {
        foreach (['cs2_windows', 'windrose', 'fivem', 'hytale', 'minecraft_vanilla_all'] as $gameKey) {
            self::assertNull($this->catalog->trustedDepotCacheRecipe($this->createDepotTemplate($gameKey)));
        }

        $cs2 = $this->createDepotTemplate('cs2');
        $cs2->setGameKey('unrecognized_custom');
        self::assertNull($this->catalog->trustedDepotCacheRecipe($cs2));

        $cs2 = $this->createDepotTemplate('cs2');
        $cs2->setInstallCommand(str_replace('{{STEAM_LOGIN}}', 'operator', $cs2->getInstallCommand()));
        self::assertNull($this->catalog->trustedDepotCacheRecipe($cs2));

        $cs2 = $this->createDepotTemplate('cs2');
        $cs2->setUpdateCommand($cs2->getUpdateCommand().' && echo custom');
        self::assertNull($this->catalog->trustedDepotCacheRecipe($cs2));
    }

    private function createDepotTemplate(string $gameKey): Template
    {
        foreach ($this->catalog->listTemplates() as $seed) {
            if ($seed['game_key'] !== $gameKey) {
                continue;
            }

            return new Template(
                gameKey: $gameKey,
                displayName: $seed['display_name'],
                description: null,
                steamAppId: $seed['steam_app_id'],
                sniperProfile: $seed['sniper_profile'],
                requiredPorts: [],
                startParams: $seed['start_params'],
                envVars: [],
                configFiles: [],
                pluginPaths: [],
                fastdlSettings: [],
                installCommand: $seed['install_command'],
                updateCommand: $seed['update_command'],
                installResolver: $seed['install_resolver'],
                allowedSwitchFlags: [],
                supportedOs: $seed['supported_os'] ?? (str_ends_with($gameKey, '_windows') ? ['windows'] : ['linux']),
            );
        }

        self::fail('Unknown template '.$gameKey);
    }

    // -------------------------------------------------------------------------
    // Vanilla
    // -------------------------------------------------------------------------

    public function testVanillaConfigContainsPortGame(): void
    {
        $params = (string) ($this->findConfigFile($this->templates['minecraft_vanilla_all']['config_files'], 'server.properties')['contents'] ?? '');
        self::assertStringContainsString('{{PORT_GAME}}', $params);
        self::assertStringNotContainsString('{{SERVER_PORT}}', $params);
    }

    public function testVanillaConfigContainsServerPort(): void
    {
        $params = (string) ($this->findConfigFile($this->templates['minecraft_vanilla_all']['config_files'], 'server.properties')['contents'] ?? '');
        self::assertStringContainsString('server-port={{PORT_GAME}}', $params);
    }

    public function testVanillaConfigContainsMotd(): void
    {
        $params = (string) ($this->findConfigFile($this->templates['minecraft_vanilla_all']['config_files'], 'server.properties')['contents'] ?? '');
        self::assertStringContainsString('motd={{SERVER_NAME}}', $params);
    }

    public function testVanillaConfigFilesServerPropertiesUsesPortGame(): void
    {
        $configFiles = (array) ($this->templates['minecraft_vanilla_all']['config_files'] ?? []);
        $serverProps = $this->findConfigFile($configFiles, 'server.properties');
        self::assertNotNull($serverProps, 'server.properties config file not found for Vanilla');
        self::assertStringContainsString('server-port={{PORT_GAME}}', (string) ($serverProps['contents'] ?? ''));
        self::assertStringNotContainsString('server-port={{SERVER_PORT}}', (string) ($serverProps['contents'] ?? ''));
    }

    // -------------------------------------------------------------------------
    // Paper
    // -------------------------------------------------------------------------

    public function testPaperConfigContainsPortGame(): void
    {
        $params = (string) ($this->findConfigFile($this->templates['minecraft_paper_all']['config_files'], 'server.properties')['contents'] ?? '');
        self::assertStringContainsString('{{PORT_GAME}}', $params);
        self::assertStringNotContainsString('{{SERVER_PORT}}', $params);
    }

    public function testPaperConfigContainsServerPort(): void
    {
        $params = (string) ($this->findConfigFile($this->templates['minecraft_paper_all']['config_files'], 'server.properties')['contents'] ?? '');
        self::assertStringContainsString('server-port={{PORT_GAME}}', $params);
    }

    public function testPaperConfigContainsMotd(): void
    {
        $params = (string) ($this->findConfigFile($this->templates['minecraft_paper_all']['config_files'], 'server.properties')['contents'] ?? '');
        self::assertStringContainsString('motd={{SERVER_NAME}}', $params);
    }

    public function testPaperConfigFilesServerPropertiesUsesPortGame(): void
    {
        $configFiles = (array) ($this->templates['minecraft_paper_all']['config_files'] ?? []);
        $serverProps = $this->findConfigFile($configFiles, 'server.properties');
        self::assertNotNull($serverProps, 'server.properties config file not found for Paper');
        self::assertStringContainsString('server-port={{PORT_GAME}}', (string) ($serverProps['contents'] ?? ''));
        self::assertStringNotContainsString('server-port={{SERVER_PORT}}', (string) ($serverProps['contents'] ?? ''));
    }

    // -------------------------------------------------------------------------
    // Bedrock
    // -------------------------------------------------------------------------

    public function testBedrockConfigContainsServerPort(): void
    {
        $params = (string) ($this->findConfigFile($this->templates['minecraft_bedrock']['config_files'], 'server.properties')['contents'] ?? '');
        self::assertStringContainsString('server-port={{PORT_GAME}}', $params);
    }

    public function testBedrockConfigContainsServerPortV6(): void
    {
        $params = (string) ($this->findConfigFile($this->templates['minecraft_bedrock']['config_files'], 'server.properties')['contents'] ?? '');
        self::assertStringContainsString('server-portv6={{PORT_GAMEV6}}', $params);
    }

    public function testBedrockConfigContainsPortGame(): void
    {
        $params = (string) ($this->findConfigFile($this->templates['minecraft_bedrock']['config_files'], 'server.properties')['contents'] ?? '');
        self::assertStringContainsString('{{PORT_GAME}}', $params);
    }

    public function testBedrockStartParamsDoesNotContainHardcoded19133(): void
    {
        $params = (string) ($this->templates['minecraft_bedrock']['start_params'] ?? '');
        self::assertStringNotContainsString('19133', $params);
    }

    public function testBedrockConfigContainsServerName(): void
    {
        $params = (string) ($this->findConfigFile($this->templates['minecraft_bedrock']['config_files'], 'server.properties')['contents'] ?? '');
        self::assertStringContainsString('server-name={{SERVER_NAME}}', $params);
    }

    public function testBedrockConfigFilesServerPropertiesUsesPortGameV6ForPortV6(): void
    {
        $configFiles = (array) ($this->templates['minecraft_bedrock']['config_files'] ?? []);
        $serverProps = $this->findConfigFile($configFiles, 'server.properties');
        self::assertNotNull($serverProps, 'server.properties config file not found for Bedrock');
        $contents = (string) ($serverProps['contents'] ?? '');
        self::assertStringContainsString('server-portv6={{PORT_GAMEV6}}', $contents);
        self::assertStringNotContainsString('server-portv6={{PORT_GAME}}', $contents);
    }

    public function testBedrockRequiredPortsIncludeGameV6(): void
    {
        $ports = (array) ($this->templates['minecraft_bedrock']['required_ports'] ?? []);
        $names = array_column($ports, 'name');
        self::assertContains('game', $names, 'Bedrock required_ports should include game (IPv4)');
        self::assertContains('gamev6', $names, 'Bedrock required_ports should include gamev6 (IPv6)');
    }

    public function testBedrockConfigFilesServerPropertiesContainsServerPassword(): void
    {
        $configFiles = (array) ($this->templates['minecraft_bedrock']['config_files'] ?? []);
        $serverProps = $this->findConfigFile($configFiles, 'server.properties');
        self::assertNotNull($serverProps, 'server.properties config file not found for Bedrock');
        self::assertStringContainsString('server-password={{SERVER_PASSWORD}}', (string) ($serverProps['contents'] ?? ''));
    }

    public function testBedrockEnvVarsIncludesMaxPlayers(): void
    {
        $envVars = (array) ($this->templates['minecraft_bedrock']['env_vars'] ?? []);
        $keys = array_column($envVars, 'key');
        self::assertContains('MAX_PLAYERS', $keys, 'Bedrock env_vars should include MAX_PLAYERS');
    }

    public function testWindroseLinuxInstallAndUpdateSelectTheWindowsSteamDepot(): void
    {
        $command = (string) ($this->templates['windrose']['install_command'] ?? '');
        $update = (string) ($this->templates['windrose']['update_command'] ?? '');

        $steamCommand = 'steamcmd +@sSteamCmdForcePlatformType windows +force_install_dir {{INSTANCE_DIR}} +login {{STEAM_LOGIN}} +app_update 4129620';
        self::assertSame($steamCommand.' validate +quit', $command);
        self::assertSame($steamCommand.' +quit', $update);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<int, mixed> $configFiles
     * @return array<string, mixed>|null
     */
    private function findConfigFile(array $configFiles, string $path): ?array
    {
        foreach ($configFiles as $file) {
            if (is_array($file) && ($file['path'] ?? '') === $path) {
                return $file;
            }
        }

        return null;
    }
}
