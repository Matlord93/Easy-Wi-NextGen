<?php

declare(strict_types=1);

namespace App\Security;

use App\Module\Core\Domain\Entity\ApiToken;
use Symfony\Component\HttpFoundation\Request;

/** Server-side marker also prevents session fallback for a rejected API credential. */
final readonly class ApiTokenIdentity
{
    public const ATTRIBUTE = '_api_token_identity';

    public ?string $authenticatedHash;

    public function __construct(public ?ApiToken $token)
    {
        $this->authenticatedHash = $token?->getTokenHash();
    }

    public static function fromRequest(Request $request): ?self
    {
        return self::validated($request->attributes->get(self::ATTRIBUTE));
    }

    private static function validated(mixed $value): ?self
    {
        return $value instanceof self ? $value : null;
    }

}
