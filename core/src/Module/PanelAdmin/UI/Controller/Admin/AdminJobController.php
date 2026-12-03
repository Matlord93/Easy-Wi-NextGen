<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Module\Gameserver\Application\GameserverGameSwitcher;

use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\ScalarValue;

use App\Infrastructure\Http\RequestActor;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\JobPayloadMasker;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Repository\JobRepositoryInterface;
use App\Repository\JobLogRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/admin/jobs')]
final class AdminJobController
{
    public function __construct(
        private readonly JobRepositoryInterface $jobRepository,
        private readonly Environment $twig,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly JobPayloadMasker $jobPayloadMasker,
        private readonly TranslatorInterface $translator,
        private readonly JobLogRepository $jobLogRepository,
    ) {
    }

    #[Route(path: '', name: 'admin_jobs', methods: ['GET'])]
    public function index(Request $request): Response
    {
        if (RequestActor::panelAdmin($request) === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $page = max(1, $request->query->getInt('page', 1));
        $perPage = 25;
        $total = $this->jobRepository->countAll();
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $paginated = $this->jobRepository->findPaginatedLatest($page, $perPage);
        $summary = $this->buildSummary();

        return new Response($this->twig->render('admin/jobs/index.html.twig', [
            'activeNav' => 'jobs',
            'jobs' => $this->normalizeJobs($paginated['jobs']),
            'summary' => $summary,
            'pagination' => $this->buildPagination($page, $perPage, $total),
        ]));
    }

    #[Route(path: '/table', name: 'admin_jobs_table', methods: ['GET'])]
    public function table(Request $request): Response
    {
        if (RequestActor::panelAdmin($request) === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $page = max(1, $request->query->getInt('page', 1));
        $perPage = 25;
        $total = $this->jobRepository->countAll();
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $paginated = $this->jobRepository->findPaginatedLatest($page, $perPage);

        return new Response($this->twig->render('admin/jobs/_table.html.twig', [
            'jobs' => $this->normalizeJobs($paginated['jobs']),
            'pagination' => $this->buildPagination($page, $perPage, $total),
        ]));
    }

    #[Route(path: '/new', name: 'admin_jobs_new', methods: ['GET'])]
    public function createForm(Request $request): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        return new Response($this->twig->render('admin/jobs/create.html.twig', [
            'activeNav' => 'jobs',
            'form' => $this->buildJobFormContext(),
        ]));
    }

    #[Route(path: '', name: 'admin_jobs_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $formData = $this->parseJobPayload($request);
        if ($formData['errors'] !== []) {
            return new Response($this->twig->render('admin/jobs/create.html.twig', [
                'activeNav' => 'jobs',
                'form' => $formData,
            ]), Response::HTTP_BAD_REQUEST);
        }

        $job = new \App\Module\Core\Domain\Entity\Job($formData['type'], $formData['payload']);
        $this->entityManager->persist($job);
        $this->auditLogger->log($actor, 'job.created', [
            'job_id' => $job->getId(),
            'type' => $job->getType(),
        ]);
        $this->entityManager->flush();

        return new RedirectResponse(sprintf('/admin/jobs/%s', $job->getId()));
    }

    #[Route(path: '/{id}', name: 'admin_jobs_show', methods: ['GET'], requirements: ['id' => '[0-9a-f]{32}'])]
    public function show(Request $request, string $id): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $job = $this->jobRepository->find($id);
        if ($job === null) {
            return new Response('Job not found.', Response::HTTP_NOT_FOUND);
        }

        $result = $job->getResult();

        return new Response($this->twig->render('admin/jobs/show.html.twig', [
            'job' => $this->normalizeJob($job),
            'result' => $result ? $this->normalizeResult($result) : null,
            'logLines' => $this->extractLogLines($job),
            'canRetry' => $this->canRetry($job),
        ]));
    }

    #[Route(path: '/{id}/log', name: 'admin_jobs_log', methods: ['GET'], requirements: ['id' => '[0-9a-f]{32}'])]
    public function log(Request $request, string $id): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $job = $this->jobRepository->find($id);
        if ($job === null) {
            return new Response('Job not found.', Response::HTTP_NOT_FOUND);
        }

        return new Response($this->twig->render('admin/jobs/_log_tail.html.twig', [
            'logLines' => $this->extractLogLines($job),
        ]));
    }

    #[Route(path: '/{id}/retry', name: 'admin_jobs_retry', methods: ['POST'], requirements: ['id' => '[0-9a-f]{32}'])]
    public function retry(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $job = $this->jobRepository->find($id);
        if ($job === null) {
            return new Response('Job not found.', Response::HTTP_NOT_FOUND);
        }

        if (!$this->canRetry($job)) {
            return new Response('Job cannot be retried.', Response::HTTP_CONFLICT);
        }

        $retryJob = new \App\Module\Core\Domain\Entity\Job($job->getType(), $job->getPayload());

        $this->entityManager->persist($retryJob);
        $this->auditLogger->log($actor, 'job.retry', [
            'job_id' => $job->getId(),
            'retry_job_id' => $retryJob->getId(),
            'type' => $job->getType(),
        ]);
        $this->entityManager->flush();

        return new RedirectResponse(sprintf('/admin/jobs/%s', $retryJob->getId()));
    }

    private function isAdmin(Request $request): bool
    {
        $actor = RequestActor::user($request);
        return $actor instanceof User && $actor->isAdmin();
    }

    /** @return array{total: int, running: int, queued: int, failed: int} */
    private function buildSummary(): array
    {
        return [
            'total' => $this->jobRepository->countAll(),
            'running' => $this->jobRepository->countByStatus(JobStatus::Running),
            'queued' => $this->jobRepository->countByStatus(JobStatus::Queued),
            'failed' => $this->jobRepository->countByStatus(JobStatus::Failed),
        ];
    }

    /** @param Job[] $jobs */
    private function normalizeJobs(array $jobs): array
    {
        return array_map(static function (Job $job): array {
            return [
                'id' => $job->getId(),
                'type' => $job->getType(),
                'status' => $job->getStatus()->value,
                'createdAt' => $job->getCreatedAt(),
                'lockedBy' => $job->getLockedBy(),
                'lockedAt' => $job->getLockedAt(),
            ];
        }, $jobs);
    }

    private function normalizeJob(\App\Module\Core\Domain\Entity\Job $job): array
    {
        return [
            'id' => $job->getId(),
            'type' => $job->getType(),
            'status' => $job->getStatus()->value,
            'payload' => JsonArray::orEmpty($this->jobPayloadMasker->maskValue($job->getPayload())),
            'createdAt' => $job->getCreatedAt(),
            'updatedAt' => $job->getUpdatedAt(),
            'lockedBy' => $job->getLockedBy(),
            'lockedAt' => $job->getLockedAt(),
            'lockExpiresAt' => $job->getLockExpiresAt(),
        ];
    }

    private function normalizeResult(\App\Module\Core\Domain\Entity\JobResult $result): array
    {
        return [
            'status' => $result->getStatus()->value,
            'completedAt' => $result->getCompletedAt(),
            'output' => $this->jobPayloadMasker->maskValue($result->getOutput()),
        ];
    }

    /** @return list<string> */
    private function extractLogLines(\App\Module\Core\Domain\Entity\Job $job): array
    {
        $progress = [];
        $savedMessages = [];
        foreach ($this->jobLogRepository->findLatestByJob($job) as $log) {
            $message = $this->jobPayloadMasker->maskText($log->getMessage());
            $savedMessages[trim($message)] = true;
            $progress[] = sprintf('[%s] %s', $log->getCreatedAt()->format('H:i:s'), $message);
        }
        $result = $job->getResult();
        if ($result === null) {
            return $progress;
        }

        $output = JsonArray::orEmpty($this->jobPayloadMasker->maskValue($result->getOutput()));
        $lines = [];
        $log = $this->optionalString($output['log'] ?? null);
        $logs = JsonArray::fromValue($output['logs'] ?? null);

        if ($log !== null) {
            $lines = $this->splitLogLines($log);
        } elseif ($logs !== null) {
            $lines = array_values(array_map(static fn (mixed $line): string => ScalarValue::text($line), $logs));
        } elseif (isset($output['stdout']) || isset($output['stderr'])) {
            foreach (['stdout' => 'STDOUT', 'stderr' => 'STDERR'] as $key => $label) {
                $section = $this->optionalString($output[$key] ?? null);
                if ($section !== null && $section !== '') {
                    $sectionLines = $this->splitLogLines($section);
                    $lines[] = sprintf('--- %s ---', $label);
                    $lines = array_merge($lines, $sectionLines);
                }
            }
        } else {
            $encoded = json_encode($output, JSON_PRETTY_PRINT);
            $lines = $this->splitLogLines($encoded === false ? '' : $encoded);
        }

        $lines = array_values(array_filter(array_map('trim', $lines), static fn (string $line): bool => $line !== '' && !isset($savedMessages[$line])));

        return array_slice([...$progress, ...$lines], -200);
    }

    /** @return list<string> */
    private function splitLogLines(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text);

        return $lines === false ? [] : $lines;
    }

    private function optionalString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @return array{page: int, perPage: int, total: int, totalPages: int, hasPrevious: bool, hasNext: bool,
     * previousPage: int, nextPage: int}
     */
    private function buildPagination(int $page, int $perPage, int $total): array
    {
        $totalPages = max(1, (int) ceil($total / $perPage));

        return [
            'page' => $page,
            'perPage' => $perPage,
            'total' => $total,
            'totalPages' => $totalPages,
            'hasPrevious' => $page > 1,
            'hasNext' => $page < $totalPages,
            'previousPage' => max(1, $page - 1),
            'nextPage' => min($totalPages, $page + 1),
        ];
    }

    private function buildJobFormContext(array $errors = [], ?string $type = null, ?string $payload = null): array
    {
        return [
            'errors' => $errors,
            'type' => $type ?? '',
            'payload' => $payload ?? '',
            'payload_raw' => $payload ?? '',
        ];
    }

    /** @return array{errors: list<string>, type: string, payload: array<array-key, mixed>, payload_raw: string} */
    private function parseJobPayload(Request $request): array
    {
        $errors = [];
        $type = trim((string) $request->request->get('type', ''));
        $payloadRaw = trim((string) $request->request->get('payload', ''));

        if ($type === '') {
            $errors[] = 'Job type is required.';
        } elseif ($type === GameserverGameSwitcher::JOB_TYPE) {
            $errors[] = $this->translator->trans('customer_game_switch_dedicated_workflow', [], 'portal');
        }

        $payload = [];
        if ($payloadRaw !== '') {
            $payload = JsonArray::decode($payloadRaw);
            if (!is_array($payload)) {
                $errors[] = 'Payload must be valid JSON.';
                $payload = [];
            }
        }

        return [
            'errors' => $errors,
            'type' => $type,
            'payload' => $payload,
            'payload_raw' => $payloadRaw,
        ];
    }

    private function canRetry(Job $job): bool
    {
        return $job->getType() !== GameserverGameSwitcher::JOB_TYPE
            && in_array($job->getStatus(), [JobStatus::Failed, JobStatus::Cancelled, JobStatus::Succeeded], true);
    }
}
