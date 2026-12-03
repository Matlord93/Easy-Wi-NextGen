<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\Webhook\DeliverOutboundWebhooks;
use App\Module\Core\Application\Webhook\OutboundWebhookSettings;
use App\Module\Core\Domain\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

#[Route('/admin/webhooks')]
final readonly class AdminWebhookController
{
    private const string TOKEN_ID = 'admin_webhook_settings';

    public function __construct(
        private OutboundWebhookSettings $settings,
        private DeliverOutboundWebhooks $deliveries,
        private AuditLoggerInterface $auditLogger,
        private EntityManagerInterface $em,
        private CsrfTokenManagerInterface $csrfTokens,
        private UrlGeneratorInterface $urls,
        private Environment $twig,
    ) {
    }

    #[Route('', name: 'admin_webhooks', methods: ['GET'])]
    public function index(Request $request): Response
    {
        if (UserType::Superadmin !== RequestActor::user($request)?->getType()) {
            throw new AccessDeniedHttpException();
        }

        return $this->render(null, $request->query->getBoolean('saved'));
    }

    #[Route('', name: 'admin_webhooks_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $actor = RequestActor::user($request);
        if (UserType::Superadmin !== $actor?->getType()) {
            throw new AccessDeniedHttpException();
        }

        if (!$this->csrfTokens->isTokenValid(new CsrfToken(self::TOKEN_ID, $request->request->getString('_token')))) {
            return $this->render('webhook_invalid_token', false, Response::HTTP_FORBIDDEN);
        }

        $enabled = $request->request->getBoolean('enabled');
        $selectedEvents = array_filter($request->request->all('events'), 'is_string');
        $events = array_values(array_intersect(OutboundWebhookSettings::EVENTS, $selectedEvents));
        try {
            $this->settings->update(
                $enabled,
                $events,
                trim($request->request->getString('destination')),
                $request->request->getString('shared_secret'),
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->render($exception->getMessage(), false, Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\RuntimeException|\SodiumException) {
            return $this->render('webhook_encryption_failed', false, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->auditLogger->log($actor, 'admin.webhook.settings_updated', ['enabled' => $enabled, 'events' => $events]);
        $this->em->flush();

        return new RedirectResponse($this->urls->generate('admin_webhooks', ['saved' => 1]), Response::HTTP_SEE_OTHER, ['Cache-Control' => 'no-store']);
    }

    private function render(?string $error, bool $saved, int $status = Response::HTTP_OK): Response
    {
        $settings = $this->settings->read();

        return new Response($this->twig->render('admin/webhooks/index.html.twig', [
            'enabled' => $settings['enabled'],
            'selectedEvents' => $settings['events'],
            'destinationSet' => null !== $settings['destination'],
            'secretSet' => null !== $settings['secret'],
            'events' => OutboundWebhookSettings::EVENTS,
            'deliveries' => $this->deliveries->recent(),
            'tokenId' => self::TOKEN_ID,
            'error' => $error,
            'saved' => $saved,
        ]), $status, ['Cache-Control' => 'no-store']);
    }
}
