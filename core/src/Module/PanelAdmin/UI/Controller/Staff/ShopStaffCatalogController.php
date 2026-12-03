<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Staff;

use App\Infrastructure\Http\RequestActor;
use App\Module\Cms\Application\CmsSiteResolver;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\Billing\BillingAmount;
use App\Module\Core\Application\Billing\PaymentSettings;
use App\Module\Core\Application\Shop\ShopStaffAccess;
use App\Module\Core\Attribute\RequiresModule;
use App\Module\Core\Domain\Entity\ShopProduct;
use App\Module\Core\Domain\Enum\Permission;
use App\Repository\EntityQueryResult;
use App\Repository\ShopProductRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

#[RequiresModule('shop')]
final readonly class ShopStaffCatalogController
{
    public function __construct(
        private CmsSiteResolver $sites,
        private ShopStaffAccess $access,
        private ShopProductRepository $products,
        private PaymentSettings $payments,
        private EntityManagerInterface $em,
        private AuditLoggerInterface $audit,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private Environment $twig,
    ) {
    }

    #[Route('/staff/shop', name: 'shop_staff_catalog', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = RequestActor::user($request);
        $site = $this->sites->resolve($request);
        $siteId = $site?->getId();
        $permission = $actor !== null && $siteId !== null ? $this->access->permissionFor($actor, $siteId) : null;
        if ($permission === null || $siteId === null) {
            throw new AccessDeniedHttpException();
        }

        $page = max(1, min(4000, $request->query->getInt('page', 1)));
        $products = EntityQueryResult::all($this->products->createQueryBuilder('product')
            ->addSelect('category')->join('product.category', 'category')
            ->where('product.siteId = :site AND category.siteId = :site')->setParameter('site', $siteId)
            ->orderBy('product.name', 'ASC')->addOrderBy('product.id', 'ASC')
            ->setFirstResult(($page - 1) * 24)->setMaxResults(25)->getQuery(), ShopProduct::class);

        return new Response($this->twig->render('staff/shop/index.html.twig', [
            'site' => $site,
            'products' => array_slice($products, 0, 24),
            'page' => $page,
            'more' => count($products) > 24,
            'canEdit' => $permission === Permission::ShopManage,
            'currency' => $this->payments->publicSettings()['currency'],
        ]), headers: ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/staff/shop/{id<\d+>}/edit', name: 'shop_staff_catalog_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, int $id): Response
    {
        $actor = RequestActor::user($request);
        $siteId = $this->sites->resolve($request)?->getId();
        if ($actor === null || $siteId === null || $this->access->permissionFor($actor, $siteId) !== Permission::ShopManage) {
            throw new AccessDeniedHttpException();
        }
        $product = $this->products->find($id);
        if ($product === null || $product->getSiteId() !== $siteId || $product->getCategory()->getSiteId() !== $siteId) {
            throw new NotFoundHttpException();
        }

        $form = ['name' => $product->getName(), 'description' => $product->getDescription(), 'price' => number_format($product->getPriceMonthlyCents() / 100, 2, '.', '')];
        $tokenId = 'staff-catalog-product-'.$id;
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->csrf->isTokenValid(new CsrfToken($tokenId, $request->request->getString('_token')))) {
                throw new AccessDeniedHttpException();
            }
            $form = [
                'name' => trim($request->request->getString('name')),
                'description' => trim($request->request->getString('description')),
                'price' => trim($request->request->getString('price')),
            ];
            try {
                $price = BillingAmount::parse($form['price']);
                if ($form['name'] === '' || mb_strlen($form['name']) > 160 || mb_strlen($form['description']) > 10000 || $price > 10_000_000) {
                    throw new \InvalidArgumentException('shop_staff_product_invalid');
                }
                return $this->em->wrapInTransaction(function () use ($actor, $product, $siteId, $id, $form, $price): RedirectResponse {
                    $this->em->refresh($actor, LockMode::PESSIMISTIC_READ);
                    if ($this->access->permissionFor($actor, $siteId) !== Permission::ShopManage) {
                        throw new AccessDeniedHttpException();
                    }
                    $this->em->refresh($product, LockMode::PESSIMISTIC_WRITE);
                    if ($product->getSiteId() !== $siteId || $product->getCategory()->getSiteId() !== $siteId) {
                        throw new NotFoundHttpException();
                    }
                    $product->setName($form['name']);
                    $product->setDescription($form['description']);
                    $product->setPriceMonthlyCents($price);
                    $this->audit->log($actor, 'shop.staff_product.updated', ['site_id' => $siteId, 'product_id' => $id]);

                    return new RedirectResponse('/staff/shop/'.$id.'/edit?saved=1', Response::HTTP_SEE_OTHER);
                });
            } catch (\InvalidArgumentException) {
                $error = $this->translator->trans('shop_staff_product_invalid', domain: 'portal');
            }
        }

        return new Response($this->twig->render('staff/shop/edit.html.twig', [
            'product' => $product,
            'form' => $form,
            'tokenId' => $tokenId,
            'error' => $error,
            'saved' => $request->query->getBoolean('saved'),
            'currency' => $this->payments->publicSettings()['currency'],
        ]), $error === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY, ['Cache-Control' => 'private, no-store']);
    }
}
