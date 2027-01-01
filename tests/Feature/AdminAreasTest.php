<?php

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Route;
use YSiteKit\Admin\AdminAreas;
use YSiteKit\Admin\AdminPages;
use YSiteKit\Passwords\WeakPassword;
use YSiteKit\Passwords\WeakPasswordRequest;
use YSiteKit\Passwords\WeakPasswordsController;
use YSiteKit\Tests\Fixtures\TestAdminPages;

class AdminAreasTestWeakPassword extends WeakPassword
{
    public static int $deleted = 0;

    protected static function booted(): void
    {
        static::deleted(fn () => self::$deleted++);
    }
}

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    config(['y-site-kit.modules' => ['weak-passwords'], 'y-site-kit.admin_pages' => TestAdminPages::class]);
    app()->setLocale('sk');

    // As a site adds it: inside its admin group, which brings the prefix, the names and the middleware.
    Route::middleware('web')->prefix('admin/system')->name('admin.')->group(fn () => Route::ySiteKitArea(AdminAreas::WEAK_PASSWORDS));
    app('router')->getRoutes()->refreshNameLookups();
});

it('binds the site\'s pages, App\\Http\\Inertia\\KitAdminPages unless set', function () {
    expect(app(AdminPages::class))->toBeInstanceOf(TestAdminPages::class);

    config(['y-site-kit.admin_pages' => null]);
    expect(fn () => app(AdminPages::class))->toThrow(BindingResolutionException::class, 'App\\Http\\Inertia\\KitAdminPages');
});

it('adds the weak passwords routes inside the site\'s group', function () {
    expect(route('admin.weak-passwords.index', absolute: false))->toBe('/admin/system/weak-passwords')
        ->and(route('admin.weak-passwords.store', absolute: false))->toBe('/admin/system/weak-passwords')
        ->and(route('admin.weak-passwords.destroy', 5, absolute: false))->toBe('/admin/system/weak-passwords/5')
        ->and(Route::getRoutes()->getByName('admin.weak-passwords.index')->gatherMiddleware())->toContain('web');
});

it('refuses an area it doesn\'t have', function () {
    Route::ySiteKitArea('nothing');
})->throws(InvalidArgumentException::class, 'no admin area [nothing]');

it('lists the weak passwords in order, each with its delete link', function () {
    WeakPassword::query()->delete();
    WeakPassword::create(['password' => 'zebra1']);
    $first = WeakPassword::create(['password' => 'abc123']);

    $this->get(route('admin.weak-passwords.index'))
        ->assertOk()
        ->assertJsonPath('page', 'admin.weak-passwords.index')
        ->assertJsonPath('props.items.0', ['id' => $first->id, 'password' => 'abc123', 'destroyUrl' => route('admin.weak-passwords.destroy', $first)])
        ->assertJsonCount(2, 'props.items');
});

it('adds a password lower-cased and trimmed, without duplicates', function () {
    $this->from('/admin/system/weak-passwords')->post(route('admin.weak-passwords.store'), ['password' => '  MojeTajne2026 '])
        ->assertRedirect('/admin/system/weak-passwords')
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'admin.weak-passwords.created');
    expect(WeakPassword::isWeak('mojetajne2026'))->toBeTrue();

    $this->post(route('admin.weak-passwords.store'), ['password' => 'MOJETAJNE2026'])
        ->assertSessionHasErrors('password');
    $this->post(route('admin.weak-passwords.store'), ['password' => '   '])
        ->assertSessionHasErrors('password');
});

it('names the field in the site\'s language', function () {
    expect((new WeakPasswordRequest)->attributes())->toBe(['password' => 'heslo']);

    app()->setLocale('en');
    expect((new WeakPasswordRequest)->attributes())->toBe(['password' => 'password']);
});

it('deletes a password', function () {
    $item = WeakPassword::create(['password' => 'mojetajne2026']);

    $this->delete(route('admin.weak-passwords.destroy', $item))
        ->assertSessionHas('status', 'admin.weak-passwords.deleted');
    expect(WeakPassword::isWeak('mojetajne2026'))->toBeFalse();

    $this->delete(route('admin.weak-passwords.destroy', 999999))->assertNotFound();
});

it('works on the site\'s model', function () {
    config(['y-site-kit.weak_passwords.model' => AdminAreasTestWeakPassword::class]);
    expect(WeakPasswordsController::model())->toBe(AdminAreasTestWeakPassword::class);

    $item = WeakPassword::create(['password' => 'mojetajne2026']);
    $this->delete(route('admin.weak-passwords.destroy', $item));

    expect(AdminAreasTestWeakPassword::$deleted)->toBe(1);

    config(['y-site-kit.weak_passwords.model' => null]);
    expect(WeakPasswordsController::model())->toBe(WeakPassword::class);
});
