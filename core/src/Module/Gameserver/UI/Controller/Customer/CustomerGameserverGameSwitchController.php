<?php

declare(strict_types=1);

namespace App\Module\Gameserver\UI\Controller\Customer;

use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Attribute\RequiresModule;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\GameserverGameSwitcher;
use App\Repository\InstanceRepositoryInterface;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[RequiresModule('game')]
final readonly class CustomerGameserverGameSwitchController
{
    public function __construct(
        private InstanceRepositoryInterface $instances,
        private GameserverGameSwitcher $switcher,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
    ) {
    }

    #[Route('/api/v1/customer/instances/{id}/game-switch', name: 'customer_instance_game_switch_options', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function options(Request $request, int $id): JsonResponse
    {
        $instance = $this->ownedInstance($request, $id);
        if ($instance instanceof JsonResponse) {
            return $instance;
        }
        $error = $this->switcher->availabilityError($instance);

        return new JsonResponse(['ok' => true, 'data' => [
            'games' => $this->switcher->games($instance),
            'available' => $error === null,
            'message' => $error === null ? null : $this->translator->trans($error, domain: 'portal'),
        ]]);
    }

    #[Route('/api/v1/customer/instances/{id}/game-switch', name: 'customer_instance_game_switch', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function queue(Request $request, int $id): JsonResponse
    {
        $instance = $this->ownedInstance($request, $id);
        if ($instance instanceof JsonResponse) {
            return $instance;
        }
        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->error('customer_game_switch_invalid_request', JsonResponse::HTTP_BAD_REQUEST);
        }

        $token = $data['csrf_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken('gameserver-game-switch-'.$id, $token))) {
            return $this->error('error_forbidden', JsonResponse::HTTP_FORBIDDEN);
        }
        $templateId = $data['template_id'] ?? null;
        if (!is_int($templateId) || $templateId <= 0 || ($data['confirm'] ?? false) !== true) {
            return $this->error('customer_game_switch_invalid_request', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $job = $this->switcher->queue($instance, $templateId);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), JsonResponse::HTTP_CONFLICT);
        }

        return new JsonResponse(['ok' => true, 'data' => ['job_id' => $job->getId(), 'status' => 'queued']], JsonResponse::HTTP_ACCEPTED);
    }

    private function ownedInstance(Request $request, int $id): Instance|JsonResponse
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || (!$actor->isAdmin() && $actor->getType() !== UserType::Customer)) {
            return $this->error('error_unauthorized', JsonResponse::HTTP_UNAUTHORIZED);
        }
        $instance = $this->instances->find($id);
        if ($instance === null || (!$actor->isAdmin() && $instance->getCustomer()->getId() !== $actor->getId())) {
            return $this->error('gs_api_instance_not_found', JsonResponse::HTTP_NOT_FOUND);
        }

        return $instance;
    }

    private function error(string $key, int $status): JsonResponse
    {
        $message = $this->translator->trans($key, domain: str_starts_with($key, 'customer_game_switch_') ? 'portal' : 'messages');

        return new JsonResponse(['ok' => false, 'error' => ['code' => $key, 'message' => $message]], $status);
    }
}
