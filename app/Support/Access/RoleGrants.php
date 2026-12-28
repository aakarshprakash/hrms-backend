<?php

namespace App\Support\Access;

use App\Models\Role;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

/**
 * Who may hand out which role, and so who may manage whom. The rule is rank:
 * below the Company Owner, a user grants (and manages people holding) only
 * roles strictly below their own highest rank (Roles::RANK). Permissions
 * still gate the action itself (users.manage, roles.manage).
 *
 * Custom roles carry arbitrary permissions, so when either side is a custom
 * role the old escalation guard also applies: the role's permissions must be
 * a subset of the actor's and its data scope no broader.
 */
final class RoleGrants
{
    public static function canGrant(User $actor, Role $role): bool
    {
        if ($role->name === Roles::SUPER_ADMIN) {
            return false;
        }

        if ($actor->isTenantAdmin() || $actor->isPlatformAdmin()) {
            return true;
        }

        if (self::rankOfRole($role) >= self::rankOf($actor)) {
            return false;
        }

        // Built-in to built-in: rank alone decides (so a Manager may manage HR).
        if (Roles::isSystem($role->name) && Roles::isSystem(self::topRole($actor)?->name ?? '')) {
            return true;
        }

        if (Roles::SCOPE_RANK[$role->effectiveDataScope()] > Roles::SCOPE_RANK[$actor->dataScope()]) {
            return false;
        }

        $actorPermissions = $actor->getAllPermissions()->pluck('name')->all();

        return empty(array_diff($role->permissions->pluck('name')->all(), $actorPermissions));
    }

    public static function rankOfRole(Role $role): int
    {
        return Roles::RANK[$role->name]
            ?? Roles::customRank($role->effectiveDataScope(), $role->permissions->pluck('name')->all());
    }

    /** The user's highest rank; 0 with no role. */
    public static function rankOf(User $user): int
    {
        if ($user->isPlatformAdmin()) {
            return PHP_INT_MAX;
        }

        $top = self::topRole($user);

        return $top ? self::rankOfRole($top) : 0;
    }

    private static function topRole(User $user): ?Role
    {
        return $user->roles->sortByDesc(fn (Role $role) => self::rankOfRole($role))->first();
    }

    /** The named role if it exists for this tenant and $actor may grant it; aborts otherwise. */
    public static function assignable(User $actor, string $name): Role
    {
        $role = Role::availableTo(app(TenantContext::class)->id())->where('name', $name)->first();

        abort_unless($role, 422, 'That role is not available.');
        abort_unless(self::canGrant($actor, $role), 403, 'You cannot grant a role with more access than your own.');

        return $role;
    }
}
