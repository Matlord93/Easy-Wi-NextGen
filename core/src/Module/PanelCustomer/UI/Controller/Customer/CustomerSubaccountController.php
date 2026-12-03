<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\UI\Controller\Customer;

use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Http\FlashMessages;
use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Domain\Entity\User;
use App\Module\PanelCustomer\Application\CustomerSubaccountPermission;
use App\Module\PanelCustomer\Application\CustomerSubaccounts;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

#[Route('/customer/subaccounts')]
final readonly class CustomerSubaccountController
{
    private const array PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private CustomerSubaccounts $subaccounts,
        private CsrfTokenManagerInterface $csrfTokens,
        private UrlGeneratorInterface $urls,
        private Environment $twig,
    ) {
    }

    #[Route('', name: 'customer_subaccounts', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->render($this->requireOwner($request));
    }

    #[Route('', name: 'customer_subaccounts_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $owner = $this->requireOwner($request);
        $form = $this->validatedForm($request, 'customer_subaccounts_create');
        $fields = JsonMap::strings($form);
        $email = $fields['email'] ?? '';
        $name = $fields['name'] ?? '';
        $permissions = [];

        try {
            $permissions = self::permissions($form);
            $subaccount = $this->subaccounts->create($owner, $email, $name, $fields['password'] ?? '', $permissions);
        } catch (\InvalidArgumentException $exception) {
            return $this->render($owner, [
                'error' => $exception->getMessage(),
                'create' => ['email' => $email, 'name' => $name, 'permissions' => $permissions],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->done($request, 'subaccounts_created', $subaccount->getId());
    }

    #[Route('/{id<\d+>}/update', name: 'customer_subaccounts_update', methods: ['POST'])]
    public function update(Request $request, int $id): Response
    {
        $owner = $this->requireOwner($request);
        $form = $this->validatedForm($request, 'customer_subaccounts_update_'.$id);
        $permissions = [];
        $enabled = ($form['enabled'] ?? '') === '1';

        try {
            $permissions = self::permissions($form);
            $this->subaccounts->update($owner, $id, $permissions, $enabled);
        } catch (\InvalidArgumentException $exception) {
            return $this->render($owner, [
                'error' => $exception->getMessage(),
                'editId' => $id,
                'edit' => ['permissions' => $permissions, 'enabled' => $enabled],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->done($request, 'subaccounts_updated', $id);
    }

    #[Route('/{id<\d+>}/password', name: 'customer_subaccounts_password', methods: ['POST'])]
    public function password(Request $request, int $id): Response
    {
        $owner = $this->requireOwner($request);
        $fields = JsonMap::strings($this->validatedForm($request, 'customer_subaccounts_password_'.$id));

        try {
            $this->subaccounts->resetPassword($owner, $id, $fields['password'] ?? '');
        } catch (\InvalidArgumentException $exception) {
            return $this->render($owner, [
                'error' => $exception->getMessage(),
                'editId' => $id,
                'passwordError' => true,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->done($request, 'subaccounts_password_changed', $id);
    }

    private function requireOwner(Request $request): User
    {
        $actor = RequestActor::user($request);
        if ($actor === null || !$actor->isCustomer() || !$actor->isCustomerAccessEnabled() || $actor->isCustomerSubaccount()) {
            throw new AccessDeniedHttpException();
        }

        return $actor;
    }

    /** @return array<array-key, mixed> */
    private function validatedForm(Request $request, string $tokenId): array
    {
        $form = $request->request->all();
        $token = $form['_token'] ?? '';
        if (!is_string($token) || !$this->csrfTokens->isTokenValid(new CsrfToken($tokenId, $token))) {
            throw new AccessDeniedHttpException();
        }

        return $form;
    }

    /** @param array<array-key, mixed> $form @return array<array-key, mixed> */
    private static function permissions(array $form): array
    {
        $permissions = $form['permissions'] ?? [];
        if (!is_array($permissions)) {
            throw new \InvalidArgumentException('subaccounts_error_permission');
        }

        return $permissions;
    }

    /** @param array<string, mixed> $context */
    private function render(User $owner, array $context = [], int $status = Response::HTTP_OK): Response
    {
        $groups = [];
        foreach (CustomerSubaccountPermission::cases() as $permission) {
            $groups[$permission->group()][] = $permission->value;
        }

        return new Response($this->twig->render('customer/subaccounts/index.html.twig', $context + [
            'activeNav' => 'subaccounts',
            'accounts' => $this->subaccounts->list($owner),
            'permissionGroups' => $groups,
        ]), $status, self::PRIVATE_HEADERS);
    }

    private function done(Request $request, string $message, ?int $id = null): RedirectResponse
    {
        FlashMessages::add($request, 'customer_subaccounts_success', $message);
        $target = $this->urls->generate('customer_subaccounts', $id === null ? [] : ['_fragment' => 'subaccount-'.$id]);

        return new RedirectResponse($target, Response::HTTP_SEE_OTHER, self::PRIVATE_HEADERS);
    }
}
