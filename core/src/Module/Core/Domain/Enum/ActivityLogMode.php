<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Enum;

enum ActivityLogMode: string
{
    case All = 'all';
    case Customers = 'customers';
    case Errors = 'errors';

    public static function fromSetting(mixed $value): self
    {
        return (is_string($value) ? self::tryFrom($value) : null) ?? self::All;
    }
}
