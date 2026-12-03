<?php

declare(strict_types=1);

namespace App\Infrastructure\Http;

use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Security\AdminGroupPolicy;
use Symfony\Component\HttpFoundation\Request;

final class RequestActor
{
    public static function user(?Request $request): ?User
    {
        return $request === null ? null : self::asUser($request->attributes->get('current_user'));
    }

    public static function panelAdmin(Request $request): ?User
    {
        $user = self::user($request);
        if ($user === null) {
            return null;
        }
        if ($user->isAdmin() || ($user->getType() === UserType::AdminStaff
            && AdminGroupPolicy::can($request, $request->attributes->getString('_route'), $request->getMethod()))) {
            return $user;
        }

        return null;
    }

    private static function asUser(mixed $value): ?User
    {
        return $value instanceof User ? $value : null;
    }
}
