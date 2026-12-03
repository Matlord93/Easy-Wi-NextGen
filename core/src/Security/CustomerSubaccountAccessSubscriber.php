<?php

declare(strict_types=1);

namespace App\Security;

use App\Infrastructure\Http\RequestActor;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final readonly class CustomerSubaccountAccessSubscriber implements EventSubscriberInterface
{
    public function __construct(private PortalAccessResponse $responses, private CsrfTokenManagerInterface $csrfTokens)
    {
    }

    /** @return array{'kernel.request': array{0: string, 1: int}} */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        // The router and SessionGuardSubscriber have already resolved the route and session.
        return [KernelEvents::REQUEST => ['authorize', 14]];
    }

    public function authorize(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $actor = RequestActor::user($request);
        if (!$event->isMainRequest() || $actor === null || !$actor->isCustomerSubaccount()) {
            return;
        }

        $permission = CustomerSubaccountPolicy::requiredPermission($request);
        if (trim($request->headers->get('Authorization', '')) !== '' || !$actor->isCustomerAccessEnabled()
            || $permission === null || !CustomerSubaccountPolicy::allows($actor, $permission)
            || (!$request->isMethodSafe() && !CustomerSubaccountPolicy::allowsRequestOrigin($request))) {
            $event->setResponse($this->responses->problem($request, Response::HTTP_FORBIDDEN, 'forbidden'));

            return;
        }

        $csrfId = match ($permission) {
            'hosting.manage' => 'delegated_hosting_action',
            'databases.manage' => 'delegated_database_action',
            'voice.manage' => 'delegated_voice_action',
            default => null,
        };
        if ($csrfId !== null && !$request->isMethodSafe()) {
            $token = $request->headers->get('X-CSRF-Token') ?? $request->request->getString('_token');
            if (!$this->csrfTokens->isTokenValid(new CsrfToken($csrfId, $token))) {
                $event->setResponse($this->responses->problem($request, Response::HTTP_FORBIDDEN, 'form_expired'));

                return;
            }
        }

        if (CustomerSubaccountPolicy::isTenantPermission($permission)) {
            $request->attributes->set(RequestActor::CUSTOMER_TENANT_ACCESS, [$request->attributes->getString('_route'), $request->getMethod()]);
        }
    }
}
