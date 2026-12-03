<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Http\RequestActor;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\NotificationPreferences;
use App\Module\Core\Application\NotificationService;
use App\Module\Core\Domain\Entity\Notification;
use App\Module\Core\Domain\Entity\User;
use App\Repository\NotificationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/admin/notifications')]
final class AdminNotificationController
{
    public function __construct(
        private readonly NotificationRepository $notificationRepository,
        private readonly NotificationService $notificationService,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly EntityManagerInterface $entityManager,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
        private readonly NotificationPreferences $preferences,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route(path: '', name: 'admin_notifications', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = $this->requireAdmin($request);

        $this->notificationService->syncAdminPaymentNotifications();
        $this->entityManager->flush();

        $notifications = $this->notificationRepository->findLatestForRecipient($actor, 40);

        return new Response($this->twig->render('admin/notifications/index.html.twig', [
            'activeNav' => 'notifications',
            'notifications' => $this->normalizeNotifications($notifications),
            'preferences' => $this->preferences->view($actor),
            'preferences_saved' => 'saved' === $request->query->getString('preferences'),
        ]));
    }

    #[Route(path: '/{id}/read', name: 'admin_notifications_read', methods: ['POST'])]
    public function markRead(Notification $notification, Request $request): Response
    {
        $actor = $this->requireAdmin($request);
        if ($notification->getRecipient()->getId() !== $actor->getId()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        $this->requireCsrf($request, 'notifications-inbox');

        if (!$notification->isRead()) {
            $notification->markRead();
            $this->auditLogger->log($actor, 'notification.read', [
                'notification_id' => $notification->getId(),
                'recipient_id' => $notification->getRecipient()->getId(),
            ]);
            $this->entityManager->flush();
        }

        if ($request->headers->get('HX-Request') !== 'true') {
            return new RedirectResponse('/admin/notifications', Response::HTTP_SEE_OTHER);
        }

        return new Response($this->twig->render('admin/notifications/_item_with_badge.html.twig', [
            'notification' => $this->normalizeNotification($notification),
            'unreadCount' => $this->notificationRepository->findUnreadCount($actor),
        ]));
    }

    #[Route(path: '/read-all', name: 'admin_notifications_read_all', methods: ['POST'])]
    public function markAllRead(Request $request): Response
    {
        $actor = $this->requireAdmin($request);
        $this->requireCsrf($request, 'notifications-inbox');
        $updated = $this->notificationRepository->markAllReadForRecipient($actor);

        if ($updated > 0) {
            $this->auditLogger->log($actor, 'notification.read_all', [
                'recipient_id' => $actor->getId(),
                'count' => $updated,
            ]);
            $this->entityManager->flush();
        }

        return new RedirectResponse('/admin/notifications', Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/preferences', name: 'admin_notifications_preferences', methods: ['POST'])]
    public function savePreferences(Request $request): Response
    {
        $admin = $this->requireAdmin($request);
        $this->requireCsrf($request, 'notifications-preferences');
        $this->preferences->save($admin, $request->request->all('in_app'), false);

        return new RedirectResponse('/admin/notifications?preferences=saved#notification-preferences', Response::HTTP_SEE_OTHER);
    }

    private function requireCsrf(Request $request, string $id): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken($id, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    private function requireAdmin(Request $request): User
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        return $actor;
    }

    /** @param Notification[] $notifications */
    private function normalizeNotifications(array $notifications): array
    {
        return array_map([$this, 'normalizeNotification'], $notifications);
    }

    /**
     * @return array{id: int|null, title: string, body: string, category: string, action_url: null|string,
     * created_at: \DateTimeImmutable, read_at: \DateTimeImmutable|null}
     */
    private function normalizeNotification(Notification $notification): array
    {
        return [
            'id' => $notification->getId(),
            'title' => $notification->getTitle(),
            'body' => $notification->getBody(),
            'category' => $notification->getCategory(),
            'action_url' => $notification->getActionUrl(),
            'created_at' => $notification->getCreatedAt(),
            'read_at' => $notification->getReadAt(),
        ];
    }
}
