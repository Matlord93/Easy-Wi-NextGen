<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Infrastructure\Config\JsonArray;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;

/** @psalm-import-type PortDefinition from MinecraftPortPlan */
final class OfficialArchiveGameConfiguration
{
    public const string STANDALONE_CAPABILITY = 'gameserver_official_archive_install';

    private const string FACTORIO_STOCK = '{{INSTANCE_DIR}}/bin/x64/factorio --start-server save.zip --server-settings server-settings.json --port {{PORT_GAME}}';
    private const string TERRARIA_STOCK = '{{INSTANCE_DIR}}/TerrariaServer.bin.x86_64 -config serverconfig.txt';

    public static function startupParameters(Instance $instance, string $parameters): string
    {
        if ($instance->getStorageMode() !== GameserverStorageMode::Shared || trim($parameters) !== trim($instance->getTemplate()->getStartParams())) {
            return $parameters;
        }

        $launcher = self::launcher($instance->getTemplate());

        return null === $launcher
            ? $parameters
            : 'exec ./'.$launcher.' {{PORT_GAME}} '.$instance->getCurrentSlots();
    }

    public static function usesManagedLauncher(Instance $instance): bool
    {
        return ($instance->getStorageMode() === GameserverStorageMode::Shared && self::launcher($instance->getTemplate()) !== null)
            || self::supportsStandaloneArchive($instance);
    }

    public static function supportsStandaloneArchive(Instance $instance, bool $requireDownloadSupport = true): bool
    {
        $template = $instance->getTemplate();

        return self::launcher($template) !== null
            && (!$requireDownloadSupport || in_array($template->getGameKey(), JsonArray::orEmpty($instance->getNode()->getMetadata()[self::STANDALONE_CAPABILITY] ?? null), true));
    }

    /**
     * @param list<PortDefinition> $definitions
     * @return list<PortDefinition>
     */
    public static function portDefinitions(Template $template, array $definitions): array
    {
        if (count($definitions) === 1 && self::matches($template, 'terraria', 105600, self::TERRARIA_STOCK)) {
            // Terraria multiplayer listens on TCP, despite old seeds assigning UDP.
            $definitions[0]['protocol'] = 'tcp';
        }

        return $definitions;
    }

    private static function launcher(Template $template): ?string
    {
        return match (true) {
            self::matches($template, 'factorio', 427520, self::FACTORIO_STOCK) => 'easywi-factorio-start.sh',
            self::matches($template, 'terraria', 105600, self::TERRARIA_STOCK) => 'easywi-terraria-start.sh',
            default => null,
        };
    }

    private static function matches(Template $template, string $gameKey, int $appId, string $parameters): bool
    {
        $required = $template->getRequiredPorts();

        return $template->getGameKey() === $gameKey
            && $template->getSteamAppId() === $appId
            && trim($template->getStartParams()) === $parameters
            && array_column($required, 'name') === ['game']
            && array_column($required, 'protocol') === ['udp'];
    }
}
