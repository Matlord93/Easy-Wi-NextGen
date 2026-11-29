<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\GamePlugin;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Config\ScalarValue;
use App\Repository\GamePluginRepository;
use App\Repository\JobRepositoryInterface;

final class InstanceAddonResolver
{
    public function __construct(
        private readonly GamePluginRepository $gamePluginRepository,
        private readonly JobRepositoryInterface $jobRepository,
        private readonly GithubReleaseAssetUrlResolver $releaseAssets,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function resolve(Instance $instance, bool $checkUpdates = true): array
    {
        $plugins = $this->gamePluginRepository->findByTemplateGameKey($instance->getTemplate());
        if ($plugins === []) {
            return [];
        }
        $savedInstallations = $instance->getAddonInstallations();
        $reset = array_key_exists('reset', $savedInstallations);
        $installedVersions = $reset ? [] : $this->resolveInstalledVersions($instance);
        $legacyJobs = !$reset && array_any($plugins, static fn (GamePlugin $plugin): bool => !array_key_exists($plugin->getId() ?? 0, $savedInstallations))
            ? $this->resolveAddonJobStates($instance) : [];
        $compatibility = $this->resolveCompatibility($instance);

        return array_map(function (GamePlugin $plugin) use ($installedVersions, $savedInstallations, $legacyJobs, $compatibility, $checkUpdates): array {
            $pluginName = strtolower(trim($plugin->getName()));
            $pluginId = $plugin->getId() ?? 0;
            $installedVersion = $installedVersions[$pluginName] ?? null;
            if (array_key_exists($pluginId, $savedInstallations)) {
                $installedVersion = $savedInstallations[$pluginId];
            } elseif (array_key_exists($pluginId, $legacyJobs)) {
                $installedVersion = $legacyJobs[$pluginId];
            }
            $installed = $installedVersion !== null;
            $url = GithubReleaseAssetUrlResolver::sourceFor($plugin);
            $remote = GithubReleaseAssetUrlResolver::requiresResolution($url);
            $release = $checkUpdates && $remote && $compatibility['compatible'] ? $this->releaseAssets->resolve($url) : null;
            $availableVersion = $remote ? ($release['version'] ?? null) : $plugin->getVersion();

            return [
                'id' => $plugin->getId(),
                'key' => $this->slugify($plugin->getName()),
                'name' => $plugin->getName(),
                'description' => $plugin->getDescription(),
                'version' => $availableVersion ?? $plugin->getVersion(),
                'category' => 'template',
                'tags' => [],
                'requires_restart' => true,
                'compatible' => $compatibility['compatible'],
                'incompatible_reason' => $compatibility['incompatible_reason'],
                'installed' => $installed,
                'installed_version' => $installedVersion,
                'update_available' => $installedVersion !== null && $availableVersion !== null && self::isNewerVersion($availableVersion, $installedVersion),
                'update_check_available' => !$remote || $release !== null,
                'source_template' => [
                    'id' => $plugin->getTemplate()->getId(),
                    'name' => $plugin->getTemplate()->getDisplayName(),
                ],
            ];
        }, $plugins);
    }

    public static function isNewerVersion(string $available, string $installed): bool
    {
        $available = ltrim($available, 'vV');
        $installed = ltrim($installed, 'vV');
        if (preg_match('/^\d/', $available) === 1 && preg_match('/^\d/', $installed) === 1) {
            return version_compare($available, $installed, '>');
        }

        return strcasecmp($available, 'latest') !== 0 && strcasecmp($available, $installed) !== 0;
    }

    public function findAddonForInstance(Instance $instance, int $addonId): ?GamePlugin
    {
        $plugin = $this->gamePluginRepository->find($addonId);
        if (!$plugin instanceof GamePlugin) {
            return null;
        }

        $pluginTemplate = $plugin->getTemplate();
        $instanceTemplate = $instance->getTemplate();

        if ($pluginTemplate->getId() !== null && $instanceTemplate->getId() !== null && $pluginTemplate->getId() === $instanceTemplate->getId()) {
            return $plugin;
        }

        if ($this->normalizeGameKey($pluginTemplate->getGameKey()) !== $this->normalizeGameKey($instanceTemplate->getGameKey())) {
            return null;
        }

        return $plugin;
    }

    /**
     * @return array<string, string>
     */
    private function resolveInstalledVersions(Instance $instance): array
    {
        $installedVersions = [];
        // Legacy installations can carry add-on state alongside file overrides.
        $installedRaw = \App\Infrastructure\Config\JsonArray::orEmpty($instance->getConfigOverrides()['addons'] ?? null);
        foreach (array_keys($installedRaw) as $key) {
            $entry = \App\Infrastructure\Config\JsonMap::strings($installedRaw[$key]);
            $name = strtolower(trim($entry['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $installedVersions[$name] = trim($entry['version'] ?? '') ?: 'latest';
        }

        return $installedVersions;
    }

    /**
     * @return array{compatible: bool, incompatible_reason: ?string}
     */
    private function resolveCompatibility(Instance $instance): array
    {
        $supportedOs = array_values(array_filter(array_map(
            static fn (mixed $value): string => strtolower(trim((string) $value)),
            $instance->getTemplate()->getSupportedOs(),
        ), static fn (string $value): bool => $value !== ''));

        if ($supportedOs === []) {
            return ['compatible' => true, 'incompatible_reason' => null];
        }

        $nodeMetadata = $instance->getNode()->getMetadata() ?? [];
        $heartbeatStats = $instance->getNode()->getLastHeartbeatStats() ?? [];
        $nodeOs = strtolower(trim((string) ($nodeMetadata['os'] ?? $heartbeatStats['os'] ?? '')));

        if ($nodeOs !== '' && !in_array($nodeOs, $supportedOs, true)) {
            return [
                'compatible' => false,
                'incompatible_reason' => sprintf('Incompatible OS: %s. Supported: %s', $nodeOs, implode(', ', $supportedOs)),
            ];
        }

        return ['compatible' => true, 'incompatible_reason' => null];
    }

    /**
     * @return array<int, string|null>
     */
    private function resolveAddonJobStates(Instance $instance): array
    {
        $instanceId = $instance->getId() ?? 0;
        if ($instanceId <= 0) {
            return [];
        }

        $statesByPluginId = [];
        foreach ($this->jobRepository->findLatestForInstance($instanceId, 200, ['instance.addon.install', 'instance.addon.update', 'instance.addon.remove'], [JobStatus::Succeeded]) as $job) {
            $payload = JsonMap::strings($job->getPayload());
            $pluginId = (int) ScalarValue::text($job->getPayload()['plugin_id'] ?? null);
            if ($pluginId > 0 && !array_key_exists($pluginId, $statesByPluginId)) {
                $statesByPluginId[$pluginId] = $job->getType() === 'instance.addon.remove' ? null : ($payload['plugin_version'] ?? 'latest');
            }
        }

        return $statesByPluginId;
    }

    private function slugify(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';

        return trim($value, '-');
    }

    private function normalizeGameKey(string $value): string
    {
        return mb_strtolower(trim($value));
    }
}
