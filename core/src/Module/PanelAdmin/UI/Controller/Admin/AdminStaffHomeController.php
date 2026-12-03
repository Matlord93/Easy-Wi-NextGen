<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Domain\Enum\UserType;
use App\Security\AdminGroupPolicy;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

final readonly class AdminStaffHomeController
{
    public function __construct(private Environment $twig)
    {
    }

    #[Route('/admin/staff', name: AdminGroupPolicy::HOME_ROUTE, methods: ['GET'])]
    public function index(Request $request): Response
    {
        if (RequestActor::panelAdmin($request)?->getType() !== UserType::AdminStaff) {
            throw new AccessDeniedHttpException();
        }

        return new Response($this->twig->render('admin/staff/index.html.twig', ['activeNav' => 'staff-home']));
    }
}
