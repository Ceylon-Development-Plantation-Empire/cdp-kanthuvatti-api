<?php

namespace App\Services\Access;

use App\Exceptions\BusinessException;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;

/**
 * Stops privilege escalation: nobody can hand out more than they hold.
 */
class RoleGuard
{
    public function assertCanAssignRole(?User $actor, ?string $roleName): void
    {
        if ($roleName === null || $actor?->hasRole('Super Admin')) {
            return;
        }

        $role = Role::where('name', $roleName)->where('guard_name', 'api')->with('permissions')->first();

        $allowed = $actor !== null
            && $roleName !== 'Super Admin'
            && ($role === null || $role->permissions->every(fn ($p) => $actor->checkPermissionTo($p->name)));

        if (! $allowed) {
            throw new BusinessException('You cannot assign a role with more access than your own', 403);
        }
    }

    /**
     * Nobody can add a permission they do not hold to any role, whether or not they hold that role.
     * Permissions the role already has may stay.
     *
     * @param  array<int, int|string>  $permissionIds
     */
    public function assertCanGrant(?User $actor, ?\Spatie\Permission\Models\Role $role, array $permissionIds): void
    {
        if ($actor?->hasRole('Super Admin')) {
            return;
        }

        $existing = $role?->permissions()->pluck('name') ?? collect();
        $added = Permission::whereIn('id', $permissionIds)->pluck('name')->diff($existing);

        if (! $added->every(fn ($name) => (bool) $actor?->checkPermissionTo($name))) {
            throw new BusinessException('You cannot grant a permission you do not have', 403);
        }
    }

    public function assertCanManage(?User $actor, User $target): void
    {
        if ($target->hasRole('Super Admin') && ! $actor?->hasRole('Super Admin')) {
            throw new BusinessException('Only Super Admin can manage a Super Admin', 403);
        }
    }
}
