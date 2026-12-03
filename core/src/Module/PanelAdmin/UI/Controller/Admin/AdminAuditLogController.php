<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Application\AuditLogBrowser;
use App\Module\Core\Application\AuditLogCsvExporter;
use App\Module\Core\Application\AuditLogFilter;
use App\Module\Core\Domain\Entity\User;
use App\Repository\AuditLogRepositoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/admin/audit-logs')]
final class AdminAuditLogController
{
    public function __construct(
        private readonly AuditLogRepositoryInterface $auditLogRepository,
        private readonly AuditLogBrowser $auditLogs,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
        private readonly AuditLogCsvExporter $csvExporter,
    ) {
    }

    #[Route(path: '', name: 'admin_audit_logs', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $admin = RequestActor::panelAdmin($request);
        if ($admin === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $filters = AuditLogFilter::fromRequest($request);
        $page = $this->auditLogs->page($filters, 50, includePayload: $admin->isAdmin());

        return new Response($this->twig->render('admin/audit-logs/index.html.twig', [
            'activeNav' => 'audit-logs',
            'summary' => [
                'total' => $this->auditLogRepository->count([]),
                'latest' => $page['entries'][0]['createdAt'] ?? null,
                'showing' => count($page['entries']),
            ],
            'filters' => $filters,
            'query' => $filters->queryParameters(),
            'showPayload' => $admin->isAdmin(),
        ] + $page), Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
    }

    #[Route(path: '/table', name: 'admin_audit_logs_table', methods: ['GET'])]
    public function table(Request $request): Response
    {
        $admin = RequestActor::panelAdmin($request);
        if ($admin === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $filters = AuditLogFilter::fromRequest($request);

        return new Response($this->twig->render('admin/audit-logs/_table.html.twig', [
            'filters' => $filters,
            'query' => $filters->queryParameters(),
            'showPayload' => $admin->isAdmin(),
        ] + $this->auditLogs->page($filters, 50, includePayload: $admin->isAdmin())), Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
    }

    #[Route(path: '/export.csv', name: 'admin_audit_logs_export', methods: ['GET'])]
    public function export(Request $request): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        $filters = AuditLogFilter::fromRequest($request, paginate: false);
        $rows = $this->auditLogRepository->searchSummaries($filters, 10000);
        return new Response($this->csvExporter->export($rows), Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="audit-logs-'.gmdate('Y-m-d').'.csv"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function isAdmin(Request $request): bool
    {
        $actor = RequestActor::user($request);
        return $actor instanceof User && $actor->isAdmin();
    }
}
