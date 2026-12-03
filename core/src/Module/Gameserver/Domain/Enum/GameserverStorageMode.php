<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Domain\Enum;

enum GameserverStorageMode: string
{
    case Auto = 'auto';
    case Shared = 'shared';
    case Dedicated = 'dedicated';

    public static function fromConfiguration(string $value): self
    {
        return self::tryFrom($value) ?? self::Auto;
    }
}
