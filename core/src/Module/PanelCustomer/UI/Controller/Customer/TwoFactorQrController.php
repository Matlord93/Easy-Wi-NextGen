<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\UI\Controller\Customer;

use App\Infrastructure\Http\RequestActor;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\QrCodeService;
use App\Module\Core\Application\SecretsCryptoInterface;
use App\Module\Core\Application\TwoFactorService;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class TwoFactorQrController
{
    public function __construct(
        private readonly TwoFactorService $twoFactorService,
        private readonly AppSettingsServiceInterface $settings,
        private readonly SecretsCryptoInterface $secretsCrypto,
        private readonly QrCodeService $qrCodeService,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/2fa/qr', name: 'user_2fa_qr', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $user = RequestActor::user($request);
        if (!$user instanceof User) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        if ($user->getType() === UserType::AdminStaff && $user->isTotpEnabled()) {
            return new Response($this->translator->trans('error_not_found'), Response::HTTP_NOT_FOUND, ['Cache-Control' => 'private, no-store']);
        }

        try {
            $secret = $user->getTotpSecret($this->secretsCrypto);
        } catch (\Throwable) {
            return new Response($this->translator->trans('error_not_found'), Response::HTTP_NOT_FOUND);
        }

        if ($secret === null) {
            return new Response($this->translator->trans('error_not_found'), Response::HTTP_NOT_FOUND);
        }

        try {
            $otp = $this->twoFactorService->getOtpAuthUri($this->settings->getBrandingName(), $user->getEmail(), $secret);
            $image = $this->qrCodeService->renderImage($otp);
        } catch (\Throwable) {
            return new Response('Service unavailable.', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $response = new Response($image['content'], Response::HTTP_OK, ['Content-Type' => $image['mimeType']]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
