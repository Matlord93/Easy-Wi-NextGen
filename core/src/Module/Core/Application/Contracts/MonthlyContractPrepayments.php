<?php

declare(strict_types=1);

namespace App\Module\Core\Application\Contracts;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\Billing\InvoiceAdjustmentService;
use App\Module\Core\Domain\Entity\Invoice;
use App\Module\Core\Domain\Entity\PaymentCheckout;
use App\Module\Core\Domain\Entity\ShopContract;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InvoiceStatus;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

final readonly class MonthlyContractPrepayments
{
    public function __construct(
        private EntityManagerInterface $em,
        private ContractInvoices $invoices,
        private InvoiceAdjustmentService $adjustments,
        private RentalNotices $notices,
        private AuditLoggerInterface $audit,
        #[Autowire(lazy: true)] private GameserverContractProvider $gameservers,
    ) {
    }

    public function issueInitial(ShopContract $contract, \DateTimeImmutable $now, Request $request): void
    {
        $invoice = $this->invoices->issuePrepayment($contract, $contract->getMonthlyCents(), $now, $request);
        if ($invoice->getAmountTotalCents() === 0) {
            $this->notices->contract($contract, 'ordered', 'Gutschein für deinen Gameserver eingelöst', 'Dein Gutschein deckt die ersten 30 Tage. Die Installation startet automatisch.');
        } elseif ($invoice->isPaidInFull()) {
            $this->notices->contract($contract, 'ordered', 'Vorkasserechnung mit Guthaben bezahlt', 'Dein Guthaben hat die Rechnung für die ersten 30 Tage ausgeglichen. Die Installation startet automatisch.');
        } else {
            $this->notices->contract($contract, 'ordered', 'Vorkasserechnung für deinen Gameserver', 'Deine Rechnung für die ersten 30 Tage ist verfügbar. Die Installation startet, sobald der offene Betrag bezahlt ist.');
        }
    }

    public function mayProvision(ShopContract $contract, \DateTimeImmutable $now): bool
    {
        $invoice = $this->lockInvoice($contract);
        if ($invoice !== null && $invoice->isPaidInFull()) {
            return true;
        }

        if ($invoice === null || $invoice->getStatus() === InvoiceStatus::Cancelled) {
            $contract->end($now, 'PREPAYMENT_CANCELLED');
            $this->notices->contract($contract, 'prepayment-ended', 'Vorkassebestellung beendet', 'Für die Bestellung liegt keine gültige bezahlte Vorkasserechnung vor.');

            return false;
        }
        if ($invoice->getDueDate() <= $now && !$this->isSettling($invoice, $now)) {
            $this->voidInvoice($contract, $invoice, 'Die Vorkassebestellung wurde nach Ablauf der Zahlungsfrist beendet.', null);
            $contract->end($now, 'PREPAYMENT_EXPIRED');
            $this->notices->contract($contract, 'prepayment-ended', 'Vorkassebestellung beendet', 'Die Zahlungsfrist der Vorkassebestellung ist abgelaufen. Die Bereitstellung wird nicht gestartet.');
        }

        return false;
    }

    public function startPaidTerm(ShopContract $contract, \DateTimeImmutable $providedAt, \DateTimeImmutable $now): bool
    {
        $invoice = $this->lockInvoice($contract);
        if ($invoice === null || !$invoice->isPaidInFull()) {
            $contract->end($now, 'PREPAYMENT_REVERSED');

            return false;
        }
        $contract->activate($providedAt);
        $contract->applyPrepayment($providedAt);

        return true;
    }

    public function updatePaidTerm(ShopContract $contract, \DateTimeImmutable $now, Request $request): void
    {
        $end = $contract->getTermEndsAt();
        if ($end === null) {
            return;
        }

        if ($end <= $now) {
            $nextInvoice = $contract->hasAppliedPrepayment() ? null : $this->lockInvoice($contract);
            if ($nextInvoice !== null && $nextInvoice->isPaidInFull()) {
                if ($contract->isPrepaymentOnHold()) {
                    if (!$this->gameservers->suspendForPrepayment($contract, $now)) {
                        return;
                    }
                    $this->gameservers->resumeAfterPrepayment($contract);
                    $contract->applyPrepayment($now);
                    $this->notices->contract($contract, 'renewal-activated-'.($nextInvoice->getId() ?? 0), 'Zahlung bestätigt', 'Dein Gameserver kann wieder gestartet werden. Der neue bezahlte Zeitraum hat begonnen.');
                } else {
                    $contract->applyPrepayment($end);
                }
                $end = $contract->getTermEndsAt() ?? $end;
            } elseif ($nextInvoice !== null && $this->isSettling($nextInvoice, $now)) {
                if (!$contract->isPrepaymentOnHold()) {
                    $contract->holdForPrepayment();
                    $this->notices->contract($contract, 'renewal-hold-'.($nextInvoice->getId() ?? 0), 'Zahlung der Folgeperiode wird abgeglichen', 'Dein aktueller 30-Tage-Zeitraum ist abgelaufen. Der Gameserver wird bis zum bestätigten Zahlungseingang angehalten.');
                }
                $this->gameservers->suspendForPrepayment($contract, $now);

                return;
            }

            if ($end <= $now) {
                if ($nextInvoice !== null && !$nextInvoice->isPaidInFull()) {
                    $this->voidInvoice($contract, $nextInvoice, 'Der aktuelle 30-Tage-Zeitraum des Gameservers ist abgelaufen.', null);
                }
                $contract->end($end, $contract->getCancelledAt() === null ? 'PREPAID_TERM_ENDED' : 'CUSTOMER_CANCELLATION');
                $this->notices->contract($contract, 'prepaid-term-ended', '30-Tage-Zeitraum abgelaufen', 'Dein Gameserver wird gestoppt. Deine Aufbewahrungsfrist steht im Vertrag.');

                return;
            }
        }

        if ($contract->getCancelledAt() === null && $contract->hasAppliedPrepayment() && $end <= $now->modify('+7 days')) {
            $cents = (int) ($contract->getConfiguration()['base_monthly_cents'] ?? $contract->getMonthlyCents());
            $invoice = $this->invoices->issuePrepayment($contract, $cents, $now, $request, $end);
            $message = $invoice->isPaidInFull()
                ? 'Dein Guthaben hat die Rechnung für die nächsten 30 Tage ausgeglichen. Der Gameserver bleibt für den neuen Zeitraum verfügbar.'
                : 'Bezahle den offenen Betrag der Folgeperiode vor Ablauf der aktuellen Laufzeit, um den Gameserver weiter zu nutzen.';
            $this->notices->contract($contract, 'renewal-'.($invoice->getId() ?? 0), 'Neue Vorkasserechnung für deinen Gameserver', $message);
        }
    }

    /** Return true when a covered term remains to be honored. */
    public function cancel(ShopContract $contract, User $actor, \DateTimeImmutable $now): bool
    {
        $invoice = $this->lockInvoice($contract);
        $unstartedFreeOrder = $invoice?->getAmountTotalCents() === 0 && $contract->getJobId() === null;
        if ($contract->getStartedAt() === null && ($invoice === null || !$invoice->isPaidInFull() || $unstartedFreeOrder)) {
            if ($invoice !== null && $this->hasRecentCheckout($invoice, $now)) {
                throw new \DomainException('Eine Zahlung wird gerade verarbeitet. Bitte versuche die Stornierung nach dem Zahlungsabgleich erneut.');
            }
            if ($invoice !== null) {
                $this->voidInvoice($contract, $invoice, 'Die Vorkassebestellung wurde storniert.', $actor);
            }

            return false;
        }

        $contract->requestCancellation($now);
        if ($invoice !== null && !$contract->hasAppliedPrepayment() && !$invoice->isPaidInFull() && !$this->hasRecentCheckout($invoice, $now)) {
            $this->voidInvoice($contract, $invoice, 'Die offene Folgeperiode wurde nach Kündigung storniert.', $actor);
        }
        $this->notices->contract($contract, 'cancelled', 'Vorkassevertrag gekündigt', 'Dein Gameserver bleibt für den gedeckten Zeitraum verfügbar. Es wird keine neue Vorkasserechnung erstellt.');
        $this->audit->log($actor, 'rental.prepayment.cancelled_at_term', ['contract_id' => $contract->getId()]);

        return true;
    }

    private function lockInvoice(ShopContract $contract): ?Invoice
    {
        $invoice = $contract->getPrepaymentInvoice();
        if ($invoice !== null) {
            $this->em->refresh($invoice, LockMode::PESSIMISTIC_WRITE);
        }

        return $invoice;
    }

    private function isSettling(Invoice $invoice, \DateTimeImmutable $now): bool
    {
        return in_array($invoice->getStatus(), [InvoiceStatus::Open, InvoiceStatus::PastDue], true)
            && $now < $invoice->getDueDate()->modify('+14 days')
            && $this->hasRecentCheckout($invoice, $now);
    }

    private function hasRecentCheckout(Invoice $invoice, \DateTimeImmutable $now): bool
    {
        return (int) $this->em->getRepository(PaymentCheckout::class)->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->where('c.invoice = :invoice AND c.completed = false AND c.createdAt >= :recent')
            ->setParameter('invoice', $invoice->getId(), Types::INTEGER)
            ->setParameter('recent', $now->modify('-14 days'), Types::DATETIME_IMMUTABLE)
            ->getQuery()->getSingleScalarResult() > 0;
    }

    private function voidInvoice(ShopContract $contract, Invoice $invoice, string $reason, ?User $actor): void
    {
        if ($invoice->getStatus() === InvoiceStatus::Cancelled) {
            return;
        }
        $received = $invoice->getPaidAmountCents();
        $refunded = $this->adjustments->cancel($invoice, $reason, $actor, $contract);
        if ($received > $refunded) {
            $this->audit->log($actor, 'rental.prepayment.settlement_review', [
                'invoice_id' => $invoice->getId(),
                'received_cents' => $received - $refunded,
            ]);
        }
    }
}
