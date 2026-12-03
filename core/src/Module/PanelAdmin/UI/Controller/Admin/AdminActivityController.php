<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Application\AuditLogBrowser;
use App\Module\Core\Application\AuditLogFilter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/admin/activity')]
final class AdminActivityController
{
    public function __construct(
        private readonly AuditLogBrowser $auditLogs,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '', name: 'admin_activity', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $admin = RequestActor::panelAdmin($request);
        if ($admin === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $filters = AuditLogFilter::fromRequest($request);

        return new Response($this->twig->render('admin/activity/index.html.twig', [
            'activeNav' => 'activity',
            'filters' => $filters,
            'query' => $filters->queryParameters(),
        ] + $this->auditLogs->page($filters, 40, includePayload: $admin->isAdmin())), Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
    }
}
