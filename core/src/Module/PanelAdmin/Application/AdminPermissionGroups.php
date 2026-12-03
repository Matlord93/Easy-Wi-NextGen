<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\Application;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Domain\Entity\AccessRole;
use App\Module\Core\Domain\Entity\AccessRoleAssignment;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\Permission;
use App\Module\Core\Domain\Enum\UserType;
use App\Repository\AccessRoleRepository;
use App\Repository\EntityQueryResult;
use App\Security\AdminGroupPolicy;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final readonly class AdminPermissionGroups
{
    // Website-scoped Shop roles always reference a persisted site with a positive ID.
    private const int PANEL_SCOPE = 0;

    public function __construct(
        private AccessRoleRepository $roles,
        private EntityManagerInterface $em,
        private AuditLoggerInterface $audit,
    ) {
    }

    /** @return list<AccessRole> */
    public function groups(): array
    {
        return $this->roles->findBy(['siteId' => self::PANEL_SCOPE], ['name' => 'ASC']);
    }

    /** @return array<int, list<int>> */
    public function memberships(): array
    {
        $memberships = [];
        foreach ($this->staffAssignments() as $assignment) {
            $userId = $assignment->getUser()->getId();
            $groupId = $assignment->getRole()->getId();
            if ($userId !== null && $groupId !== null) {
                $memberships[$userId][] = $groupId;
            }
        }

        return $memberships;
    }

    /** @return list<User> */
    public function ticketStaff(): array
    {
        $staff = [];
        foreach ($this->staffAssignments() as $assignment) {
            $role = $assignment->getRole();
            if ($role->grants(Permission::TicketsRead) || $role->grants(Permission::TicketsReply) || $role->grants(Permission::TicketsStatus)) {
                $user = $assignment->getUser();
                $id = $user->getId();
                if ($id !== null) {
                    $staff[$id] = $user;
                }
            }
        }

        return array_values($staff);
    }

    public function canReadTickets(User $user): bool
    {
        return $user->isAdmin() || AdminGroupPolicy::canReadTickets($this->permissionsFor($user));
    }

    /** @return list<Permission> */
    public function permissionsFor(User $user): array
    {
        if ($user->getType() !== UserType::AdminStaff || $user->getId() === null) {
            return [];
        }

        $grants = [];
        $catalog = AdminGroupPolicy::permissions();
        foreach ($this->userAssignments($user) as $assignment) {
            foreach ($catalog as $permission) {
                if ($assignment->getRole()->grants($permission)) {
                    $grants[$permission->value] = $permission;
                }
            }
        }

        return array_values($grants);
    }

    /** @param list<Permission> $permissions */
    public function saveGroup(User $actor, ?int $groupId, string $name, array $permissions): void
    {
        $this->requireSuperadmin($actor);
        $name = trim($name);
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 100 || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $name) !== 0) {
            throw new \DomainException('invalid_group_name');
        }
        foreach ($permissions as $permission) {
            if (!in_array($permission, AdminGroupPolicy::permissions(), true)) {
                throw new \DomainException('invalid_permissions');
            }
        }
        $sameName = $this->roles->findOneBy(['siteId' => self::PANEL_SCOPE, 'name' => $name]);
        if ($sameName !== null && $sameName->getId() !== $groupId) {
            throw new \DomainException('duplicate_group');
        }

        try {
            $this->em->getConnection()->transactional(function () use ($actor, $groupId, $name, $permissions): void {
                if ($groupId === null) {
                    $saved = new AccessRole(self::PANEL_SCOPE, $name, $permissions);
                    $this->em->persist($saved);
                    $this->em->flush();
                } else {
                    $saved = $this->lockGroup($groupId);
                    $saved->setName($name);
                    $saved->setPermissions($permissions);
                }
                $this->audit->log($actor, 'admin.permissions.group_saved', [
                    'group_id' => $saved->getId(),
                    'name' => $name,
                    'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $saved->getPermissions()),
                ]);
                $this->em->flush();
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw new \DomainException('duplicate_group', previous: $exception);
        }
    }

    /** @param list<int> $groupIds */
    public function setMemberships(User $actor, int $userId, array $groupIds): void
    {
        $this->requireSuperadmin($actor);
        $groupIds = array_values(array_unique($groupIds));
        $this->em->getConnection()->transactional(function () use ($actor, $userId, $groupIds): void {
            $user = $this->em->find(User::class, $userId, LockMode::PESSIMISTIC_WRITE);
            if ($user === null || $user->getType() !== UserType::AdminStaff) {
                throw new \DomainException('staff_not_found');
            }
            $groups = $this->lockMembershipGroups($groupIds);
            $assigned = [];
            foreach ($this->userAssignments($user) as $assignment) {
                $groupId = $assignment->getRole()->getId();
                if (!in_array($groupId, $groupIds, true)) {
                    $this->em->remove($assignment);
                } else {
                    $assigned[$groupId] = true;
                }
            }
            foreach ($groups as $group) {
                if (!isset($assigned[$group->getId() ?? 0])) {
                    $this->em->persist(new AccessRoleAssignment($group, $user));
                }
            }
            $this->audit->log($actor, 'admin.permissions.memberships_changed', [
                'user_id' => $userId,
                'group_ids' => $groupIds,
            ]);
            $this->em->flush();
        });
    }

    public function deleteGroup(User $actor, int $groupId): void
    {
        $this->requireSuperadmin($actor);
        $this->em->getConnection()->transactional(function () use ($actor, $groupId): void {
            $group = $this->lockGroup($groupId);
            $this->audit->log($actor, 'admin.permissions.group_deleted', ['group_id' => $groupId, 'name' => $group->getName()]);
            $this->em->remove($group);
            $this->em->flush();
        });
    }

    public function clearAssignments(User $user): void
    {
        foreach ($this->userAssignments($user) as $assignment) {
            $this->em->remove($assignment);
        }
    }

    private function requireSuperadmin(User $actor): void
    {
        if ($actor->getType() !== UserType::Superadmin) {
            throw new \LogicException('Group management requires a superadmin.');
        }
    }

    private function lockGroup(int $id): AccessRole
    {
        $group = $this->em->find(AccessRole::class, $id, LockMode::PESSIMISTIC_WRITE);
        if ($group === null || $group->getSiteId() !== self::PANEL_SCOPE) {
            throw new \DomainException('group_not_found');
        }

        return $group;
    }

    /**
     * @param list<int> $ids
     * @return list<AccessRole>
     */
    private function lockMembershipGroups(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $query = $this->roles->createQueryBuilder('permissionGroup')
            ->where('permissionGroup.siteId = :scope')->setParameter('scope', self::PANEL_SCOPE)
            ->andWhere('permissionGroup.id IN (:ids)')->setParameter('ids', $ids)
            ->orderBy('permissionGroup.id', 'ASC')->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE);
        $groups = EntityQueryResult::all($query, AccessRole::class);
        if (count($groups) !== count($ids)) {
            throw new \DomainException('invalid_membership');
        }

        return $groups;
    }

    /** @return list<AccessRoleAssignment> */
    private function staffAssignments(): array
    {
        $query = $this->assignments()
            ->addSelect('staff')->join('assignment.user', 'staff')
            ->andWhere('staff.type = :staffType')->setParameter('staffType', UserType::AdminStaff->value);

        return EntityQueryResult::all($query->getQuery(), AccessRoleAssignment::class);
    }

    /** @return list<AccessRoleAssignment> */
    private function userAssignments(User $user): array
    {
        $userId = $user->getId();
        if ($userId === null) {
            return [];
        }
        $query = $this->assignments()
            ->andWhere('assignment.user = :user')->setParameter('user', $userId, Types::INTEGER);

        return EntityQueryResult::all($query->getQuery(), AccessRoleAssignment::class);
    }

    private function assignments(): QueryBuilder
    {
        return $this->em->getRepository(AccessRoleAssignment::class)->createQueryBuilder('assignment')
            ->addSelect('permissionGroup')->join('assignment.role', 'permissionGroup')
            ->where('permissionGroup.siteId = :scope')->setParameter('scope', self::PANEL_SCOPE);
    }
}
