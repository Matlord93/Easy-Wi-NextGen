<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Http\RequestActor;
use App\Module\Gameserver\Application\GameserverStorageDiagnostics;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

#[Route('/admin/settings/gameserver')]
final readonly class AdminGameserverStorageDiagnosticsController
{
    private const array PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store', 'Vary' => 'HX-Request'];

    /** @psalm-api Symfony constructs this route controller. */
    public function __construct(
        private GameserverStorageDiagnostics $diagnostics,
        private CsrfTokenManagerInterface $csrfTokens,
        private UrlGeneratorInterface $urls,
        private Environment $twig,
    ) {
    }

    #[Route('/storage-check', name: 'admin_settings_gameserver_storage_check', methods: ['POST'])]
    public function start(Request $request): Response
    {
        $this->assertAdmin($request);
        if (!$this->csrfTokens->isTokenValid(new CsrfToken('gameserver_storage_diagnostics', $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException();
        }

        $target = $request->request->getString('target');
        $fields = strlen($target) <= 32_768 ? JsonMap::strings(JsonMap::decode($target)) : [];
        try {
            $job = $this->diagnostics->queue($fields['node'] ?? '', $fields['path'] ?? '');
        } catch (\DomainException $error) {
            $status = in_array($error->getMessage(), ['target', 'path'], true) ? Response::HTTP_BAD_REQUEST : Response::HTTP_CONFLICT;

            return new Response($this->twig->render('admin/settings/gameserver_storage_result.html.twig', [
                'storageProbeRequested' => false,
                'storageProbeResult' => null,
                'storageProbeError' => $error->getMessage(),
            ]), $status, self::PRIVATE_HEADERS);
        }

        return new RedirectResponse($this->urls->generate('admin_settings', [
            'tab' => 'gameserver',
            'storage_probe' => $job->getId(),
            '_fragment' => 'storage-check',
        ]), Response::HTTP_SEE_OTHER, self::PRIVATE_HEADERS);
    }

    #[Route('/storage-check/{id}', name: 'admin_settings_gameserver_storage_result', requirements: ['id' => '[a-f0-9]{32}'], methods: ['GET'])]
    public function result(Request $request, string $id): Response
    {
        $this->assertAdmin($request);

        $result = $this->diagnostics->result($id);
        $fragment = $request->headers->get('HX-Request') === 'true';
        $template = $fragment ? 'admin/settings/_gameserver_storage_result.html.twig' : 'admin/settings/gameserver_storage_result.html.twig';

        // A terminal fragment replaces the poller even after its job has expired.
        return new Response($this->twig->render($template, [
            'storageProbeRequested' => true,
            'storageProbeResult' => $result,
        ]), !$fragment && $result === null ? Response::HTTP_NOT_FOUND : Response::HTTP_OK, self::PRIVATE_HEADERS);
    }

    #[Route('/storage-guide', name: 'admin_settings_gameserver_storage_guide', methods: ['GET'])]
    public function guide(Request $request): Response
    {
        $this->assertAdmin($request);

        return new Response($this->twig->render('admin/settings/gameserver_storage_guide.html.twig'), headers: self::PRIVATE_HEADERS);
    }

    private function assertAdmin(Request $request): void
    {
        if (RequestActor::user($request)?->isAdmin() !== true) {
            throw new AccessDeniedHttpException();
        }
    }
}
