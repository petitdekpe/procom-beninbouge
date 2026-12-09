<?php

namespace App\Security;

use App\Entity\Role;
use App\Entity\User;
use App\Repository\RoleRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Calcule les permissions d'un utilisateur : l'union des permissions des
 * rôles qu'il porte (App\Entity\Role), plus celles qui lui sont accordées
 * à titre individuel, moins celles qui lui sont retirées (le retrait prime).
 * ROLE_ADMIN a tout, quoi qu'il arrive. Les rôles sont lus une seule fois
 * par requête.
 */
final class PermissionChecker implements ResetInterface
{
    /** @var array<string, list<string>>|null code du rôle => permissions */
    private ?array $rolePermissions = null;

    public function __construct(
        private RoleRepository $roleRepository,
    ) {
    }

    /**
     * @return list<string>
     */
    public function permissionsOf(User $user): array
    {
        $roleCodes = $user->getRoles();
        $permissions = $this->permissionsForRoles($roleCodes);

        if (\in_array(Role::ADMIN, $roleCodes, true) || !$user->hasPermissionOverrides()) {
            return $permissions;
        }

        $permissions = array_merge($permissions, $user->getExtraPermissions());

        return array_values(array_diff(array_unique($permissions), $user->getDeniedPermissions()));
    }

    /**
     * @param list<string> $roleCodes
     *
     * @return list<string>
     */
    public function permissionsForRoles(array $roleCodes): array
    {
        if (\in_array(Role::ADMIN, $roleCodes, true)) {
            return Permission::values();
        }

        $map = $this->map();
        $permissions = [];
        foreach ($roleCodes as $code) {
            foreach ($map[$code] ?? [] as $permission) {
                $permissions[$permission] = true;
            }
        }

        return array_keys($permissions);
    }

    public function has(User $user, string $permission): bool
    {
        $permissions = $this->permissionsOf($user);

        if (Permission::ADMIN_ACCESS === $permission) {
            return [] !== $permissions;
        }

        return \in_array($permission, $permissions, true);
    }

    public function reset(): void
    {
        $this->rolePermissions = null;
    }

    /**
     * @return array<string, list<string>>
     */
    private function map(): array
    {
        if (null === $this->rolePermissions) {
            $this->rolePermissions = [];
            foreach ($this->roleRepository->findAll() as $role) {
                $this->rolePermissions[(string) $role->getCode()] = $role->getPermissions();
            }
        }

        return $this->rolePermissions;
    }
}
