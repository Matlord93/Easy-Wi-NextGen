<?php

declare(strict_types=1);

namespace App\Module\Voice\UI\Controller\Admin;

use App\Infrastructure\Http\RequestActor;

use App\Infrastructure\Http\FlashMessages;

use App\Module\Voice\Application\Ts3\Ts3VirtualServerService;
use App\Module\Core\Application\VirtualServerDtoFactory;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Core\Dto\Ts3\AdminCreateVirtualServerDto;
use App\Module\Core\Form\Ts3AdminCreateVirtualServerType;
use App\Repository\AgentJobRepository;
use App\Repository\Ts3NodeRepository;
use App\Repository\Ts3VirtualServerRepository;
use App\Repository\UserRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

#[Route(path: '/admin/ts3/servers')]
final class AdminTs3ServerController
{
    public function __construct(
        private readonly Ts3NodeRepository $nodeRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly Ts3VirtualServerRepository $virtualServerRepository,
        private readonly Ts3VirtualServerService $virtualServerService,
        private readonly AgentJobRepository $agentJobRepository,
        private readonly FormFactoryInterface $formFactory,
        private readonly VirtualServerDtoFactory $dtoFactory,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route(path: '', name: 'admin_ts3_servers_index', methods: ['GET'])]
    public function index(Request $request, StaffTeamspeakInventory $staffInventory): Response
    {
        $actor = RequestActor::panelAdmin($request);
        if ($actor === null) {
            throw new UnauthorizedHttpException('session', $this->translator->trans('error_unauthorized'));
        }
        if ($actor->getType() === UserType::AdminStaff) {
            return $staffInventory->render($request, 3);
        }

        $nodes = $this->nodeRepository->findBy([], ['name' => 'ASC']);
        $this->queueVirtualServerSync($nodes);

        $servers = $this->virtualServerRepository->findBy(['archivedAt' => null], ['updatedAt' => 'DESC']);
        $customers = $this->userRepository->findCustomers();

        $customerMap = [];
        foreach ($customers as $customer) {
            $customerId = $customer->getId();
            if ($customerId !== null) {
                $customerMap[$customerId] = $customer;
            }
        }

        $csrf = [];
        $deleteTokens = [];
        foreach ($servers as $server) {
            $serverId = $server->getId();
            if ($serverId !== null) {
                $csrf[$serverId] = $this->csrfTokenManager->getToken('ts3_virtual_assign_' . $serverId)->getValue();
                $deleteTokens[$serverId] = $this->csrfTokenManager->getToken('ts3_virtual_delete_' . $serverId)->getValue();
            }
        }

        return new Response($this->twig->render('admin/ts3/servers/index.html.twig', [
            'activeNav' => 'ts3-servers',
            'servers' => $servers,
            'customers' => $customers,
            'customerMap' => $customerMap,
            'csrf' => $csrf,
            'deleteTokens' => $deleteTokens,
        ]));
    }

    #[Route(path: '/create', name: 'admin_ts3_servers_create', methods: ['GET', 'POST'])]
    public function create(Request $request): Response
    {
        $this->requireAdmin($request);

        $customers = $this->userRepository->findCustomers();
        $nodes = $this->nodeRepository->findBy([], ['name' => 'ASC']);

        $customerChoices = [];
        foreach ($customers as $customer) {
            $customerChoices[$customer->getEmail()] = $customer->getId() ?? 0;
        }

        $nodeChoices = [];
        foreach ($nodes as $node) {
            $nodeChoices[$node->getName()] = $node->getId() ?? 0;
        }

        $dto = new AdminCreateVirtualServerDto();
        $form = $this->formFactory->create(Ts3AdminCreateVirtualServerType::class, $dto, [
            'customer_choices' => $customerChoices,
            'node_choices' => $nodeChoices,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $customer = $this->userRepository->find($dto->getCustomerId());
            $node = $this->nodeRepository->find($dto->getNodeId());

            if ($customer === null || $node === null) {
                $form->addError(new FormError($this->translator->trans('form_error_customer_or_node_not_found')));
            }
            if ($form->isValid() && $customer !== null && $node !== null) {
                try {
                    $createDto = $this->dtoFactory->createTs3($dto);
                    $this->virtualServerService->createForCustomer($customer->getId() ?? 0, $node, $createDto);
                    FlashMessages::add($request, 'success', $this->translator->trans('admin_ts3_virtual_server_created'));

                    return new Response('', Response::HTTP_FOUND, [
                        'Location' => '/admin/ts3/servers/create',
                    ]);
                } catch (\RuntimeException | \InvalidArgumentException $exception) {
                    FlashMessages::add($request, 'error', $exception->getMessage());
                }
            }
        }

        return new Response($this->twig->render('admin/ts3/servers/create.html.twig', [
            'activeNav' => 'ts3-servers',
            'form' => $form->createView(),
        ]));
    }

    #[Route(path: '/{id}/assign', name: 'admin_ts3_servers_assign', methods: ['POST'])]
    public function assign(Request $request, int $id): Response
    {
        $this->requireAdmin($request);

        $server = $this->virtualServerRepository->find($id);
        if ($server === null) {
            throw new BadRequestHttpException('Virtual server not found.');
        }

        $this->validateCsrf($request, 'ts3_virtual_assign_' . $id);
        $customerId = (int) $request->request->get('customer_id', 0);
        $customer = $this->userRepository->find($customerId);
        if ($customer === null || !$customer->isCustomer()) {
            throw new BadRequestHttpException('Customer not found.');
        }

        $guard = $this->resolveAssignGuardReason($server->getSid(), $server->getStatus());
        if ($guard !== null) {
            $actionId = Uuid::v4()->toRfc4122();
            FlashMessages::add($request, 'error', $this->translator->trans('admin_ts3_virtual_server_assign_blocked', ['%guard%' => $guard, '%action_id%' => $actionId]));
            return new Response('', Response::HTTP_FOUND, [
                'Location' => '/admin/ts3/servers',
            ]);
        }

        $server->setCustomerId($customerId);
        $this->entityManager->flush();
        FlashMessages::add($request, 'success', $this->translator->trans('admin_ts3_virtual_server_assigned'));

        return new Response('', Response::HTTP_FOUND, [
            'Location' => '/admin/ts3/servers',
        ]);
    }

    #[Route(path: '/{id}/delete', name: 'admin_ts3_servers_delete', methods: ['POST'])]
    public function delete(Request $request, int $id): Response
    {
        $this->requireAdmin($request);

        $server = $this->virtualServerRepository->find($id);
        if ($server === null) {
            throw new BadRequestHttpException('Virtual server not found.');
        }

        $this->validateCsrf($request, 'ts3_virtual_delete_' . $id);

        try {
            $this->virtualServerService->delete($server);
            FlashMessages::add($request, 'success', $this->translator->trans('admin_ts3_virtual_server_deletion_queued'));
        } catch (\RuntimeException | \InvalidArgumentException $exception) {
            FlashMessages::add($request, 'error', $exception->getMessage());
        }

        return new Response('', Response::HTTP_FOUND, [
            'Location' => '/admin/ts3/servers',
        ]);
    }

    private function requireAdmin(Request $request): void
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            throw new UnauthorizedHttpException('session', $this->translator->trans('error_unauthorized'));
        }

    }

    private function validateCsrf(Request $request, string $id): void
    {
        $token = new CsrfToken($id, (string) $request->request->get('_token'));
        if (!$this->csrfTokenManager->isTokenValid($token)) {
            throw new BadRequestHttpException($this->translator->trans('error_invalid_csrf'));
        }
    }

    private function resolveAssignGuardReason(int $sid, string $status): ?string
    {
        if ($sid <= 0) {
            return 'SID missing (provisioning not finished)';
        }

        $normalized = strtolower($status);
        if (in_array($normalized, ['provisioning', 'deleting', 'deleted', 'error'], true)) {
            return sprintf('status %s', $normalized);
        }

        return null;
    }

    /**
     * @param \App\Module\Core\Domain\Entity\Ts3Node[] $nodes
     */
    private function queueVirtualServerSync(array $nodes): void
    {
        if ($nodes === []) {
            return;
        }

        $cutoff = new \DateTimeImmutable('-2 minutes');
        foreach ($nodes as $node) {
            $agentId = $node->getAgent()->getId();
            $jobs = $this->agentJobRepository->findLatestForNodeAndTypes($agentId, ['ts3.virtual.list'], 1);
            if ($jobs !== [] && $jobs[0]->getCreatedAt() >= $cutoff) {
                continue;
            }
            $this->virtualServerService->queueVirtualServerSync($node);
        }
    }
}
