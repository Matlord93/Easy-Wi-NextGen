<?php

declare(strict_types=1);

namespace App\Module\Core\Application;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Domain\Entity\User;
use Symfony\Component\HttpFoundation\Request;

final readonly class AuditLogFilter
{
    private function __construct(
        public ?string $action,
        public ?string $actorEmail,
        public ?int $actorId,
        public ?\DateTimeImmutable $since,
        public ?\DateTimeImmutable $until,
        public ?int $before,
        public ?int $after,
    ) {
    }

    public static function fromRequest(Request $request, ?User $actor = null, bool $paginate = true): self
    {
        $action = mb_substr(trim($request->query->getString('action')), 0, 120);
        $email = $actor === null ? mb_substr(trim($request->query->getString('actor')), 0, 180) : '';
        $before = $paginate ? $request->query->getInt('before') : 0;
        $after = $paginate && $before < 1 ? $request->query->getInt('after') : 0;

        return new self(
            $action !== '' ? $action : null,
            $email !== '' ? $email : null,
            $actor !== null ? EntityIdentifier::require($actor->getId()) : null,
            self::dateBound($request->query->getString('since'), false),
            self::dateBound($request->query->getString('until'), true),
            $before > 0 ? $before : null,
            $after > 0 ? $after : null,
        );
    }

    /** @return array<string, string> */
    public function queryParameters(): array
    {
        $values = [
            'action' => $this->action,
            'actor' => $this->actorEmail,
            'since' => $this->since?->format(DATE_ATOM),
            'until' => $this->until?->format(DATE_ATOM),
        ];

        return array_filter($values, static fn (?string $value): bool => $value !== null);
    }

    private static function dateBound(string $value, bool $endOfDay): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '' || str_contains($value, "\0")) {
            return null;
        }

        foreach (['Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i', 'Y-m-d'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($date === false || \DateTimeImmutable::getLastErrors() !== false) {
                continue;
            }
            if ($format === 'Y-m-d' && $endOfDay) {
                $date = $date->setTime(23, 59, 59);
            }

            return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        }

        return null;
    }
}
