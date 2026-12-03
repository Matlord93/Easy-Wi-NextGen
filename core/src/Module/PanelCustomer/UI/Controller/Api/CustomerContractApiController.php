<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\UI\Controller\Api;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Infrastructure\Http\ApiReadPage;
use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Domain\Entity\ShopContract;
use App\Repository\EntityQueryResult;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/customer/contracts')]
final readonly class CustomerContractApiController
{
    private const array NO_STORE = ['Cache-Control' => 'private, no-store'];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    #[Route('', name: 'customer_contracts_api_v1', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $query = $this->ownedContracts($request);
        $page = ApiReadPage::fromRequest($request);
        $contracts = EntityQueryResult::all($query
            ->orderBy('c.id', 'DESC')
            ->setMaxResults($page->limit + 1)
            ->setFirstResult($page->offset)
            ->getQuery(), ShopContract::class);

        return new JsonResponse([
            'contracts' => array_map(self::normalize(...), array_slice($contracts, 0, $page->limit)),
            'next_offset' => $page->nextOffset(count($contracts)),
        ], headers: self::NO_STORE);
    }

    #[Route('/{id<[1-9]\d{0,9}>}', name: 'customer_contract_api_v1', methods: ['GET'])]
    public function contract(Request $request, int $id): JsonResponse
    {
        $contract = EntityQueryResult::one($this->ownedContracts($request)
            ->andWhere('c.id = :id')
            ->setParameter('id', $id)
            ->getQuery(), ShopContract::class);
        if (null === $contract) {
            throw new NotFoundHttpException();
        }

        return new JsonResponse(['contract' => self::normalize($contract)], headers: self::NO_STORE);
    }

    private function ownedContracts(Request $request): QueryBuilder
    {
        $actor = RequestActor::user($request);
        if (null === $actor || !$actor->isCustomer() || !$actor->isCustomerAccessEnabled()) {
            throw new AccessDeniedHttpException();
        }

        return $this->em->getRepository(ShopContract::class)->createQueryBuilder('c')
            ->addSelect('a', 'o', 'p')
            ->join('c.account', 'a')
            ->join('c.order', 'o')
            ->join('o.product', 'p')
            ->where('a.customer = :customer AND o.customer = :customer')
            ->setParameter('customer', EntityIdentifier::require($actor->getId()), Types::INTEGER);
    }

    /** @return array{id: int, name: string, kind: string, status: string, billing_mode: string, unit_price_cents: int, currency: string, started_at: string|null, ended_at: string|null} */
    private static function normalize(ShopContract $contract): array
    {
        $order = $contract->getOrder();
        $name = $contract->getConfiguration()['name'] ?? '';

        return [
            'id' => EntityIdentifier::require($contract->getId()),
            'name' => is_string($name) && '' !== trim($name) ? $name : $order->getProduct()->getName(),
            'kind' => $contract->getKind()->value,
            'status' => $contract->getStatus(),
            'billing_mode' => $contract->getBillingMode(),
            'unit_price_cents' => $order->getUnitPriceCents(),
            'currency' => $contract->getAccount()->getCurrency(),
            'started_at' => $contract->getStartedAt()?->format(DATE_ATOM),
            'ended_at' => $contract->getEndedAt()?->format(DATE_ATOM),
        ];
    }
}
