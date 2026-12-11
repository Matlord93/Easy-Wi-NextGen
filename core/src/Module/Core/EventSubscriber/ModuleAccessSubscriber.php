<?php

declare(strict_types=1);

namespace App\Module\Core\EventSubscriber;

use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Application\ModuleRegistry;
use App\Module\Core\Attribute\RequiresModule;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Setup\Application\InstallerService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

final class ModuleAccessSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly ModuleRegistry $moduleRegistry,
        private readonly InstallerService $installer,
    )
    {
    }

    /** @return array{'kernel.controller': string} */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => 'onController',
        ];
    }

    public function onController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $controller = $event->getController();
        $controllerObject = is_array($controller) ? $controller[0] : $controller;
        if (!is_object($controllerObject)) {
            return;
        }

        $route = $event->getRequest()->attributes->getString('_route');
        if ($route === 'public_cms_home' && !$this->installer->isLocked()) {
            // The homepage redirects to the wizard while its module tables may not exist yet.
            return;
        }

        if (str_starts_with($controllerObject::class, 'App\\Module\\Cms\\UI\\Controller\\Public\\')
            && !str_starts_with($route, 'public_cookie_consent_')
            && !$this->moduleRegistry->isEnabled('cms')) {
            if ($route === 'public_cms_home') {
                $actor = RequestActor::user($event->getRequest());
                $target = $actor === null ? '/login' : match ($actor->getType()) {
                    UserType::Admin, UserType::Superadmin => '/admin',
                    UserType::AdminStaff => '/admin/staff',
                    UserType::Reseller => '/reseller',
                    UserType::ShopStaff => '/staff/shop',
                    UserType::CustomerSubaccount => '/customer',
                    UserType::Customer => $actor->isCustomerAccessEnabled() ? '/customer' : '/marketplace',
                };
                $event->setController(static fn (): RedirectResponse => new RedirectResponse($target));

                return;
            }
            throw new NotFoundHttpException('The integrated CMS is disabled.');
        }

        $attributes = (new \ReflectionClass($controllerObject))->getAttributes(RequiresModule::class);
        foreach ($attributes as $attribute) {
            $instance = $attribute->newInstance();
            if (!$this->moduleRegistry->isEnabled($instance->moduleKey)) {
                throw new NotFoundHttpException('This module is not enabled.');
            }
        }
    }
}
