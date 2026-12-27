<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Access\Access;
use YSiteKit\Access\Permission;
use YSiteKit\Access\Role;
use YSiteKit\Tests\Fixtures\AccessUser;

beforeEach(function () {
    $this->loadLaravelMigrations();
    Schema::table('users', fn (Blueprint $table) => $table->boolean('is_superadmin')->default(false));
    (require __DIR__.'/../../database/migrations/create_access_tables.php')->up();

    config([
        'y-site-kit.modules' => ['access'],
        'y-site-kit.access.role_model' => Role::class,
        'y-site-kit.access.permission_model' => Permission::class,
        'auth.providers.users.model' => AccessUser::class,
        'permissions' => [
            'permissions' => ['access-admin' => 'Admin', 'content.manage' => 'Obsah', 'users.manage' => 'Používatelia'],
            'roles' => [
                'admin' => ['label' => 'Administrátor', 'permissions' => '*'],
                'editor' => ['label' => 'Redaktor', 'description' => 'Obsah webu', 'permissions' => ['access-admin', 'content.manage']],
                'member' => ['label' => 'Člen'],
                'content' => ['label' => 'Bez vstupu', 'permissions' => ['content.manage']],
            ],
            'routes' => [
                'admin.dashboard' => null,
                'admin.articles.*' => 'content.manage',
                'admin.users.*' => ['users.manage', 'content.manage'],
                'admin.system.*' => Access::SUPERADMIN,
            ],
        ],
    ]);

    Access::sync();

    $this->make = function (array $roles = [], bool $super = false): AccessUser {
        $user = AccessUser::forceCreate(['name' => 'U', 'email' => uniqid().'@example.test', 'password' => 'x', 'is_superadmin' => $super]);
        $user->syncRoles($roles);

        return $user;
    };
});

it('syncs the permissions and the built-in roles from the config', function () {
    expect(Permission::query()->pluck('name')->sort()->values()->all())->toBe(['access-admin', 'content.manage', 'users.manage'])
        ->and(Role::query()->where('name', 'admin')->first()->permissions)->toHaveCount(3)
        ->and(Role::query()->where('name', 'editor')->first()->permissions->pluck('name')->sort()->values()->all())->toBe(['access-admin', 'content.manage'])
        ->and(Role::query()->where('name', 'member')->first()->permissions)->toBeEmpty();

    config(['permissions.permissions' => ['content.manage' => 'Obsah']]);
    expect(fn () => Access::sync())->toThrow(RuntimeException::class);
});

it('keeps an admin\'s changes to a role, gives * roles every new permission and drops a removed one', function () {
    $editor = Role::query()->where('name', 'editor')->first();
    $editor->permissions()->sync(Permission::query()->where('name', 'access-admin')->pluck('id'));

    config(['permissions.permissions' => ['access-admin' => 'Admin', 'content.manage' => 'Obsah', 'audit.view' => 'Záznam']]);
    $result = Access::sync();

    expect($result)->toBe(['permissionsAdded' => 1, 'permissionsRemoved' => 1, 'rolesAdded' => 0])
        ->and($editor->fresh()->permissions->pluck('name')->all())->toBe(['access-admin'])
        ->and(Role::query()->where('name', 'admin')->first()->permissions->pluck('name')->sort()->values()->all())->toBe(['access-admin', 'audit.view', 'content.manage'])
        ->and(Permission::query()->where('name', 'users.manage')->exists())->toBeFalse();
});

it('decides admin routes from the map, denying an unmapped one and the superadmin\'s to others', function () {
    $editor = ($this->make)(['editor']);
    $member = ($this->make)(['member']);
    $super = ($this->make)([], true);

    expect(Access::allows($editor, 'admin.dashboard'))->toBeTrue()
        ->and(Access::allows($editor, 'admin.articles.edit'))->toBeTrue()
        ->and(Access::allows($editor, 'admin.users.index'))->toBeTrue()
        ->and(Access::allows($editor, 'admin.system.index'))->toBeFalse()
        ->and(Access::allows($editor, 'admin.unknown'))->toBeFalse()
        ->and(Access::allows($member, 'admin.dashboard'))->toBeFalse()
        ->and(Access::allows(($this->make)(['content']), 'admin.articles.edit'))->toBeFalse() // a permission, but no entry
        ->and(Access::allows(null, 'admin.dashboard'))->toBeFalse()
        ->and(Access::allows($super, 'admin.system.index'))->toBeTrue()
        ->and(Access::allows($super, 'admin.unknown'))->toBeTrue()
        ->and(Access::isSuperadminOnly('admin.system.logs'))->toBeTrue();
});

it('lists the admin routes the map misses', function () {
    Route::get('/a', fn () => 'a')->name('admin.articles.index');
    Route::get('/b', fn () => 'b')->name('admin.forgotten');
    Route::get('/c', fn () => 'c')->name('web.home');
    app('router')->getRoutes()->refreshNameLookups();

    expect(Access::unmappedRoutes())->toBe(['admin.forgotten']);
});

it('answers plain abilities through roles, a superadmin everything, and labels roles', function () {
    $editor = ($this->make)(['editor']);
    $member = ($this->make)(['member']);

    expect(Gate::forUser($editor)->allows('content.manage'))->toBeTrue()
        ->and(Gate::forUser($editor)->allows('users.manage'))->toBeFalse()
        ->and($member->hasAnyPermission())->toBeFalse()
        ->and($member->canEnterAdmin())->toBeFalse()
        ->and($editor->canEnterAdmin())->toBeTrue()
        ->and($member->hasRole('member'))->toBeTrue()
        ->and(($this->make)([], true)->hasRole('member'))->toBeTrue()
        ->and(($this->make)([], true)->hasAssignedRole('member'))->toBeFalse()
        ->and($editor->canManageUser($member))->toBeTrue()
        ->and($member->canManageUser($editor))->toBeFalse()
        ->and(AccessUser::query()->withPermission('content.manage')->count())->toBe(3); // the editor and the two superadmins

    $role = Role::query()->where('name', 'editor')->first();
    expect($role->display_name)->toBe('Redaktor')->and($role->isBuiltIn())->toBeTrue()
        ->and($role->description())->toBe('Obsah webu')->and($role->hasAllPermissions())->toBeFalse()
        ->and(Role::query()->where('name', 'admin')->first()->hasAllPermissions())->toBeTrue();

    expect(fn () => $editor->syncRoles(['nobody']))->toThrow(InvalidArgumentException::class);
});

it('leaves abilities alone while the module is off', function () {
    config(['y-site-kit.modules' => []]);

    expect(Gate::forUser(($this->make)(['editor']))->allows('content.manage'))->toBeFalse();
    $this->artisan('access:sync')->expectsOutputToContain('off')->assertSuccessful();
});

it('syncs on the first admin request after the config changed, outside tests', function () {
    app()->detectEnvironment(fn () => 'production');
    $reset = fn () => (fn () => self::$checked = false)->bindTo(null, Access::class)();
    $reset();
    config(['permissions.permissions' => [...config('permissions.permissions'), 'audit.view' => 'Záznam']]);

    Access::allows(null, 'admin.dashboard');

    app()->detectEnvironment(fn () => 'testing');

    expect(Permission::query()->where('name', 'audit.view')->exists())->toBeTrue()
        ->and(Cache::get('y-site-kit:access-sync'))->not->toBeNull();
});
