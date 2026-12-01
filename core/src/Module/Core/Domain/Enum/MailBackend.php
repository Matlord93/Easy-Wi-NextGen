<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Enum;

enum MailBackend: string
{
    case None = 'none';
    case Local = 'local';
    case Panel = 'panel';
    case External = 'external';

    /** @param mixed $value saved setting, with malformed values falling back to local mail */
    public static function normalize(mixed $value): self
    {
        $candidate = is_string($value) ? strtolower(trim($value)) : '';

        return self::tryFrom($candidate) ?? self::Local;
    }
}
