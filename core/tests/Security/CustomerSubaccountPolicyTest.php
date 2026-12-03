<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Application\TraceContext;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Security\CustomerSubaccountPolicy;
use App\Security\CustomerSubaccountAccessSubscriber;
use App\Security\PortalAccessResponse;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class CustomerSubaccountPolicyTest extends TestCase
{
    #[TestWith(['customer_instance_detail', 'GET', 'overview', 'gameservers.view'])]
    #[TestWith(['customer_instance_detail', 'GET', 'setup', 'gameservers.configuration'])]
    #[TestWith(['customer_instance_detail', 'GET', 'backups', 'gameservers.backups'])]
    #[TestWith(['customer_instance_detail', 'GET', 'reinstall', null])]
    #[TestWith(['customer_instance_detail', 'GET', 'tasks', null])]
    #[TestWith(['customer_instances', 'POST', '', null])]
    #[TestWith(['customer_game_configuration', 'HEAD', '', null])]
    #[TestWith(['customer_instance_power_api', 'POST', '', 'gameservers.power'])]
    #[TestWith(['integration_gameserver_power_api_v1', 'POST', '', null])]
    #[TestWith(['instances_access_reveal', 'POST', '', null])]
    #[TestWith(['customer_kvm_root_password_reveal', 'POST', '', null])]
    #[TestWith(['customer_proxmox_reinstall', 'POST', '', null])]
    #[TestWith(['customer_tickets', 'GET', '', 'tickets.create'])]
    #[TestWith(['customer_subaccounts', 'GET', '', null])]
    #[TestWith(['customer_invoices', 'GET', '', null])]
    public function testRoutePermissionChecksMethodAndTab(string $route, string $method, string $tab, ?string $permission): void
    {
        $request = Request::create('/'.($tab !== '' ? '?tab='.$tab : ''), $method);
        $request->attributes->set('_route', $route);

        self::assertSame($permission, CustomerSubaccountPolicy::requiredPermission($request));
    }

    public function testOwningTenantRequiresAnAuthorizedServiceRoute(): void
    {
        $owner = new User('owner@example.test', UserType::Customer);
        $delegate = User::createCustomerSubaccount('delegate@example.test', $owner);
        $delegate->setCustomerSubaccountPermissions(['gameservers.power']);
        $request = Request::create('/instances');
        $request->attributes->set('current_user', $delegate);
        $request->attributes->set('_route', 'customer_instances');

        self::assertSame($delegate, RequestActor::user($request));
        self::assertNull(RequestActor::customerTenant($request));
        self::assertTrue(CustomerSubaccountPolicy::allows($delegate, 'gameservers.view'));
        self::assertTrue(CustomerSubaccountPolicy::allows($delegate, 'gameservers.power'));
        self::assertFalse(CustomerSubaccountPolicy::allows($delegate, 'gameservers.files'));
        self::assertFalse(CustomerSubaccountPolicy::isTenantPermission('tickets.create'));

        $request->attributes->set(RequestActor::CUSTOMER_TENANT_ACCESS, ['customer_instances', 'GET']);
        self::assertSame($delegate, RequestActor::user($request));
        self::assertSame($owner, RequestActor::customerTenant($request));

        $request->attributes->set('_route', 'customer_invoices');
        self::assertNull(RequestActor::customerTenant($request));
    }

    #[TestWith(['same-site', 'https://other.example.test', false])]
    #[TestWith(['same-site', null, false])]
    #[TestWith(['cross-site', null, false])]
    #[TestWith([null, 'https://other.example.test', false])]
    #[TestWith([null, 'null', false])]
    #[TestWith(['same-origin', 'https://panel.example.test', true])]
    #[TestWith([null, 'https://panel.example.test', true])]
    #[TestWith([null, null, true])]
    public function testDelegatedActionsRejectForeignBrowserOrigins(?string $fetchSite, ?string $origin, bool $allowed): void
    {
        $request = Request::create('https://panel.example.test/instances/12/power', 'POST');
        if ($fetchSite !== null) {
            $request->headers->set('Sec-Fetch-Site', $fetchSite);
        }
        if ($origin !== null) {
            $request->headers->set('Origin', $origin);
        }

        self::assertSame($allowed, CustomerSubaccountPolicy::allowsRequestOrigin($request));
    }

    public function testSiblingSubdomainCannotSubmitDelegatedPowerAction(): void
    {
        $owner = new User('owner@example.test', UserType::Customer);
        $owner->setCustomerAccessEnabled(true);
        $delegate = User::createCustomerSubaccount('delegate@example.test', $owner);
        $delegate->setCustomerSubaccountEnabled(true);
        $delegate->setCustomerSubaccountPermissions(['gameservers.power']);
        $subscriber = new CustomerSubaccountAccessSubscriber(
            new PortalAccessResponse($this->createStub(TranslatorInterface::class), new Environment(new ArrayLoader()), new TraceContext()),
            $this->createStub(CsrfTokenManagerInterface::class),
        );
        $request = Request::create('https://panel.example.test/api/instances/12/power', 'POST');
        $request->attributes->set('_route', 'customer_instance_power_api');
        $request->attributes->set('current_user', $delegate);
        $request->headers->set('Sec-Fetch-Site', 'same-site');
        $request->headers->set('Origin', 'https://other.example.test');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $subscriber->authorize($event);

        self::assertSame(403, $event->getResponse()?->getStatusCode());
        self::assertNull(RequestActor::customerTenant($request));

        $request->headers->set('Sec-Fetch-Site', 'same-origin');
        $request->headers->set('Origin', 'https://panel.example.test');
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $subscriber->authorize($event);

        self::assertFalse($event->hasResponse());
        self::assertSame($owner, RequestActor::customerTenant($request));
    }
}
