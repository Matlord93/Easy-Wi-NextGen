<?php

declare(strict_types=1);

namespace App\Module\Voice\UI\Controller\Customer;

use App\Module\Core\Attribute\RequiresModule;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresModule('ts6')]
final readonly class CustomerTs6InventoryApiController
{
    public function __construct(private TeamspeakInventoryResponse $inventory)
    {
    }

    #[Route('/api/v1/customer/teamspeak6/servers', name: 'customer_ts6_servers_api_v1', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        return $this->inventory->list($request, 6);
    }
}
