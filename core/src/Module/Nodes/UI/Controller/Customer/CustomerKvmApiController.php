<?php

declare(strict_types=1);

namespace App\Module\Nodes\UI\Controller\Customer;

use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Infrastructure\Http\ApiReadPage;
use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Attribute\RequiresModule;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\User;
use App\Module\Nodes\Application\Kvm\KvmPanelService;
use App\Module\Nodes\Domain\Entity\KvmGuestAssignment;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @phpstan-type GuestInventory array{name: ?string, status: ?string, vcpus: ?int, memory_mib: ?int, disk_gib: ?int}
 * @psalm-type GuestInventory = array{name: ?string, status: ?string, vcpus: ?int, memory_mib: ?int, disk_gib: ?int}
 */
#[RequiresModule('kvm')]
#[Route('/api/v1/customer/kvm/guests')]
final readonly class CustomerKvmApiController
{
    private const array STATES = [
        'running', 'idle', 'paused', 'in shutdown', 'shut off', 'crashed', 'pmsuspended', 'no state', 'unknown',
    ];

    public function __construct(private EntityManagerInterface $em, private KvmPanelService $kvm)
    {
    }

    #[Route('', name: 'customer_kvm_guests_api_v1', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $page = ApiReadPage::fromRequest($request);
        $fetched = $this->em->getRepository(KvmGuestAssignment::class)->findBy(
            ['customer' => $customer],
            ['id' => 'DESC'],
            $page->limit + 1,
            $page->offset,
        );
        $assignments = array_slice($fetched, 0, $page->limit);
        $uuidsByNode = [];
        foreach ($assignments as $assignment) {
            $uuidsByNode[$assignment->getNode()->getId()][$assignment->getVmUuid()] = true;
        }

        $inventoryByNode = [];
        $guests = [];
        foreach ($assignments as $assignment) {
            $node = $assignment->getNode();
            $nodeId = $node->getId();
            $inventoryByNode[$nodeId] ??= $this->loadInventory($node, $uuidsByNode[$nodeId]);
            $guests[] = $this->guest($assignment, $inventoryByNode[$nodeId][$assignment->getVmUuid()] ?? null);
        }

        return new JsonResponse([
            'guests' => $guests,
            'next_offset' => $page->nextOffset(count($fetched)),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/{id<[1-9]\d{0,9}>}', name: 'customer_kvm_guest_api_v1', methods: ['GET'])]
    public function show(Request $request, int $id): JsonResponse
    {
        $customer = $this->customer($request);
        $assignment = $this->em->getRepository(KvmGuestAssignment::class)->findOneBy(['id' => $id, 'customer' => $customer]);
        if ($assignment === null) {
            throw new NotFoundHttpException();
        }

        $uuid = $assignment->getVmUuid();
        $inventory = $this->loadInventory($assignment->getNode(), [$uuid => true]);

        return new JsonResponse([
            'guest' => $this->guest($assignment, $inventory[$uuid] ?? null),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    private function customer(Request $request): User
    {
        $actor = RequestActor::customerTenant($request);
        if (!$actor instanceof User || !$actor->isCustomer() || !$actor->isCustomerAccessEnabled()) {
            throw new AccessDeniedHttpException();
        }

        return $actor;
    }

    /**
     * @param array<string, true> $assignedUuids
     * @return array<string, GuestInventory>
     */
    private function loadInventory(Agent $node, array $assignedUuids): array
    {
        $result = [];
        foreach ($this->kvm->inventory($node)['guests'] ?? [] as $row) {
            $strings = JsonMap::strings($row);
            $uuid = $strings['id'] ?? '';
            if (!isset($assignedUuids[$uuid]) || ($row['managed'] ?? null) !== true || ($row['error'] ?? '') !== '') {
                continue;
            }

            $name = trim($strings['label'] ?? '');
            $state = $strings['state'] ?? '';
            $result[$uuid] = [
                'name' => $name !== '' && strlen($name) <= 120 && preg_match('/[\x00-\x1f\x7f]/', $name) === 0 ? $name : null,
                'status' => in_array($state, self::STATES, true) ? $state : null,
                'vcpus' => self::inventoryInteger($row['vcpus'] ?? null, 1, 256),
                'memory_mib' => self::inventoryInteger($row['memory_mib'] ?? null, 128, 1_048_576),
                'disk_gib' => self::inventoryInteger($row['disk_gib'] ?? null, 1, 2_048),
            ];
        }

        return $result;
    }

    private static function inventoryInteger(mixed $value, int $min, int $max): ?int
    {
        if (!is_int($value) && (!is_string($value) || !ctype_digit($value))) {
            return null;
        }

        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        return $number === false ? null : $number;
    }

    /**
     * @param GuestInventory|null $inventory
     * @return array{id: int, vm_uuid: string, assigned_at: ?string, inventory: GuestInventory|null}
     */
    private function guest(KvmGuestAssignment $assignment, ?array $inventory): array
    {
        return [
            'id' => EntityIdentifier::require($assignment->getId()),
            'vm_uuid' => $assignment->getVmUuid(),
            'assigned_at' => $assignment->getAssignedAt()?->format(DATE_ATOM),
            'inventory' => $inventory,
        ];
    }
}
