<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\GamePlugin;
use App\Module\Core\Domain\Entity\Instance;

final readonly class InstanceAddonJobPayload
{
    public function __construct(private GithubReleaseAssetUrlResolver $releases)
    {
    }

    /** @return array<string, string>|null */
    public function build(Instance $instance, GamePlugin $addon, string $action): ?array
    {
        $url = GithubReleaseAssetUrlResolver::sourceFor($addon);
        $release = null;
        if ($action !== 'remove' && GithubReleaseAssetUrlResolver::requiresResolution($url)) {
            $release = $this->releases->resolve($url);
            if ($release === null) {
                return null;
            }
        }

        return [
            'instance_id' => (string) ($instance->getId() ?? ''),
            'customer_id' => (string) ($instance->getCustomer()->getId() ?? ''),
            'node_id' => $instance->getNode()->getId(),
            'agent_id' => $instance->getNode()->getId(),
            'plugin_id' => (string) ($addon->getId() ?? ''),
            'plugin_name' => $addon->getName(),
            'plugin_version' => $release['version'] ?? $addon->getVersion(),
            'plugin_checksum' => $addon->getChecksum() !== '' ? $addon->getChecksum() : ($release['checksum'] ?? ''),
            'plugin_download_url' => $release['url'] ?? $url,
            'plugin_install_mode' => $addon->getInstallMode(),
            'plugin_extract_subdir' => $addon->getExtractSubdir() ?? '',
        ];
    }
}
