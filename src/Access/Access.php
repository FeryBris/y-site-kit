<?php

namespace YSiteKit\Access;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use YSiteKit\Superadmin;

/**
 * Roles and permissions from the site's config (`config/permissions.php`,
 * or `y-site-kit.access.config`):
 *
 *   'permissions' => ['content.manage' => 'Obsah webu', ...],
 *   'roles' => [
 *       'admin' => ['label' => 'Administrátor', 'permissions' => '*'],
 *       'editor' => ['label' => 'Redaktor', 'description' => '...', 'permissions' => ['access-admin', 'content.manage']],
 *   ],
 *   'routes' => ['admin.articles.*' => 'content.manage', 'admin.system.*' => Access::SUPERADMIN, ...],
 *
 * Entering the admin takes `access-admin` (Access::ENTRY) - members may
 * hold website permissions without it. `routes`: admin route-name patterns (Str::is), first match wins; a
 * permission, a list (any one of them), null (any admin) or SUPERADMIN
 * (404 for the rest). A route no pattern matches is denied to all but
 * superadmins. Superadmins (`users.is_superadmin`) may do everything.
 */
final class Access
{
    /** The permission that lets a user into the admin at all (owner, 2026-12-27: the same in every site). */
    public const ENTRY = 'access-admin';

    /** A route for superadmins only - no role can grant it. */
    public const SUPERADMIN = '__superadmin__';

    private const UNMAPPED = '__unmapped__';

    private static bool $checked = false;

    /** Can this user open the admin route? */
    public static function allows(mixed $user, string $routeName): bool
    {
        self::syncIfChanged();

        if (! $user || ! method_exists($user, 'canEnterAdmin') || ! $user->canEnterAdmin()) {
            return false;
        }

        if (Superadmin::is($user)) {
            return true;
        }

        $required = self::requiredFor($routeName);

        if ($required === self::UNMAPPED || $required === self::SUPERADMIN) {
            return false;
        }

        if ($required === null) {
            return true;
        }

        foreach ((array) $required as $permission) {
            if ($user->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    public static function isSuperadminOnly(string $routeName): bool
    {
        return self::requiredFor($routeName) === self::SUPERADMIN;
    }

    public static function isMapped(string $routeName): bool
    {
        return self::requiredFor($routeName) !== self::UNMAPPED;
    }

    /**
     * The admin routes (`admin.*`) no pattern covers - a site's test keeps it empty.
     *
     * @return list<string>
     */
    public static function unmappedRoutes(string $prefix = 'admin.'): array
    {
        return collect(app('router')->getRoutes()->getRoutesByName())
            ->keys()
            ->filter(fn (string $name) => str_starts_with($name, $prefix) && ! self::isMapped($name))
            ->values()
            ->all();
    }

    /**
     * Every permission => its label.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return self::config('permissions');
    }

    /**
     * The built-in roles from the config.
     *
     * @return array<string, array{label?: string, description?: string, permissions?: '*'|list<string>}>
     */
    public static function roles(): array
    {
        return self::config('roles');
    }

    /** @return array{label?: string, description?: string, permissions?: '*'|list<string>}|null */
    public static function definition(string $role): ?array
    {
        return self::roles()[$role] ?? null;
    }

    /**
     * The tables made equal to the config: every permission listed (and no
     * other - a removed one leaves every role), every built-in role; a role
     * with `'*'` gets all of them each time, the others their list only when
     * new (admins may have changed it since). Idempotent - each deploy runs it.
     *
     * @return array{permissionsAdded: int, permissionsRemoved: int, rolesAdded: int}
     */
    public static function sync(): array
    {
        $permissionModel = self::permissionModel();
        $roleModel = self::roleModel();
        $names = array_keys(self::labels());
        if (! in_array(self::ENTRY, $names, true)) {
            throw new \RuntimeException('The permission config must list '.self::ENTRY.' - entering the admin.');
        }

        return DB::transaction(function () use ($permissionModel, $roleModel, $names) {
            $added = 0;
            foreach ($names as $name) {
                $added += $permissionModel::query()->firstOrCreate(['name' => $name])->wasRecentlyCreated ? 1 : 0;
            }

            $stale = $permissionModel::query()->whereNotIn('name', $names)->pluck('id');
            DB::table('role_permissions')->whereIn('permission_id', $stale)->delete();
            $removed = $permissionModel::query()->whereIn('id', $stale)->delete();

            $rolesAdded = 0;
            foreach (self::roles() as $name => $definition) {
                $role = $roleModel::query()->firstOrCreate(['name' => $name]);
                $rolesAdded += $role->wasRecentlyCreated ? 1 : 0;
                $wanted = $definition['permissions'] ?? [];

                if ($wanted === '*') {
                    $role->permissions()->sync($permissionModel::query()->pluck('id'));
                } elseif ($role->wasRecentlyCreated) {
                    $role->permissions()->sync($permissionModel::query()->whereIn('name', (array) $wanted)->pluck('id'));
                }
            }

            return ['permissionsAdded' => $added, 'permissionsRemoved' => $removed, 'rolesAdded' => $rolesAdded];
        });
    }

    /**
     * Sync once the config changed - the first admin request after a deploy
     * does it (the cache is cleared on deploy), so no deploy step is needed.
     * Not in tests: they set up their own roles.
     */
    public static function syncIfChanged(): void
    {
        if (self::$checked || app()->runningUnitTests()) {
            return;
        }
        self::$checked = true;

        $hash = md5((string) json_encode([self::labels(), self::roles()]));
        if (Cache::get('y-site-kit:access-sync') !== $hash) {
            self::sync();
            Cache::forever('y-site-kit:access-sync', $hash);
        }
    }

    /** @return class-string<Role> */
    public static function roleModel(): string
    {
        return config('y-site-kit.access.role_model') ?: (class_exists('App\\Models\\Role') ? 'App\\Models\\Role' : Role::class);
    }

    /** @return class-string<Permission> */
    public static function permissionModel(): string
    {
        return config('y-site-kit.access.permission_model') ?: (class_exists('App\\Models\\Permission') ? 'App\\Models\\Permission' : Permission::class);
    }

    /**
     * @return string|list<string>|null
     */
    private static function requiredFor(string $routeName): string|array|null
    {
        foreach (self::config('routes') as $pattern => $permission) {
            if (Str::is($pattern, $routeName)) {
                return $permission;
            }
        }

        return self::UNMAPPED;
    }

    private static function config(string $key): array
    {
        return (array) config((config('y-site-kit.access.config') ?: 'permissions').'.'.$key, []);
    }
}
