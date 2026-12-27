<?php

namespace YSiteKit\Access;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A role: a name, the label admins see and its permissions. The built-in
 * roles come from the site's permission config (`roles`); admins may add
 * their own and change any role's permissions but the ones marked `'*'`.
 * The site's App\Models\Role extends it.
 *
 * @property int $id
 * @property string $name
 * @property string|null $label
 * @property-read string $display_name
 */
class Role extends Model
{
    protected $table = 'roles';

    protected $fillable = ['name', 'label'];

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Access::permissionModel(), 'role_permissions', 'role_id', 'permission_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(config('auth.providers.users.model'), 'user_roles', 'role_id', 'user_id');
    }

    public function hasPermission(string $permission): bool
    {
        return $this->relationLoaded('permissions')
            ? $this->permissions->contains('name', $permission)
            : $this->permissions()->where('name', $permission)->exists();
    }

    /** Defined in the site's config (`roles`) - it can't be deleted or renamed. */
    public function isBuiltIn(): bool
    {
        return Access::definition($this->name) !== null;
    }

    /** Its permissions are always all of them (`'*'`) - not editable. */
    public function hasAllPermissions(): bool
    {
        return (Access::definition($this->name)['permissions'] ?? null) === '*';
    }

    /** What it unlocks, from the config - for the roles page. */
    public function description(): ?string
    {
        return Access::definition($this->name)['description'] ?? null;
    }

    /** What admins see: the label, else the config's, else the name. */
    protected function displayName(): Attribute
    {
        return Attribute::get(fn () => $this->label ?: (Access::definition($this->name)['label'] ?? $this->name));
    }

    public function auditLabel(): ?string
    {
        return $this->display_name;
    }
}
