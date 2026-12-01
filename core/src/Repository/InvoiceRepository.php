<?php

declare(strict_types=1);

namespace App\Repository;

use App\Module\Core\Domain\Entity\Invoice;
use App\Module\Core\Domain\Entity\ShopContract;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InvoiceStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Invoice>
 */
final class InvoiceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Invoice::class);
    }

    /**
     * @return Invoice[]
     */
    public function findRecent(int $limit = 10): array
    {
        return EntityQueryResult::all($this->createQueryBuilder('invoice')
            ->orderBy('invoice.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery(), \App\Module\Core\Domain\Entity\Invoice::class);
    }

    public function countByStatus(InvoiceStatus $status): int
    {
        return (int) $this->createQueryBuilder('invoice')
            ->select('COUNT(invoice.id)')
            ->andWhere('invoice.status = :status')
            ->setParameter('status', $status->value)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return array{invoice:Invoice,rental_prepayment:bool}|null */
    public function findForPayment(int $id): ?array
    {
        // Read both values together. The contract can replace its current invoice once it is paid.
        /** @var array{0:Invoice,rental_prepayment:int|string}|null $row */
        $row = $this->createQueryBuilder('invoice')
            ->addSelect('CASE WHEN contract.id IS NULL THEN 0 ELSE 1 END AS rental_prepayment')
            ->leftJoin(ShopContract::class, 'contract', Join::WITH, 'contract.prepaymentInvoice = invoice AND contract.billingMode = :mode')
            ->where('invoice.id = :id')
            ->setParameter('id', $id, \Doctrine\DBAL\Types\Types::INTEGER)
            ->setParameter('mode', 'monthly_prepaid')
            ->getQuery()
            ->getOneOrNullResult();

        return null === $row ? null : ['invoice' => $row[0], 'rental_prepayment' => (bool) $row['rental_prepayment']];
    }

    /**
     * @return Invoice[]
     */
    public function findByCustomer(User $customer): array
    {
        return EntityQueryResult::all($this->createQueryBuilder('invoice')
            ->andWhere('invoice.customer = :customer')
            ->setParameter('customer', QueryParameter::entityId($customer->getId(), \App\Module\Core\Domain\Entity\User::class))
            ->orderBy('invoice.createdAt', 'DESC')
            ->getQuery(), \App\Module\Core\Domain\Entity\Invoice::class);
    }

    /**
     * @return Invoice[]
     */
    public function findDunnable(\DateTimeImmutable $now): array
    {
        return EntityQueryResult::all($this->createQueryBuilder('invoice')
            ->andWhere('invoice.status IN (:statuses)')
            ->andWhere('invoice.dueDate <= :now')
            ->setParameter('statuses', [InvoiceStatus::Open->value, InvoiceStatus::PastDue->value])
            ->setParameter('now', $now, \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE)
            ->orderBy('invoice.dueDate', 'ASC')
            ->getQuery(), \App\Module\Core\Domain\Entity\Invoice::class);
    }

    /**
     * @return Invoice[]
     */
    public function findForExport(?int $year = null): array
    {
        $queryBuilder = $this->createQueryBuilder('invoice')
            ->orderBy('invoice.createdAt', 'ASC');

        if ($year !== null) {
            $start = new \DateTimeImmutable(sprintf('%d-01-01 00:00:00', $year));
            $end = $start->modify('+1 year');
            $queryBuilder
                ->andWhere('invoice.createdAt >= :start')
                ->andWhere('invoice.createdAt < :end')
                ->setParameter('start', $start, \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE)
                ->setParameter('end', $end, \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE);
        }

        return EntityQueryResult::all($queryBuilder->getQuery(), \App\Module\Core\Domain\Entity\Invoice::class);
    }
}
