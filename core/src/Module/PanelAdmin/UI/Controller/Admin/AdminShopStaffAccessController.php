<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Http\RequestActor;
use App\Module\Cms\Application\CmsSiteResolver;
use App\Module\Core\Application\Shop\ShopStaffAccess;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use App\Repository\UserRepositoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

final readonly class AdminShopStaffAccessController
{
    public function __construct(
        private CmsSiteResolver $sites,
        private UserRepositoryInterface $users,
        private ShopStaffAccess $access,
        private CsrfTokenManagerInterface $csrf,
        private Environment $twig,
    ) {
    }

    #[Route('/admin/shop/catalog-access', name: 'admin_shop_catalog_access', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $actor = RequestActor::user($request);
        if ($actor === null || $actor->getType() !== UserType::Superadmin) {
            throw new AccessDeniedHttpException();
        }
        $site = $this->sites->resolve($request);
        $siteId = $site?->getId();
        if ($site === null || $siteId === null) {
            throw new NotFoundHttpException();
        }
        $tokenId = 'shop-catalog-access-'.$siteId;
        if ($request->isMethod('POST')) {
            if (!$this->csrf->isTokenValid(new CsrfToken($tokenId, $request->request->getString('_token')))) {
                throw new AccessDeniedHttpException();
            }
            $user = $this->users->find($request->request->getInt('user_id'));
            if ($user === null || $user->getType() !== UserType::ShopStaff) {
                throw new NotFoundHttpException();
            }
            $choice = $request->request->getString('permission');
            $permission = Permission::tryFrom($choice);
            if ($choice !== 'none' && $permission !== Permission::ShopRead && $permission !== Permission::ShopManage) {
                return new Response('Invalid catalog permission.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->access->setPermission($actor, $site, $user, $permission);

            return new RedirectResponse('/admin/shop/catalog-access?saved=1', Response::HTTP_SEE_OTHER);
        }

        return new Response($this->twig->render('admin/shop/catalog-access.html.twig', [
            'activeNav' => 'shop-products',
            'site' => $site,
            'staff' => $this->users->findBy(['type' => UserType::ShopStaff->value], ['email' => 'ASC']),
            'permissions' => $this->access->listPermissions($siteId),
            'tokenId' => $tokenId,
            'saved' => $request->query->getBoolean('saved'),
        ]), headers: ['Cache-Control' => 'private, no-store']);
    }
}
