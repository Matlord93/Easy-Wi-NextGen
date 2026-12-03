<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\UI\Controller\Customer;

use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Application\AuditLogBrowser;
use App\Module\Core\Application\AuditLogFilter;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/activity')]
final class CustomerActivityController
{
    public function __construct(
        private readonly AuditLogBrowser $auditLogs,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '', name: 'customer_activity', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $customer = $this->requireCustomer($request);
        $filters = AuditLogFilter::fromRequest($request, $customer);

        return new Response($this->twig->render('customer/activity/index.html.twig', [
            'activeNav' => 'activity',
            'filters' => $filters,
            'query' => $filters->queryParameters(),
        ] + $this->auditLogs->page($filters, 40)), Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
    }

    private function requireCustomer(Request $request): User
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || $actor->getType() !== UserType::Customer) {
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException($this->translator->trans('error_forbidden'));
        }

        return $actor;
    }
}
