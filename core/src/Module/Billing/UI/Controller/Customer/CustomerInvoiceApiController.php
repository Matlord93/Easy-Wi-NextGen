<?php

declare(strict_types=1);

namespace App\Module\Billing\UI\Controller\Customer;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Infrastructure\Http\ApiReadPage;
use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Attribute\RequiresModule;
use App\Module\Core\Domain\Entity\Invoice;
use App\Module\Core\Domain\Entity\User;
use App\Repository\InvoiceRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresModule('billing')]
#[Route('/api/v1/customer/invoices')]
final readonly class CustomerInvoiceApiController
{
    private const array NO_STORE = ['Cache-Control' => 'private, no-store'];

    public function __construct(private InvoiceRepository $invoices)
    {
    }

    #[Route('', name: 'customer_invoices_api_v1', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $page = ApiReadPage::fromRequest($request);
        $invoices = $this->invoices->findBy(
            ['customer' => $customer],
            ['id' => 'DESC'],
            $page->limit + 1,
            $page->offset,
        );

        return new JsonResponse([
            'invoices' => array_map(self::normalize(...), array_slice($invoices, 0, $page->limit)),
            'next_offset' => $page->nextOffset(count($invoices)),
        ], headers: self::NO_STORE);
    }

    #[Route('/{id<[1-9]\d{0,9}>}', name: 'customer_invoice_api_v1', methods: ['GET'])]
    public function show(Request $request, int $id): JsonResponse
    {
        $customer = $this->customer($request);
        $invoice = $this->invoices->findOneBy(['id' => $id, 'customer' => $customer]);
        if ($invoice === null) {
            throw new NotFoundHttpException();
        }

        return new JsonResponse(['invoice' => self::normalize($invoice)], headers: self::NO_STORE);
    }

    private function customer(Request $request): User
    {
        $actor = RequestActor::user($request);
        if ($actor === null || !$actor->isCustomer() || !$actor->isCustomerAccessEnabled()) {
            throw new AccessDeniedHttpException();
        }

        return $actor;
    }

    /**
     * @return array{id: int, number: string, status: string, currency: string, amount_total_cents: int,
     *     amount_adjusted_cents: int, due_date: string, paid_at: ?string, created_at: string, cancelled_at: ?string}
     */
    private static function normalize(Invoice $invoice): array
    {
        return [
            'id' => EntityIdentifier::require($invoice->getId()),
            'number' => $invoice->getNumber(),
            'status' => $invoice->getStatus()->value,
            'currency' => $invoice->getCurrency(),
            'amount_total_cents' => $invoice->getAmountTotalCents(),
            'amount_adjusted_cents' => $invoice->getAmountDueCents(),
            'due_date' => $invoice->getDueDate()->format(DATE_ATOM),
            'paid_at' => $invoice->getPaidAt()?->format(DATE_ATOM),
            'created_at' => $invoice->getCreatedAt()->format(DATE_ATOM),
            'cancelled_at' => $invoice->getCancelledAt()?->format(DATE_ATOM),
        ];
    }
}
