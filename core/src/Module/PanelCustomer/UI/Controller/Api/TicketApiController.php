<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\UI\Controller\Api;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Infrastructure\Config\ScalarValue;
use App\Infrastructure\Http\ApiReadPage;
use App\Infrastructure\Http\RequestActor;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\NotificationService;
use App\Module\Core\Domain\Entity\Ticket;
use App\Module\Core\Domain\Entity\TicketMessage;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\TicketCategory;
use App\Module\Core\Domain\Enum\TicketPriority;
use App\Module\Core\Domain\Enum\TicketStatus;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\PanelCustomer\Application\CustomerSubaccountPermission;
use App\Repository\TicketMessageRepository;
use App\Repository\TicketRepository;
use App\Repository\UserRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class TicketApiController
{
    public function __construct(
        private readonly TicketRepository $ticketRepository,
        private readonly TicketMessageRepository $ticketMessageRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly NotificationService $notificationService,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/api/tickets', name: 'tickets_list', methods: ['GET'])]
    #[Route(path: '/api/v1/customer/tickets', name: 'tickets_list_v1', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $actor = $this->requireUser($request);
        $page = ApiReadPage::forToken($request);
        if ($page !== null) {
            $tickets = $this->ticketRepository->findByCustomer($actor, $page->limit + 1, $page->offset);

            return new JsonResponse([
                'tickets' => array_map(fn (Ticket $ticket) => $this->normalizeTicket($ticket, includeCustomer: false), array_slice($tickets, 0, $page->limit)),
                'next_offset' => $page->nextOffset(count($tickets)),
            ]);
        }

        $tickets = $actor->isAdmin()
            ? $this->ticketRepository->findVisibleForAdminQueue($actor)
            : $this->ticketRepository->findByCustomer($actor);

        return new JsonResponse([
            'tickets' => array_map(fn (Ticket $ticket) => $this->normalizeTicket($ticket), $tickets),
        ]);
    }

    #[Route(path: '/api/tickets', name: 'tickets_create', methods: ['POST'])]
    #[Route(path: '/api/v1/customer/tickets', name: 'tickets_create_v1', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $actor = $this->requireUser($request);
        $payload = $this->parseJsonPayload($request);

        $formData = $this->validateCreatePayload($actor, $payload);
        if ($formData instanceof JsonResponse) {
            return $formData;
        }

        $ticket = new Ticket(
            $formData['customer'],
            $formData['subject'],
            $formData['category'],
            $formData['priority'],
        );

        $message = new TicketMessage($ticket, $actor, $formData['message']);
        $ticket->noteMessage();

        $this->entityManager->persist($ticket);
        $this->entityManager->persist($message);
        $this->entityManager->flush();

        $this->auditLogger->log($actor, 'ticket.created', [
            'ticket_id' => $ticket->getId(),
            'customer_id' => $ticket->getCustomer()->getId(),
            'subject' => $ticket->getSubject(),
            'category' => $ticket->getCategory()->value,
            'priority' => $ticket->getPriority()->value,
        ]);
        $this->auditLogger->log($actor, 'ticket.message.created', [
            'ticket_id' => $ticket->getId(),
            'message_id' => $message->getId(),
            'author_id' => $actor->getId(),
        ]);
        if ($actor->isCustomer() || $actor->isCustomerSubaccount()) {
            $this->notificationService->notifyAdmins(
                sprintf('ticket.created.%s', EntityIdentifier::require($ticket->getId())),
                $this->translator->trans('ticket_notification_created_title', ['%id%' => $ticket->getId()]),
                $this->translator->trans('ticket_notification_created_body', ['%email%' => $ticket->getCustomer()->getEmail(), '%subject%' => $ticket->getSubject()]),
                'tickets',
                '/admin/tickets',
            );
        } elseif ($actor->isAdmin()) {
            $this->notificationService->notify(
                $ticket->getCustomer(),
                sprintf('ticket.created.%s', EntityIdentifier::require($ticket->getId())),
                $this->translator->trans('ticket_notification_opened_title', ['%id%' => $ticket->getId()]),
                $ticket->getSubject(),
                'tickets',
                '/tickets',
            );
        }
        $this->entityManager->flush();

        return new JsonResponse([
            'ticket' => $this->normalizeTicket($ticket),
            'message' => $this->normalizeMessage($message),
        ], JsonResponse::HTTP_CREATED);
    }

    #[Route(path: '/api/tickets/{id}/messages', name: 'tickets_messages_create', methods: ['POST'])]
    #[Route(path: '/api/v1/customer/tickets/{id}/messages', name: 'tickets_messages_create_v1', methods: ['POST'])]
    public function addMessage(Request $request, int $id): JsonResponse
    {
        $actor = $this->requireUser($request);
        $ticket = $actor->isCustomerSubaccount()
            ? $this->ticketRepository->findOneBy(['id' => $id, 'customer' => $actor])
            : $this->ticketRepository->find($id);
        if ($ticket === null) {
            return new JsonResponse(['error' => $this->translator->trans('error_ticket_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        if (!$this->canAccessTicket($actor, $ticket)) {
            return new JsonResponse(['error' => $this->translator->trans('error_forbidden')], JsonResponse::HTTP_FORBIDDEN);
        }

        $payload = $this->parseJsonPayload($request);
        $messageBody = trim(ScalarValue::text($payload['message'] ?? ''));
        if ($messageBody === '') {
            return new JsonResponse(['error' => $this->translator->trans('error_message_required')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $message = new TicketMessage($ticket, $actor, $messageBody);
        $this->entityManager->wrapInTransaction(function () use ($ticket, $actor, $message): void {
            $ticket->noteMessage();
            $this->entityManager->persist($message);
            $this->entityManager->flush();

            $messageId = EntityIdentifier::require($message->getId());
            $eventKey = sprintf('ticket.message.%d.%d', EntityIdentifier::require($ticket->getId()), $messageId);
            $this->auditLogger->log($actor, 'ticket.message.created', [
                'ticket_id' => $ticket->getId(),
                'message_id' => $messageId,
                'author_id' => $actor->getId(),
            ]);
            if ($actor->isCustomer() || $actor->isCustomerSubaccount()) {
                $this->notificationService->notifyAdmins(
                    $eventKey,
                    $this->translator->trans('ticket_notification_reply_admin_title', ['%id%' => $ticket->getId()], 'portal'),
                    $this->translator->trans('ticket_notification_reply_admin_body', ['%email%' => $actor->getEmail()], 'portal'),
                    'tickets',
                    '/admin/tickets',
                );
            } elseif ($actor->isAdmin()) {
                $this->notificationService->notify(
                    $ticket->getCustomer(),
                    $eventKey,
                    $this->translator->trans('ticket_notification_reply_customer_title', ['%id%' => $ticket->getId()], 'portal'),
                    $this->translator->trans('ticket_notification_reply_customer_body', domain: 'portal'),
                    'tickets',
                    '/tickets',
                );
            }
        });

        return new JsonResponse([
            'ticket' => $this->normalizeTicket($ticket),
            'message' => $this->normalizeMessage($message),
        ]);
    }

    #[Route(path: '/api/tickets/{id}/status', name: 'tickets_status_update', methods: ['PATCH'])]
    #[Route(path: '/api/v1/customer/tickets/{id}/status', name: 'tickets_status_update_v1', methods: ['PATCH'])]
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $actor = $this->requireUser($request);
        if (!$actor->isAdmin()) {
            return new JsonResponse(['error' => $this->translator->trans('error_forbidden')], JsonResponse::HTTP_FORBIDDEN);
        }

        $ticket = $this->ticketRepository->find($id);
        if ($ticket === null) {
            return new JsonResponse(['error' => $this->translator->trans('error_ticket_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        $payload = $this->parseJsonPayload($request);
        $statusValue = strtolower(trim((string) ($payload['status'] ?? '')));
        $status = TicketStatus::tryFrom($statusValue);
        if ($status === null) {
            return new JsonResponse(['error' => $this->translator->trans('error_invalid_status')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $ticket->setStatus($status);

        $this->auditLogger->log($actor, 'ticket.status.updated', [
            'ticket_id' => $ticket->getId(),
            'status' => $ticket->getStatus()->value,
        ]);
        $this->entityManager->flush();

        return new JsonResponse([
            'ticket' => $this->normalizeTicket($ticket),
        ]);
    }

    #[Route(path: '/api/tickets/{id}/messages', name: 'tickets_messages_list', methods: ['GET'])]
    #[Route(path: '/api/v1/customer/tickets/{id}/messages', name: 'tickets_messages_list_v1', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET'])]
    public function listMessages(Request $request, int $id): JsonResponse
    {
        $actor = $this->requireUser($request);
        $page = ApiReadPage::forToken($request);
        $ticket = $page !== null || $actor->isCustomerSubaccount()
            ? $this->ticketRepository->findOneBy(['id' => $id, 'customer' => $actor])
            : $this->ticketRepository->find($id);
        if ($ticket === null) {
            if ($page !== null) {
                throw new NotFoundHttpException($this->translator->trans('error_ticket_not_found'));
            }

            return new JsonResponse(['error' => $this->translator->trans('error_ticket_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        if (!$this->canAccessTicket($actor, $ticket)) {
            return new JsonResponse(['error' => $this->translator->trans('error_forbidden')], JsonResponse::HTTP_FORBIDDEN);
        }

        if ($page !== null) {
            $messages = $this->ticketMessageRepository->findPublicByTicket($ticket, $page->limit + 1, $page->offset);

            return new JsonResponse([
                'ticket' => $this->normalizeTicket($ticket, includeCustomer: false),
                'messages' => array_map(fn (TicketMessage $message) => $this->normalizeMessage($message, includeAuthorIdentity: false), array_slice($messages, 0, $page->limit)),
                'next_offset' => $page->nextOffset(count($messages)),
            ]);
        }

        $messages = $this->ticketMessageRepository->findPublicByTicket($ticket);

        return new JsonResponse([
            'ticket' => $this->normalizeTicket($ticket),
            'messages' => array_map(fn (TicketMessage $message) => $this->normalizeMessage($message), $messages),
        ]);
    }

    private function requireUser(Request $request): User
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User) {
            throw new \Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException('session', 'Unauthorized.');
        }
        if ($actor->isCustomerSubaccount() && (!$actor->isCustomerAccessEnabled()
            || !$actor->hasCustomerSubaccountPermission(CustomerSubaccountPermission::TicketCreate->value))) {
            throw new AccessDeniedHttpException($this->translator->trans('error_forbidden'));
        }

        return $actor;
    }

    /** @return array<array-key, mixed> */
    private function parseJsonPayload(Request $request): array
    {
        try {
            return $request->toArray();
        } catch (\JsonException $exception) {
            throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('Invalid JSON payload.', $exception);
        }
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{customer: User, subject: string, category: TicketCategory, priority: TicketPriority, message: string}|JsonResponse
     */
    private function validateCreatePayload(User $actor, array $payload): array|JsonResponse
    {
        $subject = trim(ScalarValue::text($payload['subject'] ?? ''));
        $categoryValue = strtolower(trim(ScalarValue::text($payload['category'] ?? '')));
        $priorityValue = strtolower(trim(ScalarValue::text($payload['priority'] ?? '')));
        $message = trim(ScalarValue::text($payload['message'] ?? ''));
        $customerId = $payload['customer_id'] ?? null;

        if ($subject === '') {
            return new JsonResponse(['error' => $this->translator->trans('error_subject_required')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $category = TicketCategory::tryFrom($categoryValue);
        if ($category === null) {
            return new JsonResponse(['error' => $this->translator->trans('error_category_required')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $priority = TicketPriority::tryFrom($priorityValue);
        if ($priority === null) {
            return new JsonResponse(['error' => $this->translator->trans('error_priority_required')], JsonResponse::HTTP_BAD_REQUEST);
        }

        if ($message === '') {
            return new JsonResponse(['error' => $this->translator->trans('error_message_required')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $customer = $actor;
        if ($actor->isAdmin()) {
            if (!is_numeric($customerId)) {
                return new JsonResponse(['error' => $this->translator->trans('error_customer_required')], JsonResponse::HTTP_BAD_REQUEST);
            }
            $customer = $this->userRepository->find((int) $customerId);
            if ($customer === null || $customer->getType() !== UserType::Customer) {
                return new JsonResponse(['error' => $this->translator->trans('error_customer_not_found')], JsonResponse::HTTP_BAD_REQUEST);
            }
        }

        if (!$customer->isCustomer() && !$customer->isCustomerSubaccount()) {
            return new JsonResponse(['error' => $this->translator->trans('error_invalid_customer')], JsonResponse::HTTP_BAD_REQUEST);
        }

        return [
            'customer' => $customer,
            'subject' => $subject,
            'category' => $category,
            'priority' => $priority,
            'message' => $message,
        ];
    }

    /**
     * @return array{id: int|null, subject: string, category: string, priority: string, status: string,
     * customer?: array{id: int|null, email: string}, created_at: string, updated_at: string,
     * last_message_at: string}
     */
    private function normalizeTicket(Ticket $ticket, bool $includeCustomer = true): array
    {
        $data = [
            'id' => $ticket->getId(),
            'subject' => $ticket->getSubject(),
            'category' => $ticket->getCategory()->value,
            'priority' => $ticket->getPriority()->value,
            'status' => $ticket->getStatus()->value,
            'created_at' => $ticket->getCreatedAt()->format(DATE_ATOM),
            'updated_at' => $ticket->getUpdatedAt()->format(DATE_ATOM),
            'last_message_at' => $ticket->getLastMessageAt()->format(DATE_ATOM),
        ];
        if ($includeCustomer) {
            $data['customer'] = [
                'id' => $ticket->getCustomer()->getId(),
                'email' => $ticket->getCustomer()->getEmail(),
            ];
        }

        return $data;
    }

    /**
     * @return array{id: int|null, ticket_id: int|null, author: array{id?: int|null, email?: string, type:
     * string}, body: string, created_at: string}
     */
    private function normalizeMessage(TicketMessage $message, bool $includeAuthorIdentity = true): array
    {
        $author = ['type' => $message->getAuthor()->getType()->value];
        if ($includeAuthorIdentity) {
            $author['id'] = $message->getAuthor()->getId();
            $author['email'] = $message->getAuthor()->getEmail();
        }

        return [
            'id' => $message->getId(),
            'ticket_id' => $message->getTicket()->getId(),
            'author' => $author,
            'body' => $message->getBody(),
            'created_at' => $message->getCreatedAt()->format(DATE_ATOM),
        ];
    }

    private function canAccessTicket(User $actor, Ticket $ticket): bool
    {
        return $actor->isAdmin() || $ticket->getCustomer()->getId() === $actor->getId();
    }
}
