<?php

declare(strict_types=1);

namespace App\Module\Voice\UI\Controller\Customer;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Infrastructure\Http\ApiReadPage;
use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Domain\Entity\Ts3VirtualServer;
use App\Module\Core\Domain\Entity\Ts6VirtualServer;
use App\Repository\Ts3VirtualServerRepository;
use App\Repository\Ts6VirtualServerRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class TeamspeakInventoryResponse
{
    public function __construct(
        private Ts3VirtualServerRepository $ts3Servers,
        private Ts6VirtualServerRepository $ts6Servers,
    ) {
    }

    /** @param 3|6 $version */
    public function list(Request $request, int $version): JsonResponse
    {
        $customer = RequestActor::user($request);
        $customerId = $customer?->getId();
        if ($customer === null || !$customer->isCustomer() || !$customer->isCustomerAccessEnabled() || $customerId === null) {
            throw new AccessDeniedHttpException();
        }

        $page = ApiReadPage::fromRequest($request);
        $repository = $version === 3 ? $this->ts3Servers : $this->ts6Servers;
        // The virtual server row is authoritative, including for unified VoiceInstance aliases.
        $servers = $repository->findBy(
            ['customerId' => $customerId, 'archivedAt' => null],
            ['id' => 'DESC'],
            $page->limit + 1,
            $page->offset,
        );

        return new JsonResponse([
            'servers' => array_map(self::normalize(...), array_slice($servers, 0, $page->limit)),
            'next_offset' => $page->nextOffset(count($servers)),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    /** @return array{id: int, name: string, version: 3|6, status: string, slots: ?int} */
    private static function normalize(Ts3VirtualServer|Ts6VirtualServer $server): array
    {
        $status = match (strtolower(trim($server->getStatus()))) {
            'running', 'online', 'started', 'up' => 'online',
            'stopped', 'offline', 'down' => 'offline',
            'provisioning' => 'provisioning',
            'deleting' => 'deleting',
            'missing' => 'missing',
            'error' => 'error',
            default => 'unknown',
        };

        return [
            'id' => EntityIdentifier::require($server->getId()),
            'name' => $server->getName(),
            'version' => $server instanceof Ts6VirtualServer ? 6 : 3,
            'status' => $status,
            'slots' => $server instanceof Ts6VirtualServer ? $server->getSlots() : null,
        ];
    }
}
