<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;

final class GameserverSwitchCompatibility
{
    /**
     * @param mixed $value Raw persisted game selection. Only CSV strings contain template IDs.
     * @return list<int>
     */
    public static function parseTemplateIds(mixed $value): array
    {
        if (!is_string($value)) {
            return [];
        }

        $ids = [];
        foreach (explode(',', $value) as $part) {
            $id = filter_var(trim($part), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    public static function requiredPortCount(Template $template, GameserverStorageMode $storageMode = GameserverStorageMode::Auto): int
    {
        return count(MinecraftPortPlan::definitions($template, [], $storageMode));
    }

    public static function templatesCompatible(Template $source, Template $target): bool
    {
        if (!in_array('linux', $source->getSupportedOs(), true) || !in_array('linux', $target->getSupportedOs(), true)) {
            return false;
        }

        try {
            self::requiredPortCount($source);
            self::requiredPortCount($target);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    public static function separatePortAssignmentsCompatible(Instance $source, Template $target): bool
    {
        if (SevenDaysToDiePorts::usesDefaultConfig($source->getTemplate()) !== SevenDaysToDiePorts::usesDefaultConfig($target)
            || self::usesBedrock($source->getTemplate()) !== self::usesBedrock($target)) {
            return false;
        }

        try {
            return self::portSignature(MinecraftPortPlan::forInstance($source)) === self::portSignature(MinecraftPortPlan::definitions($target, [], $source->getStorageMode()));
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    private static function usesBedrock(Template $template): bool
    {
        return ($template->getInstallResolver()['type'] ?? '') === 'minecraft_bedrock';
    }

    /**
     * @param list<array{name: string, protocol: string, ...<array-key, mixed>}> $ports
     * @return list<array{string, string}>
     */
    private static function portSignature(array $ports): array
    {
        return array_map(static fn (array $port): array => [strtolower($port['name']), strtolower($port['protocol'])], $ports);
    }
}
