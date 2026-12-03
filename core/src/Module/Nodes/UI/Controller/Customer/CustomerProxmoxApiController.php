<?php

declare(strict_types=1);

namespace App\Module\Nodes\UI\Controller\Customer;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Infrastructure\Http\ApiReadPage;
use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Attribute\RequiresModule;
use App\Module\Core\Domain\Entity\User;
use App\Module\Nodes\Domain\Entity\ProxmoxGuestAssignment;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresModule('proxmox')]
#[Route('/api/v1/customer/proxmox/guests')]
final readonly class CustomerProxmoxApiController
{
    private const array NO_STORE = ['Cache-Control' => 'private, no-store'];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    #[Route('', name: 'customer_proxmox_guests_api_v1', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $page = ApiReadPage::fromRequest($request);
        $assignments = $this->em->getRepository(ProxmoxGuestAssignment::class)->findBy(
            ['customer' => $actor],
            ['id' => 'DESC'],
            $page->limit + 1,
            $page->offset,
        );

        return new JsonResponse([
            'guests' => array_map(self::normalize(...), array_slice($assignments, 0, $page->limit)),
            'next_offset' => $page->nextOffset(count($assignments)),
        ], headers: self::NO_STORE);
    }

    #[Route('/{id<[1-9]\d{0,9}>}', name: 'customer_proxmox_guest_api_v1', methods: ['GET'])]
    public function guest(Request $request, int $id): JsonResponse
    {
        $actor = $this->actor($request);
        $assignment = $this->em->getRepository(ProxmoxGuestAssignment::class)->findOneBy(['id' => $id, 'customer' => $actor]);
        if (null === $assignment) {
            throw new NotFoundHttpException();
        }

        return new JsonResponse(['guest' => self::normalize($assignment)], headers: self::NO_STORE);
    }

    private function actor(Request $request): User
    {
        $actor = RequestActor::customerTenant($request);
        if (null === $actor || !$actor->isCustomer() || !$actor->isCustomerAccessEnabled()) {
            throw new AccessDeniedHttpException();
        }

        return $actor;
    }

    /** @return array{id: int, vm_id: int, type: string, assigned_at: string|null} */
    private static function normalize(ProxmoxGuestAssignment $assignment): array
    {
        return [
            'id' => EntityIdentifier::require($assignment->getId()),
            'vm_id' => $assignment->getVmId(),
            'type' => $assignment->getKind(),
            'assigned_at' => $assignment->getAssignedAt()?->format(DATE_ATOM),
        ];
    }
}
