<?php

declare(strict_types=1);

namespace App\Module\Core\Application\Shop;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\Site;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use App\Repository\AccessRoleRepository;
use App\Repository\EntityQueryResult;
use App\Repository\QueryParameter;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ShopStaffAccess
{
    private const string READER_ROLE = 'shop.catalog.reader';
    private const string EDITOR_ROLE = 'shop.catalog.editor';

    public function __construct(
        private EntityManagerInterface $em,
        private AccessRoleRepository $roles,
        private AuditLoggerInterface $audit,
    ) {
    }

    public function permissionFor(User $user, int $siteId): ?Permission
    {
        $id = $user->getId();
        if ($user->getType() !== UserType::ShopStaff || $id === null) {
            return null;
        }

        return $this->permissionsByUser($this->assignments($siteId, $user))[$id] ?? null;
    }

    /** @return array<int, Permission> */
    public function listPermissions(int $siteId): array
    {
        return $this->permissionsByUser($this->assignments($siteId, null));
    }

    public function setPermission(User $actor, Site $site, User $user, ?Permission $permission): void
    {
        $siteId = $site->getId();
        if ($actor->getType() !== UserType::Superadmin || $user->getType() !== UserType::ShopStaff || $siteId === null || $user->getId() === null) {
            throw new \InvalidArgumentException('Invalid catalog access assignment.');
        }
        $roleName = match ($permission) {
            Permission::ShopRead => self::READER_ROLE,
            Permission::ShopManage => self::EDITOR_ROLE,
            null => null,
            default => throw new \InvalidArgumentException('Invalid catalog permission.'),
        };

        $this->em->wrapInTransaction(function () use ($actor, $site, $siteId, $user, $permission, $roleName): void {
            $this->em->lock($site, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($user, LockMode::PESSIMISTIC_WRITE);
            if ($user->getType() !== UserType::ShopStaff) {
                throw new \InvalidArgumentException('Invalid catalog access assignment.');
            }
            $selectedRole = null;
            if ($permission !== null && $roleName !== null) {
                $selectedRole = $this->roles->findOneBy(['siteId' => $siteId, 'name' => $roleName]);
                if ($selectedRole === null) {
                    $selectedRole = new AccessRole($siteId, $roleName, [$permission]);
                    $this->em->persist($selectedRole);
                } else {
                    $selectedRole->setPermissions([$permission]);
                }
            }

            $alreadyAssigned = false;
            foreach ($this->assignments($siteId, $user) as $assignment) {
                if ($assignment->getRole() === $selectedRole) {
                    $alreadyAssigned = true;
                } else {
                    $this->em->remove($assignment);
                }
            }
            if ($selectedRole !== null && !$alreadyAssigned) {
                $this->em->persist(new AccessRoleAssignment($selectedRole, $user));
            }
            $this->audit->log($actor, 'shop.staff_access.changed', [
                'site_id' => $siteId,
                'user_id' => $user->getId(),
                'permission' => $permission?->value,
            ]);
        });
    }

    public function clearPermissions(User $user): void
    {
        foreach ($this->assignments(null, $user) as $assignment) {
            $this->em->remove($assignment);
        }
    }

    /** @return list<AccessRoleAssignment> */
    private function assignments(?int $siteId, ?User $user): array
    {
        $query = $this->em->getRepository(AccessRoleAssignment::class)->createQueryBuilder('assignment')
            ->addSelect('role', 'staff')->join('assignment.role', 'role')->join('assignment.user', 'staff')
            ->where('role.name IN (:roleNames)')->setParameter('roleNames', [self::READER_ROLE, self::EDITOR_ROLE]);
        if ($siteId !== null) {
            $query->andWhere('role.siteId = :site')->setParameter('site', $siteId);
        }
        if ($user !== null) {
            $query->andWhere('assignment.user = :staff')->setParameter('staff', QueryParameter::entityId($user->getId(), User::class));
        }

        return EntityQueryResult::all($query->getQuery(), AccessRoleAssignment::class);
    }

    /** @param list<AccessRoleAssignment> $assignments
     * @return array<int, Permission>
     */
    private function permissionsByUser(array $assignments): array
    {
        $permissions = [];
        foreach ($assignments as $assignment) {
            $user = $assignment->getUser();
            $id = $user->getId();
            if ($id === null || $user->getType() !== UserType::ShopStaff) {
                continue;
            }
            $role = $assignment->getRole();
            if ($role->getName() === self::EDITOR_ROLE && $role->grants(Permission::ShopManage)) {
                $permissions[$id] = Permission::ShopManage;
            } elseif (!isset($permissions[$id]) && $role->getName() === self::READER_ROLE && $role->grants(Permission::ShopRead)) {
                $permissions[$id] = Permission::ShopRead;
            }
        }

        return $permissions;
    }
}
