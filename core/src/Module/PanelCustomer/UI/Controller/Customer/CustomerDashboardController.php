<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\UI\Controller\Customer;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Infrastructure\Http\RequestActor;

use App\Module\Core\Application\DiskUsageFormatter;
use App\Module\Core\Application\SiteResolver;
use App\Module\Core\Domain\Entity\ChangelogEntry;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Ticket;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\Webspace;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\TicketStatus;
use App\Module\PanelCustomer\Application\BookedResourceUsageAggregator;
use App\Repository\ChangelogEntryRepository;
use App\Repository\CustomerProfileRepository;
use App\Repository\DatabaseRepositoryInterface;
use App\Repository\InstanceMetricSampleRepository;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\InvoiceRepository;
use App\Repository\ShopRentalRepository;
use App\Repository\TicketRepository;
use App\Repository\WebspaceRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/dashboard')]
final class CustomerDashboardController
{
    public function __construct(
        private readonly InstanceRepositoryInterface $instanceRepository,
        private readonly InstanceMetricSampleRepository $instanceMetricSampleRepository,
        private readonly WebspaceRepository $webspaceRepository,
        private readonly DatabaseRepositoryInterface $databaseRepository,
        private readonly TicketRepository $ticketRepository,
        private readonly InvoiceRepository $invoiceRepository,
        private readonly ShopRentalRepository $rentalRepository,
        private readonly CustomerProfileRepository $profileRepository,
        private readonly ChangelogEntryRepository $changelogRepository,
        private readonly SiteResolver $siteResolver,
        private readonly DiskUsageFormatter $diskUsageFormatter,
        private readonly BookedResourceUsageAggregator $bookedResourceUsageAggregator,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '', name: 'customer_dashboard', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $customer = RequestActor::user($request);
        if ($customer?->isCustomerSubaccount()) {
            return new Response($this->twig->render('customer/dashboard/subaccount.html.twig', [
                'activeNav' => 'dashboard',
                'subaccountName' => $customer->getName() ?? $customer->getEmail(),
            ]), headers: ['Cache-Control' => 'private, no-store']);
        }
        if ($customer === null || !$customer->isCustomer()) {
            throw new \Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException('session', $this->translator->trans('error_unauthorized'));
        }
        $instances = $this->instanceRepository->findByCustomer($customer);
        $webspaces = $this->webspaceRepository->findByCustomer($customer);
        $tickets = $this->ticketRepository->findByCustomer($customer);
        $rentals = $this->rentalRepository->findBy(['customer' => $customer], ['expiresAt' => 'DESC'], 1);
        $invoices = $this->invoiceRepository->findByCustomer($customer);

        $summary = [
            'instances_total' => count($instances),
            'instances_running' => $this->countInstancesByStatus($instances, InstanceStatus::Running),
            'webspaces_total' => count($webspaces),
            'databases_total' => count($this->databaseRepository->findByCustomer($customer)),
            'tickets_total' => count($tickets),
            'tickets_open' => $this->countTicketsByStatus($tickets, TicketStatus::Open),
            'tickets_pending' => $this->countTicketsByStatus($tickets, TicketStatus::Pending),
        ];

        $latestInstanceMetrics = $this->instanceMetricSampleRepository->findLatestByInstances($instances);
        $resourceUsage = $this->calculateResourceUsage($instances, $webspaces, $latestInstanceMetrics);
        $resourceUsage['disk_used_human'] = $resourceUsage['disk_measurement_state'] === 'unknown' ? '—' : $this->diskUsageFormatter->formatBytes($resourceUsage['disk_used_bytes']);
        $resourceUsage['disk_limit_human'] = $resourceUsage['disk_limit_bytes'] > 0
            ? $this->diskUsageFormatter->formatBytes($resourceUsage['disk_limit_bytes'])
            : null;
        $resourceUsage['booked_ram_human'] = is_numeric($resourceUsage['total_booked_ram_bytes'] ?? null)
            ? $this->diskUsageFormatter->formatBytes((int) $resourceUsage['total_booked_ram_bytes'])
            : null;
        $resourceUsage['used_ram_human'] = is_numeric($resourceUsage['total_used_ram_bytes'] ?? null)
            ? $this->diskUsageFormatter->formatBytes((int) $resourceUsage['total_used_ram_bytes'])
            : null;
        $nextPayment = $this->resolveNextPayment($invoices);
        $site = $this->siteResolver->resolve($request);
        $siteId = $site?->getId();
        $panelNews = $siteId !== null
            ? $this->normalizePanelNews($this->changelogRepository->findVisiblePublicBySite(EntityIdentifier::require($siteId), 3))
            : [];

        return new Response($this->twig->render('customer/dashboard/index.html.twig', [
            'activeNav' => 'dashboard',
            'customerName' => $this->resolveCustomerDisplayName($customer),
            'summary' => $summary,
            'instances' => $this->normalizeInstances(array_slice($instances, 0, 4), $latestInstanceMetrics),
            'tickets' => $this->normalizeTickets(array_slice($tickets, 0, 3)),
            'resourceUsage' => $resourceUsage,
            'activePlan' => $this->resolveActivePlan($rentals),
            'nextPayment' => $nextPayment,
            'invoices' => $this->normalizeInvoices(array_slice($invoices, 0, 5)),
            'panelNews' => $panelNews,
        ]));
    }

    /**
     * @param ChangelogEntry[] $entries
     * @return array<array-key, array{title: string, version: string|null, content: string, published_at:
     * \DateTimeImmutable}>
     */
    private function normalizePanelNews(array $entries): array
    {
        return array_map(static fn (ChangelogEntry $entry): array => [
            'title' => $entry->getTitle(),
            'version' => $entry->getVersion(),
            'content' => $entry->getContent(),
            'published_at' => $entry->getPublishedAt(),
        ], $entries);
    }

    /**
     * @param Instance[] $instances
     * @param array<int, array{cpu_percent: ?float, mem_used_bytes: ?int, tasks_current: ?int, collected_at: \DateTimeImmutable, error_code: ?string}> $latestInstanceMetrics
     */
    private function normalizeInstances(array $instances, array $latestInstanceMetrics): array
    {
        return array_map(function (Instance $instance) use ($latestInstanceMetrics): array {
            $instanceId = $instance->getId();
            $metrics = $instanceId === null ? [] : ($latestInstanceMetrics[$instanceId] ?? []);
            $statusLabel = ucwords(str_replace('_', ' ', $instance->getStatus()->value));
            $queryCache = $instance->getQueryStatusCache();
            $latencyMs = isset($queryCache['latency_ms']) && is_numeric($queryCache['latency_ms'])
                ? (int) $queryCache['latency_ms']
                : null;
            $disk = $this->diskUsageFormatter->describeInstance($instance);

            return [
                'id' => $instance->getId(),
                'name' => $instance->getTemplate()->getDisplayName(),
                'game_key' => $instance->getTemplate()->getGameKey(),
                'server_name' => $instance->getServerName(),
                'status' => $instance->getStatus()->value,
                'status_label' => $statusLabel,
                'latency_ms' => $latencyMs,
                'ram_limit' => $instance->getRamLimit(),
                'booked_cpu_cores' => (float) $instance->getCpuLimit(),
                'booked_ram_bytes' => $instance->getRamLimit() * 1024 * 1024,
                ...$disk,
                'disk_usage_percent' => !$disk['disk_is_exclusive'] && $disk['disk_limit_bytes'] > 0 && $disk['disk_measurement_state'] !== 'unknown' ? round($disk['disk_percent'], 1) : null,
                'cpu_percent' => $metrics['cpu_percent'] ?? null,
                'mem_used_bytes' => $metrics['mem_used_bytes'] ?? null,
                'metrics_reason' => $metrics['error_code'] ?? null,
            ];
        }, $instances);
    }

    /**
     * @param Ticket[] $tickets
     */
    private function normalizeTickets(array $tickets): array
    {
        return array_map(static function (Ticket $ticket): array {
            return [
                'id' => $ticket->getId(),
                'subject' => $ticket->getSubject(),
                'status' => $ticket->getStatus()->value,
                'status_label' => $ticket->getStatus()->name,
            ];
        }, $tickets);
    }

    /**
     * @param Instance[] $instances
     */
    private function countInstancesByStatus(array $instances, InstanceStatus $status): int
    {
        return count(array_filter($instances, static fn (Instance $instance): bool => $instance->getStatus() === $status));
    }

    /**
     * @param Ticket[] $tickets
     */
    private function countTicketsByStatus(array $tickets, TicketStatus $status): int
    {
        return count(array_filter($tickets, static fn (Ticket $ticket): bool => $ticket->getStatus() === $status));
    }

    private function resolveCustomerDisplayName(User $customer): string
    {
        $profile = $this->profileRepository->findOneByCustomer($customer);
        if ($profile === null) {
            return $customer->getEmail();
        }

        $name = trim(sprintf('%s %s', $profile->getFirstName(), $profile->getLastName()));
        if ($name !== '') {
            return $name;
        }

        $company = $profile->getCompany();
        if ($company !== null && trim($company) !== '') {
            return $company;
        }

        return $customer->getEmail();
    }

    /**
     * @param Instance[] $instances
     * @param Webspace[] $webspaces
     * @param array<int, array{cpu_percent: ?float, mem_used_bytes: ?int, tasks_current: ?int, collected_at: \DateTimeImmutable, error_code: ?string}> $latestInstanceMetrics
     * @return array{cpu: int|null, ram: int|null, disk: ?float, disk_used_bytes:int, disk_limit_bytes:int,disk_is_exclusive:bool,disk_measurement_state:string,
     * total_booked_cpu_cores:?float, total_used_cpu_cores:?float, total_cpu_percent:?float,
     * total_booked_ram_bytes:?int, total_used_ram_bytes:?int, total_ram_percent:?float}
     */
    private function calculateResourceUsage(array $instances, array $webspaces, array $latestInstanceMetrics): array
    {
        $diskLimitBytes = 0.0;
        $diskUsedBytes = 0.0;
        $diskIsExclusive = false;
        $diskState = 'current';
        $rows = [];

        foreach ($instances as $instance) {
            $diskLimitBytes += (float) $instance->getDiskLimitBytes();
            $disk = $this->diskUsageFormatter->describeInstance($instance);
            $diskUsedBytes += (float) ($disk['disk_used_bytes'] ?? 0);
            $diskIsExclusive = $diskIsExclusive || $disk['disk_is_exclusive'];
            if ($disk['disk_measurement_state'] === 'unknown' || $diskState === 'current') {
                $diskState = $disk['disk_measurement_state'];
            }

            $instanceId = $instance->getId();
            $metrics = $instanceId === null ? null : ($latestInstanceMetrics[$instanceId] ?? null);
            $rows[] = [
                'booked_cpu_cores' => (float) $instance->getCpuLimit(),
                'booked_ram_bytes' => $instance->getRamLimit() * 1024 * 1024,
                'used_cpu_percent' => is_array($metrics) && is_numeric($metrics['cpu_percent'] ?? null) ? (float) $metrics['cpu_percent'] : null,
                'used_ram_bytes' => is_array($metrics) && is_numeric($metrics['mem_used_bytes'] ?? null) ? (int) $metrics['mem_used_bytes'] : null,
            ];
        }

        foreach ($webspaces as $webspace) {
            if ($webspace->getDiskLimitBytes() > 0) {
                $diskLimitBytes += (float) $webspace->getDiskLimitBytes();
                $diskState = 'unknown';
            }
        }

        $totals = $this->bookedResourceUsageAggregator->aggregate($rows);

        return [
            'cpu' => isset($totals['total_cpu_percent']) ? (int) round($totals['total_cpu_percent']) : null,
            'ram' => isset($totals['total_ram_percent']) ? (int) round($totals['total_ram_percent']) : null,
            'disk' => $diskIsExclusive || $diskState === 'unknown' ? null : $this->formatUsagePercent($diskUsedBytes, $diskLimitBytes),
            'disk_is_exclusive' => $diskIsExclusive,
            'disk_measurement_state' => $diskState,
            'disk_used_bytes' => (int) $diskUsedBytes,
            'disk_limit_bytes' => (int) $diskLimitBytes,
            'total_booked_cpu_cores' => $totals['total_booked_cpu_cores'],
            'total_used_cpu_cores' => $totals['total_used_cpu_cores'],
            'total_cpu_percent' => $totals['total_cpu_percent'],
            'total_booked_ram_bytes' => $totals['total_booked_ram_bytes'],
            'total_used_ram_bytes' => $totals['total_used_ram_bytes'],
            'total_ram_percent' => $totals['total_ram_percent'],
        ];
    }


    private function formatUsagePercent(float $used, float $total): float
    {
        if ($total <= 0) {
            return 0.0;
        }

        return round(($used / $total) * 100.0, 1);
    }


    private function resolveActivePlan(array $rentals): ?array
    {
        $rental = $rentals[0] ?? null;
        if (!$rental instanceof \App\Module\Core\Domain\Entity\ShopRental) {
            return null;
        }

        return [
            'name' => $rental->getProduct()->getName(),
            'expires_at' => $rental->getExpiresAt(),
        ];
    }

    private function resolveNextPayment(array $invoices): ?array
    {
        $next = null;
        foreach ($invoices as $invoice) {
            if (!$invoice instanceof \App\Module\Core\Domain\Entity\Invoice) {
                continue;
            }
            if ($invoice->getStatus() === \App\Module\Core\Domain\Enum\InvoiceStatus::Paid) {
                continue;
            }
            if ($next === null || $invoice->getDueDate() < $next->getDueDate()) {
                $next = $invoice;
            }
        }

        if ($next === null) {
            return null;
        }

        return [
            'number' => $next->getNumber(),
            'amount_due' => $next->getAmountDueCents(),
            'currency' => $next->getCurrency(),
            'due_date' => $next->getDueDate(),
            'status' => $next->getStatus()->value,
        ];
    }

    private function normalizeInvoices(array $invoices): array
    {
        return array_map(static function (\App\Module\Core\Domain\Entity\Invoice $invoice): array {
            return [
                'id' => $invoice->getId(),
                'number' => $invoice->getNumber(),
                'status' => $invoice->getStatus()->value,
                'amount_due' => $invoice->getAmountDueCents(),
                'currency' => $invoice->getCurrency(),
                'due_date' => $invoice->getDueDate(),
            ];
        }, $invoices);
    }
}
