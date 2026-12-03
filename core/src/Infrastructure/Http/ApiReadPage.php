<?php

declare(strict_types=1);

namespace App\Infrastructure\Http;

use App\Security\ApiTokenIdentity;
use Symfony\Component\HttpFoundation\Request;

final readonly class ApiReadPage
{
    private const int DEFAULT_LIMIT = 50;
    private const int MAX_LIMIT = 100;
    private const int MAX_OFFSET = 1_000_000;

    private function __construct(public int $limit, public int $offset)
    {
    }

    public static function forToken(Request $request): ?self
    {
        if (null === ApiTokenIdentity::fromRequest($request)?->token) {
            return null;
        }

        return self::fromRequest($request);
    }

    public static function fromRequest(Request $request): self
    {
        return new self(
            min(self::MAX_LIMIT, max(1, $request->query->getInt('limit', self::DEFAULT_LIMIT))),
            min(self::MAX_OFFSET, max(0, $request->query->getInt('offset'))),
        );
    }

    public function nextOffset(int $fetched): ?int
    {
        $next = $this->offset + $this->limit;

        return $fetched > $this->limit && $next <= self::MAX_OFFSET ? $next : null;
    }
}
