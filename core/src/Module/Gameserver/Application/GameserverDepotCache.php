<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Config\ScalarValue;
use App\Module\Core\Application\GameTemplateSeedCatalog;
use App\Module\Core\Application\InstanceBaseDirectory;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;

final readonly class GameserverDepotCache
{
    public const string CAPABILITY = 'gameserver_depot_cache';
    public const string SOURCE1_CAPABILITY = 'gameserver_depot_source1';
    public const string NATIVE_CAPABILITY = 'gameserver_depot_native';
    public const string NATIVE_APPS = 'gameserver_depot_native_apps';
    public const string REGISTERED_DIRECTORIES = 'gameserver_depot_registered_dirs';
    public const string PAYLOAD_KEY = 'game_depot_cache';
    public const string NATIVE_RESTART_KEY = 'game_depot_native_restart';

    private const string REFLINK_DIRECTORIES = 'gameserver_depot_reflink_dirs';
    private const string NON_REFLINK_DIRECTORIES = 'gameserver_depot_non_reflink_dirs';
    private const array SOURCE1_STEAM_APPS = [
        'csgo_legacy' => '740',
        'css' => '232330',
        'tf2' => '232250',
        'hl2dm' => '232370',
        'l4d' => '222840',
        'l4d2' => '222860',
        'dods' => '232290',
        'garrys_mod' => '4020',
    ];
    private const array LEGACY_NATIVE_STEAM_APPS = [
        'rust' => '258550',
        'palworld' => '2394010',
        'satisfactory' => '1690800',
    ];
    private const array NATIVE_STEAM_APPS = [
        ...self::LEGACY_NATIVE_STEAM_APPS,
        'valheim' => '896660',
        'project_zomboid' => '380870',
        'ark' => '376030',
        'seven_days_to_die' => '294420',
        'squad' => '403240',
        'conan_exiles' => '443030',
        'v_rising' => '1829350',
        'enshrouded' => '2278520',
    ];
    private const array SHARED_STEAM_APPS = [
        'cs2' => '730',
        ...self::SOURCE1_STEAM_APPS,
        ...self::NATIVE_STEAM_APPS,
    ];
    private const array OFFICIAL_ARCHIVES = [
        'factorio' => '427520',
        'terraria' => '105600',
        'fivem' => '',
    ];
    private const array REGISTERED_ARCHIVES = [
        'dayz' => '223350',
        'arma3' => '233780',
        'hytale' => '',
        'windrose' => '4129620',
    ];
    private const array PUBLISHER_ARCHIVES = [...self::OFFICIAL_ARCHIVES, ...self::REGISTERED_ARCHIVES];

    private const int SHARED_STORAGE_THRESHOLD_BYTES = 5_000_000_000;

    // Installed publisher files for the supported platform recipe, measured from public manifests
    // on 2026-12-03. Official archive values can be verified upper bounds. See the operations guide.
    private const array VERIFIED_INSTALL_BYTES = [
        730 => 67_993_477_813, // Common depot alone.
        740 => 34_705_746_562,
        232330 => 2_395_331_145,
        232250 => 14_330_944_578,
        232370 => 934_978_331,
        222840 => 8_756_194_950,
        222860 => 9_549_160_153, // Common depot alone for the combined Windows/Linux recipe.
        232290 => 1_881_980_262,
        4020 => 6_886_764_390,
        258550 => 5_712_885_187,
        2394010 => 4_932_070_576,
        1690800 => 2_908_546_965,
        896660 => 2_187_879_577,
        380870 => 7_180_013_985,
        376030 => 22_942_306_343,
        294420 => 17_803_449_012,
        403240 => 14_605_671_203,
        443030 => 4_630_019_930,
        1829350 => 2_024_504_069,
        2278520 => 8_117_188_535,
        'factorio' => 319_846_400,
        'terraria' => 67_110_340,
        'fivem' => 295_563_776,
        'dayz' => 5_457_134_007,
        'arma3' => 5_349_353_448,
    ];

    public function __construct(private GameTemplateSeedCatalog $catalog = new GameTemplateSeedCatalog())
    {
    }

    /**
     * @param array<int, array{key: string, value: string}> $envVars
     * @return array{steam_app_id?: string, source?: string, platforms: non-empty-list<'linux'|'windows'>, require_reflink?: true}|null
     */
    public function recipeFor(Instance $instance, array $envVars, ?string $targetVersion = null): ?array
    {
        $node = $instance->getNode();
        $mode = $instance->getStorageMode();
        if ($mode === GameserverStorageMode::Dedicated || !self::supportsCache($node)
            || $instance->isSharedStorageEnabled() || $instance->getLockedVersion() !== null
            || $instance->getLockedBuildId() !== null || $targetVersion !== null) {
            return null;
        }
        $template = $instance->getTemplate();
        // Auto can also materialize reflinks. Only use it for verified large base installs.
        if ($mode === GameserverStorageMode::Auto && !self::allowsNewSharedStorage($template)) {
            return null;
        }
        if ($mode === GameserverStorageMode::Shared) {
            $appId = self::sharedIdentity($template);
            $baseDirectory = $instance->getInstanceBaseDir();
            if ($appId === null || $baseDirectory === null || !self::supportsSharedProfile($node, $appId, $baseDirectory)
                || !self::supportsInstallationDirectories($node, $baseDirectory, $instance->getInstallPath())) {
                return null;
            }
            if (isset(self::PUBLISHER_ARCHIVES[$appId])) {
                return $this->catalog->matchesOfficialArchiveTemplate($template)
                    ? ['source' => $appId, 'platforms' => ['linux'], 'require_reflink' => true]
                    : null;
            }
        }

        // The normal install must handle account credentials and private depots.
        if ((array_column($envVars, 'value', 'key')['STEAM_LOGIN'] ?? null) !== 'anonymous') {
            return null;
        }

        $recipe = $this->catalog->trustedDepotCacheRecipe($template, self::usesNativeSharedProfile($instance));

        if ($recipe === null) {
            return null;
        }
        $result = [
            'steam_app_id' => (string) $recipe['steam_app_id'],
            'platforms' => $recipe['platforms'],
        ];
        if ($mode === GameserverStorageMode::Shared) {
            $result['require_reflink'] = true;
        }

        return $result;
    }

    public static function allowsNewSharedStorage(Template $template): bool
    {
        $identity = self::sharedIdentity($template);

        return $identity !== null && (self::VERIFIED_INSTALL_BYTES[$identity] ?? 0) > self::SHARED_STORAGE_THRESHOLD_BYTES;
    }

    public function supportsNewSharedStorage(Agent $node, Template $template, string $baseDirectory, ?string $installPath = null): bool
    {
        return self::allowsNewSharedStorage($template)
            && $this->supportsSharedStorage($node, $template, $baseDirectory, $installPath);
    }

    /**
     * @param array<int, array{key: string, value: string}> $envVars
     * @return array{game_key?: string, steam_app_id?: string, official_game_archive?: string, official_game_archive_slots?: string}
     */
    public function dedicatedArchivePayload(Instance $instance, array $envVars, bool $pinned = false, bool $runtime = false): array
    {
        $template = $instance->getTemplate();
        $game = $template->getGameKey();
        if ($pinned || $instance->getStorageMode() === GameserverStorageMode::Shared || $instance->isSharedStorageEnabled()
            || !OfficialArchiveGameConfiguration::supportsStandaloneArchive($instance, requireDownloadSupport: !$runtime)
            || (array_column($envVars, 'value', 'key')['STEAM_LOGIN'] ?? '') !== 'anonymous'
            || !$this->catalog->matchesOfficialArchiveTemplate($template)) {
            return [];
        }

        // The Agent selects the launcher only after it verifies the local publisher installation.
        return [
            'game_key' => $game,
            'steam_app_id' => (string) $template->getSteamAppId(),
            'official_game_archive' => $game,
            'official_game_archive_slots' => (string) $instance->getCurrentSlots(),
        ];
    }

    public function supportsSharedStorage(Agent $node, Template $template, string $baseDirectory, ?string $installPath = null): bool
    {
        $appId = self::sharedIdentity($template);

        return $appId !== null && self::supportsSharedProfile($node, $appId, $baseDirectory)
            && self::supportsInstallationDirectories($node, $baseDirectory, $installPath)
            && $this->isTrustedSharedTemplate($template, $appId);
    }

    public static function supportsInstallationDirectories(Agent $node, string $baseDirectory, ?string $installPath): bool
    {
        return self::supportsReflinks($node, $baseDirectory)
            && ($installPath === null || self::supportsReflinks($node, $installPath));
    }

    /**
     * @param array<int, Agent> $nodes
     * @param array<int, Template> $templates
     * @return array<int, array<string, array{verified: non-empty-list<string>, rejected: list<string>, exact: bool}>>
     */
    public function sharedInstallationDirectories(array $nodes, array $templates): array
    {
        $supported = [];
        foreach ($templates as $template) {
            $id = $template->getId();
            $appId = self::sharedIdentity($template);
            if ($id === null || $appId === null || !self::allowsNewSharedStorage($template) || !$this->isTrustedSharedTemplate($template, $appId)) {
                continue;
            }
            foreach ($nodes as $node) {
                if (!self::supportsSharedProfile($node, $appId)) {
                    continue;
                }
                $metadata = $node->getMetadata() ?? [];
                $verified = [];
                foreach (self::reportedLinuxDirectories($metadata[self::REFLINK_DIRECTORIES] ?? null) as $directory) {
                    if (self::supportsReflinks($node, $directory) && self::supportsSharedProfile($node, $appId, $directory)) {
                        $verified[] = $directory;
                    }
                }
                if ($verified !== []) {
                    $supported[$id][$node->getId()] = [
                        'verified' => $verified,
                        'rejected' => self::reportedLinuxDirectories($metadata[self::NON_REFLINK_DIRECTORIES] ?? null),
                        'exact' => isset(self::REGISTERED_ARCHIVES[$appId]),
                    ];
                }
            }
        }

        return $supported;
    }

    private function isTrustedSharedTemplate(Template $template, string $identity): bool
    {
        return isset(self::PUBLISHER_ARCHIVES[$identity])
            ? $this->catalog->matchesOfficialArchiveTemplate($template)
            : $this->catalog->trustedDepotCacheRecipe($template, isset(self::NATIVE_STEAM_APPS[$template->getGameKey()])) !== null;
    }

    private static function sharedIdentity(Template $template): ?string
    {
        $key = $template->getGameKey();
        $steamAppId = (string) $template->getSteamAppId();
        if (isset(self::PUBLISHER_ARCHIVES[$key])) {
            return self::PUBLISHER_ARCHIVES[$key] === $steamAppId ? $key : null;
        }

        $appId = self::SHARED_STEAM_APPS[$key] ?? null;

        return $appId === $steamAppId ? $appId : null;
    }

    /** @param array<array-key, mixed> $recipe */
    public static function recipeIdentity(array $recipe): string
    {
        $fields = JsonMap::strings($recipe);

        if (array_key_exists('source', $recipe)) {
            return array_key_exists('steam_app_id', $recipe) ? '' : ($fields['source'] ?? '');
        }

        return $fields['steam_app_id'] ?? '';
    }

    public static function usesNativeSharedProfile(Instance $instance): bool
    {
        return $instance->getStorageMode() === GameserverStorageMode::Shared
            && self::isNativeSharedIdentity(self::sharedIdentity($instance->getTemplate()) ?? '');
    }

    public static function isNativeSharedIdentity(string $appId): bool
    {
        return isset(self::PUBLISHER_ARCHIVES[$appId]) || in_array($appId, self::NATIVE_STEAM_APPS, true);
    }

    public static function supportsSharedProfile(Agent $node, string $appId, ?string $baseDirectory = null): bool
    {
        if (!self::supportsCache($node)) {
            return false;
        }

        $metadata = $node->getMetadata() ?? [];

        return match (true) {
            $appId === self::SHARED_STEAM_APPS['cs2'] => true,
            in_array($appId, self::SOURCE1_STEAM_APPS, true) => ($metadata[self::SOURCE1_CAPABILITY] ?? false) === true,
            self::isNativeSharedIdentity($appId) => self::reportsNativeApp($metadata, $appId, $baseDirectory),
            default => false,
        };
    }

    /**
     * @param array<array-key, mixed> $metadata
     * @return list<string>
     */
    public static function reportedNativeTemplateKeys(array $metadata): array
    {
        $keys = [];
        foreach (self::NATIVE_STEAM_APPS as $gameKey => $appId) {
            if (self::reportsNativeApp($metadata, $appId)) {
                $keys[] = $gameKey;
            }
        }
        foreach (array_keys(self::PUBLISHER_ARCHIVES) as $gameKey) {
            if (self::reportsNativeApp($metadata, $gameKey)) {
                $keys[] = $gameKey;
            }
        }

        return $keys;
    }

    /** @param array<array-key, mixed> $metadata */
    private static function reportsNativeApp(array $metadata, string $appId, ?string $baseDirectory = null): bool
    {
        if (($metadata[self::NATIVE_CAPABILITY] ?? false) !== true) {
            return false;
        }

        if (!array_key_exists(self::NATIVE_APPS, $metadata)) {
            return in_array($appId, self::LEGACY_NATIVE_STEAM_APPS, true);
        }

        $reported = JsonArray::orEmpty($metadata[self::NATIVE_APPS]);

        if (!array_is_list($reported) || !in_array($appId, $reported, true)) {
            return false;
        }
        if (!isset(self::REGISTERED_ARCHIVES[$appId])) {
            return true;
        }
        $registered = JsonArray::orEmpty($metadata[self::REGISTERED_DIRECTORIES] ?? null);
        $directories = JsonArray::orEmpty($registered[$appId] ?? null);
        if (!array_is_list($directories)) {
            return false;
        }
        $normalized = $baseDirectory === null ? null : self::normalizeLinuxPath($baseDirectory);
        foreach (array_filter($directories, 'is_string') as $directory) {
            if (($path = self::normalizeLinuxPath($directory)) !== null
                && ($baseDirectory === null || $path === $normalized)) {
                return true;
            }
        }

        return false;
    }

    private static function supportsCache(Agent $node): bool
    {
        $metadata = $node->getMetadata();
        $os = strtolower(trim(ScalarValue::text($metadata['os'] ?? $node->getLastHeartbeatStats()['os'] ?? null)));

        return ($metadata[self::CAPABILITY] ?? false) === true && $os === 'linux';
    }

    private static function supportsReflinks(Agent $node, string $installPath): bool
    {
        $path = self::normalizeLinuxPath($installPath);
        if ($path === null) {
            return false;
        }
        $metadata = $node->getMetadata() ?? [];
        $specificity = -1;
        $supported = false;
        // A separately probed nested pool can have a different filesystem.
        // Process denials last to resolve conflicting reports conservatively.
        foreach ([self::REFLINK_DIRECTORIES, self::NON_REFLINK_DIRECTORIES] as $key) {
            foreach (self::reportedLinuxDirectories($metadata[$key] ?? null) as $directory) {
                $base = rtrim($directory, '/');
                if (($path === $base || str_starts_with($path, $base.'/')) && strlen($base) >= $specificity) {
                    $specificity = strlen($base);
                    $supported = $key === self::REFLINK_DIRECTORIES;
                }
            }
        }

        return $supported;
    }

    /** @return list<string> */
    private static function reportedLinuxDirectories(mixed $reported): array
    {
        $dirs = [];
        foreach (array_filter(JsonArray::orEmpty($reported), 'is_string') as $directory) {
            if (($path = self::normalizeLinuxPath($directory)) !== null) {
                $dirs[] = $path === '' ? '/' : $path;
            }
        }

        return $dirs;
    }

    private static function normalizeLinuxPath(string $path): ?string
    {
        if (!str_starts_with($path, '/')) {
            return null;
        }
        try {
            $normalized = InstanceBaseDirectory::normalize($path);

            return rtrim(preg_replace('~/+~', '/', $normalized) ?? $normalized, '/');
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
