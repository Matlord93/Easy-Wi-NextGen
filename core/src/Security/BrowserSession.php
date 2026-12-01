<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class BrowserSession
{
    public const string INVALIDATED_ATTRIBUTE = 'browser_session_invalidated';

    public static function existing(Request $request): ?SessionInterface
    {
        if ($request->attributes->getBoolean(self::INVALIDATED_ATTRIBUTE) || $request->attributes->getBoolean('_stateless')) {
            return null;
        }

        if (($request->hasSession(true) && $request->getSession()->isStarted()) || ($request->cookies->count() > 0 && $request->hasPreviousSession())) {
            return $request->getSession();
        }

        return null;
    }

    public static function invalidate(Request $request): void
    {
        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if (!$session->isStarted() && (!$request->hasPreviousSession() || !$session->start())) {
            return;
        }

        if ($session->invalidate()) {
            $request->attributes->set(self::INVALIDATED_ATTRIBUTE, true);
        }
    }
}
