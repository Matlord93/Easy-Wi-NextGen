<?php

declare(strict_types=1);

namespace App\Module\Core\Application\Contracts;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\Billing\PaymentRecorder;
use App\Module\Core\Domain\Entity\Invoice;
use App\Module\Core\Domain\Entity\RentalAccount;
use App\Module\Core\Domain\Entity\ShopContract;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\WalletEntry;
use App\Module\Core\Domain\Enum\InvoiceStatus;
use App\Module\Core\Domain\Enum\PaymentStatus;
use App\Module\Core\Domain\ValueObject\MinuteTariff;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class WalletInvoiceSettlement
{
    public function __construct(private EntityManagerInterface $em, private WalletLedger $ledger, private PaymentRecorder $payments)
    {
    }

    /** The caller holds the account write lock and has yet to commit the newly issued invoice. */
    public function applyAvailable(RentalAccount $account, Invoice $invoice, \DateTimeImmutable $now, ?ShopContract $contract = null): void
    {
        if ($invoice->getCustomer()->getId() !== $account->getCustomer()->getId() || $invoice->getCurrency() !== $account->getCurrency()
            || ($contract !== null && $contract->getAccount()->getId() !== $account->getId())) {
            throw new \LogicException('The invoice and wallet must belong to the same customer and currency.');
        }
        if ($invoice->getStatus() !== InvoiceStatus::Open || $invoice->getPaidAmountCents() !== 0) {
            return;
        }

        $cents = min($invoice->getOutstandingCents(), intdiv($account->getAvailableUnits(), MinuteTariff::UNITS_PER_CENT));
        if ($cents <= 0) {
            return;
        }

        $units = MinuteTariff::centsToUnits($cents);
        $reference = 'invoice-payment:'.EntityIdentifier::require($invoice->getId());
        if ($this->ledger->post($account, 'invoice_payment', -$units, $reference, 'Guthabenzahlung für Rechnung '.$invoice->getNumber(), null, $contract, $invoice)) {
            $account->debit($units);
            $this->payments->record($invoice, 'wallet_invoice', $reference, $cents, $invoice->getCurrency(), PaymentStatus::Succeeded, receivedAt: $now);
        }
    }

    /** Lock the account and associated contract before the invoice if the caller has not already locked both. */
    public function lockDebitForRefund(Invoice $invoice, ?ShopContract $lockedContract): ?WalletEntry
    {
        $debit = $this->em->getRepository(WalletEntry::class)->findOneBy([
            'reference' => 'invoice-payment:'.EntityIdentifier::require($invoice->getId()),
            'invoice' => $invoice,
            'kind' => 'invoice_payment',
        ]);
        if ($debit !== null) {
            $contract = $debit->getContract();
            if ($lockedContract !== null) {
                if ($contract !== $lockedContract) {
                    throw new \LogicException('The wallet debit does not match the locked contract.');
                }
            } else {
                $this->em->refresh($debit->getAccount(), LockMode::PESSIMISTIC_WRITE);
                if ($contract !== null) {
                    $this->em->refresh($contract, LockMode::PESSIMISTIC_WRITE);
                }
            }
        }

        return $debit;
    }

    /** Caller holds the contract write lock acquired by lockDebitForRefund(). */
    public function isAppliedPrepayment(WalletEntry $debit, Invoice $invoice): bool
    {
        $contract = $debit->getContract();

        return $contract !== null
            && $contract->getBillingMode() === 'monthly_prepaid'
            && $contract->getStartedAt() !== null
            && ($contract->hasAppliedPrepayment() || $contract->getPrepaymentInvoice()?->getId() !== $invoice->getId());
    }

    /** Caller holds the wallet account and invoice write locks. Returns credited cents. */
    public function refund(WalletEntry $debit, ?User $actor): int
    {
        $invoice = $debit->getInvoice();
        if ($debit->getKind() !== 'invoice_payment' || $debit->getUnits() >= 0 || $invoice === null || $invoice->getStatus() !== InvoiceStatus::Cancelled) {
            throw new \LogicException('A posted wallet debit and cancelled invoice are required.');
        }
        $reference = 'invoice-refund:'.EntityIdentifier::require($invoice->getId());
        $account = $debit->getAccount();
        $units = -$debit->getUnits();
        if (!$this->ledger->post($account, 'invoice_refund', $units, $reference, 'Guthabenrückbuchung für Rechnung '.$invoice->getNumber(), $actor, $debit->getContract(), $invoice)) {
            return 0;
        }

        $cents = intdiv($units, MinuteTariff::UNITS_PER_CENT);
        $account->credit($cents);

        return $cents;
    }
}
