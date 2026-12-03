<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\PanelAdmin\Application\AdminPermissionGroups;
use App\Repository\UserRepositoryInterface;
use App\Security\AdminGroupPolicy;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

#[Route('/admin/permission-groups')]
final readonly class AdminPermissionGroupController
{
    private const array CACHE_HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private AdminPermissionGroups $groups,
        private UserRepositoryInterface $users,
        private CsrfTokenManagerInterface $csrf,
        private UrlGeneratorInterface $urls,
        private Environment $twig,
    ) {
    }

    #[Route('', name: 'admin_permission_groups', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->requireSuperadmin($request);
        $notice = match ($request->query->all()['saved'] ?? null) {
            'created' => 'group_created',
            'updated' => 'group_updated',
            'deleted' => 'group_deleted',
            'assigned' => 'membership_updated',
            default => null,
        };

        return $this->render(notice: $notice);
    }

    #[Route('', name: 'admin_permission_groups_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        return $this->writeGroup($request, null, 'admin-permission-group-create', 'created');
    }

    #[Route('/{id<[1-9][0-9]{0,9}>}/edit', name: 'admin_permission_groups_update', methods: ['POST'])]
    public function update(Request $request, int $id): Response
    {
        return $this->writeGroup($request, $id, 'admin-permission-group-edit-'.$id, 'updated');
    }

    #[Route('/{id<[1-9][0-9]{0,9}>}/delete', name: 'admin_permission_groups_delete', methods: ['POST'])]
    public function delete(Request $request, int $id): Response
    {
        $actor = $this->requireSuperadmin($request);
        if (!$this->hasValidToken($request, 'admin-permission-group-delete-'.$id)) {
            return $this->render('invalid_token', status: Response::HTTP_FORBIDDEN);
        }

        try {
            $this->groups->deleteGroup($actor, $id);
        } catch (\DomainException $exception) {
            return $this->render($this->errorKey($exception), status: Response::HTTP_BAD_REQUEST);
        }

        return $this->redirect('deleted', 'permission-groups');
    }

    #[Route('/staff/{id<[1-9][0-9]{0,9}>}', name: 'admin_permission_groups_assign', methods: ['POST'])]
    public function assign(Request $request, int $id): Response
    {
        $actor = $this->requireSuperadmin($request);
        if (!$this->hasValidToken($request, 'admin-permission-group-assign-'.$id)) {
            return $this->render('invalid_token', status: Response::HTTP_FORBIDDEN);
        }

        $submitted = $request->request->all()['group_ids'] ?? [];
        if (!is_array($submitted) || !array_is_list($submitted)) {
            return $this->render('invalid_membership', status: Response::HTTP_BAD_REQUEST);
        }

        $groupIds = [];
        /** @var mixed $value */
        foreach ($submitted as $value) {
            $groupId = is_string($value) || is_int($value)
                ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2_147_483_647]])
                : false;
            if ($groupId === false) {
                return $this->render('invalid_membership', status: Response::HTTP_BAD_REQUEST);
            }
            $groupIds[] = $groupId;
        }

        try {
            $this->groups->setMemberships($actor, $id, $groupIds);
        } catch (\DomainException $exception) {
            return $this->render($this->errorKey($exception), status: Response::HTTP_BAD_REQUEST);
        }

        return $this->redirect('assigned', 'permission-members');
    }

    private function writeGroup(Request $request, ?int $id, string $tokenId, string $notice): Response
    {
        $actor = $this->requireSuperadmin($request);
        if (!$this->hasValidToken($request, $tokenId)) {
            return $this->render('invalid_token', status: Response::HTTP_FORBIDDEN);
        }

        $form = $request->request->all();
        $name = $form['name'] ?? '';
        $submitted = $form['permissions'] ?? [];
        $selected = is_array($submitted) ? array_values(array_filter($submitted, 'is_string')) : [];
        $formValues = [
            'id' => $id,
            'name' => is_string($name) ? mb_substr($name, 0, 100) : '',
            'permissions' => $selected,
        ];
        if (!is_string($name)) {
            return $this->render('invalid_group_name', groupForm: $formValues, status: Response::HTTP_BAD_REQUEST);
        }
        if (!is_array($submitted) || !array_is_list($submitted) || count($selected) !== count($submitted)) {
            return $this->render('invalid_permissions', groupForm: $formValues, status: Response::HTTP_BAD_REQUEST);
        }

        $available = AdminGroupPolicy::permissions();
        $permissions = [];
        foreach ($selected as $value) {
            $permission = Permission::tryFrom($value);
            if ($permission === null || !in_array($permission, $available, true)) {
                return $this->render('invalid_permissions', groupForm: $formValues, status: Response::HTTP_BAD_REQUEST);
            }
            $permissions[] = $permission;
        }

        try {
            $this->groups->saveGroup($actor, $id, $name, $permissions);
        } catch (\DomainException $exception) {
            return $this->render($this->errorKey($exception), groupForm: $formValues, status: Response::HTTP_BAD_REQUEST);
        }

        return $this->redirect($notice, 'permission-groups');
    }

    private function requireSuperadmin(Request $request): User
    {
        $actor = RequestActor::user($request);
        if ($actor === null || $actor->getType() !== UserType::Superadmin) {
            throw new AccessDeniedHttpException();
        }

        return $actor;
    }

    private function hasValidToken(Request $request, string $tokenId): bool
    {
        /** @var mixed $value */
        $value = $request->request->all()['_token'] ?? null;

        return is_string($value) && $this->csrf->isTokenValid(new CsrfToken($tokenId, $value));
    }

    private function errorKey(\DomainException $exception): string
    {
        return match ($exception->getMessage()) {
            'invalid_group_name', 'duplicate_group', 'group_not_found',
            'invalid_permissions', 'staff_not_found', 'invalid_membership' => $exception->getMessage(),
            default => throw $exception,
        };
    }

    private function redirect(string $notice, string $anchor): Response
    {
        $url = $this->urls->generate('admin_permission_groups', ['saved' => $notice, '_fragment' => $anchor]);

        return new RedirectResponse($url, Response::HTTP_SEE_OTHER, self::CACHE_HEADERS);
    }

    /** @param array{id: ?int, name: string, permissions: list<string>}|null $groupForm */
    private function render(
        ?string $error = null,
        ?string $notice = null,
        ?array $groupForm = null,
        int $status = Response::HTTP_OK,
    ): Response {
        return new Response($this->twig->render('admin/permission-groups/index.html.twig', [
            'groups' => $this->groups->groups(),
            'memberships' => $this->groups->memberships(),
            'staff' => $this->users->findBy(['type' => UserType::AdminStaff->value], ['email' => 'ASC']),
            'availablePermissionGroups' => AdminGroupPolicy::permissionGroups(),
            'groupForm' => $groupForm,
            'error' => $error,
            'notice' => $notice,
        ]), $status, self::CACHE_HEADERS);
    }
}
