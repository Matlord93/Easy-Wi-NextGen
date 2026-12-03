<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Http\ApiReadPage;
use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Domain\Entity\Job;
use App\Repository\JobRepositoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/admin/jobs')]
final readonly class AdminJobReadApiController
{
    private const array NO_STORE = ['Cache-Control' => 'private, no-store'];

    public function __construct(private JobRepositoryInterface $jobs)
    {
    }

    #[Route('', name: 'admin_jobs_api_v1', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        $page = ApiReadPage::fromRequest($request);
        $jobs = $this->jobs->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC'], $page->limit + 1, $page->offset);

        return new JsonResponse([
            'jobs' => array_map(self::normalize(...), array_slice($jobs, 0, $page->limit)),
            'next_offset' => $page->nextOffset(count($jobs)),
        ], headers: self::NO_STORE);
    }

    #[Route('/{jobId<[a-f0-9]{32}>}', name: 'admin_job_api_v1', methods: ['GET'])]
    public function show(Request $request, string $jobId): JsonResponse
    {
        $this->requireAdmin($request);
        $job = $this->jobs->find($jobId);
        if ($job === null) {
            throw new NotFoundHttpException();
        }

        return new JsonResponse(['job' => self::normalize($job)], headers: self::NO_STORE);
    }

    private function requireAdmin(Request $request): void
    {
        if (RequestActor::user($request)?->isAdmin() !== true) {
            throw new AccessDeniedHttpException();
        }
    }

    /** @return array{id: string, type: string, status: string, terminal: bool, progress: ?int, created_at: string, updated_at: string} */
    private static function normalize(Job $job): array
    {
        $status = $job->getStatus();

        return [
            'id' => $job->getId(),
            'type' => $job->getType(),
            'status' => $status->value,
            'terminal' => $status->isTerminal(),
            'progress' => $job->getProgress(),
            'created_at' => $job->getCreatedAt()->format(DATE_ATOM),
            'updated_at' => $job->getUpdatedAt()->format(DATE_ATOM),
        ];
    }
}
