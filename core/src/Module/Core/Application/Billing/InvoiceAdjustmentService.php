<?php

declare(strict_types=1);

namespace App\Module\Core\Application\Billing;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\Contracts\WalletInvoiceSettlement;
use App\Module\Core\Domain\Entity\Invoice;
use App\Module\Core\Domain\Entity\ShopContract;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InvoiceStatus;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class InvoiceAdjustmentService
{
    public function __construct(private EntityManagerInterface $em, private CreditNoteIssuer $credits, private AuditLoggerInterface $audit, private WalletInvoiceSettlement $wallet)
    {
    }

    public function credit(Invoice $invoice, int $amount, string $reason, User $actor): void
    {
        $this->adjust($invoice, $amount, $reason, $actor, false);
    }

    /** Returns credited wallet cents. If a contract is supplied, the caller holds its account and contract write locks. */
    public function cancel(Invoice $invoice, string $reason, ?User $actor, ?ShopContract $lockedContract = null): int
    {
        return $this->adjust($invoice, null, $reason, $actor, true, $lockedContract);
    }

    private function adjust(Invoice $invoice, ?int $amount, string $reason, ?User $actor, bool $cancel, ?ShopContract $lockedContract = null): int
    {
        if (trim($reason) === '' || mb_strlen($reason) > 255) {
            throw new \InvalidArgumentException('billing.invalid_cancellation');
        }
        $result = $this->em->wrapInTransaction(function () use ($invoice, $amount, $reason, $actor, $cancel, $lockedContract): int|\DomainException {
            $debit = $cancel ? $this->wallet->lockDebitForRefund($invoice, $lockedContract) : null;
            $this->em->refresh($invoice, LockMode::PESSIMISTIC_WRITE);
            if ($invoice->getStatus() === InvoiceStatus::Cancelled) {
                return new \DomainException('billing.cancelled_invoice');
            }
            if ($debit !== null && $this->wallet->isAppliedPrepayment($debit, $invoice)) {
                return new \DomainException('billing.prepayment_already_applied');
            }
            $amount = $cancel ? $invoice->getAmountDueCents() : $amount;
            $wasPaid = $invoice->getPaidAt() !== null;
            $creditNoteNumber = null;
            if ($amount !== null && $amount > 0) {
                $creditNote = $this->credits->issue($invoice, 'CN-'.date('Ymd').'-'.bin2hex(random_bytes(6)), $amount, $invoice->getCurrency(), $reason, $actor);
                $creditNoteNumber = $creditNote->getNumber();
            } elseif (!$cancel) {
                throw new \InvalidArgumentException('billing.invalid_credit');
            }
            if ($cancel) {
                $invoice->cancel($reason);
                if (!$wasPaid) {
                    $invoice->clearPaidAt();
                }
                $refundedCents = $debit !== null ? $this->wallet->refund($debit, $actor) : 0;
                $this->audit->log($actor, 'billing.invoice.cancelled', ['invoice_id' => $invoice->getId(), 'reason' => $reason, 'credit_note_number' => $creditNoteNumber, 'wallet_refunded_cents' => $refundedCents]);

                return $refundedCents;
            }

            return 0;
        });
        if ($result instanceof \DomainException) {
            throw $result;
        }

        return $result;
    }
}
