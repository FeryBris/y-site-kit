<?php

namespace YSiteKit\Access;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use YSiteKit\Superadmin;

/**
 * Roles on the user model (`user_roles`). A superadmin has every role and
 * permission (hasRole, hasPermission); hasAssignedRole asks only what's
 * assigned - for roles saying who someone is (therapist, member). Nobody
 * grants what they don't hold themselves (holdsAllPermissions, canManageUser).
 */
trait HasRoles
{
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Access::roleModel(), 'user_roles', 'user_id', 'role_id');
    }

    public function hasRole(string $role): bool
    {
        return Superadmin::is($this) || $this->hasAssignedRole($role);
    }

    public function hasAssignedRole(string $role): bool
    {
        return $this->roles->contains('name', $role);
    }

    /** @param  list<string>  $roles */
    public function hasAnyRole(array $roles): bool
    {
        return Superadmin::is($this) || $this->roles->whereIn('name', $roles)->isNotEmpty();
    }

    public function hasPermission(string $permission): bool
    {
        return Superadmin::is($this) || in_array($permission, $this->permissionNames(), true);
    }

    /** May enter the admin: a superadmin, or a role with `access-admin` (Access::ENTRY). */
    public function canEnterAdmin(): bool
    {
        return $this->hasPermission(Access::ENTRY);
    }

    /** Holds at least one permission (also website-only ones) - not the admin's entry: canEnterAdmin(). */
    public function hasAnyPermission(): bool
    {
        return Superadmin::is($this) || $this->permissionNames() !== [];
    }

    /** @return list<string> */
    public function permissionNames(): array
    {
        $this->loadMissing('roles.permissions');

        return $this->roles
            ->flatMap(fn ($role) => $role->permissions->pluck('name'))
            ->unique()
            ->values()
            ->all();
    }

    /** @param  iterable<string>  $permissions */
    public function holdsAllPermissions(iterable $permissions): bool
    {
        if (Superadmin::is($this)) {
            return true;
        }

        $held = $this->permissionNames();
        foreach ($permissions as $permission) {
            if (! in_array($permission, $held, true)) {
                return false;
            }
        }

        return true;
    }

    /** A superadmin is touched only by superadmins; nobody manages someone holding more than they do. */
    public function canManageUser(self $other): bool
    {
        if (Superadmin::is($this)) {
            return true;
        }

        return ! Superadmin::is($other) && $this->holdsAllPermissions($other->permissionNames());
    }

    public function assignRole(string $role): void
    {
        $this->roles()->syncWithoutDetaching(Access::roleModel()::query()->where('name', $role)->firstOrFail()->id);
        $this->unsetRelation('roles');
        $this->rolesChanged();
    }

    public function removeRole(string $role): void
    {
        $this->roles()->detach(Access::roleModel()::query()->where('name', $role)->firstOrFail()->id);
        $this->unsetRelation('roles');
    }

    /** @param  list<string>  $roles */
    public function syncRoles(array $roles): void
    {
        $ids = Access::roleModel()::query()->whereIn('name', $roles)->pluck('id', 'name');
        $unknown = array_diff($roles, $ids->keys()->all());
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown role(s): '.implode(', ', $unknown));
        }

        $this->roles()->sync($ids->values());
        $this->unsetRelation('roles');
        $this->rolesChanged();
    }

    /** After roles were added - the model may react (e.g. a therapist gets a profile). */
    protected function rolesChanged(): void {}

    /** Superadmins and everyone whose role has the permission. */
    public function scopeWithPermission(Builder $query, string $permission): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('is_superadmin', true)
            ->orWhereHas('roles.permissions', fn (Builder $query) => $query->where('name', $permission)));
    }
}
