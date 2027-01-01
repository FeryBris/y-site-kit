<?php

namespace YSiteKit\Admin;

use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use YSiteKit\Passwords\WeakPasswordsController;

/**
 * The admin areas whose backend is the kit's - controller, requests and
 * routes; the Vue page stays the site's (AdminPages renders it). A site
 * opts in by adding an area's routes inside its admin group, where the
 * area sat before (the group's prefix, names and middleware apply):
 *
 *     Route::ySiteKitArea('weak-passwords');   // Systém > Slabé heslá: admin.weak-passwords.*
 */
final class AdminAreas
{
    public const WEAK_PASSWORDS = 'weak-passwords';

    public const AREAS = [self::WEAK_PASSWORDS];

    public static function routes(string $area): void
    {
        match ($area) {
            self::WEAK_PASSWORDS => Route::prefix('weak-passwords')->name('weak-passwords.')->controller(WeakPasswordsController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::delete('/{weakPassword}', 'destroy')->name('destroy');
            }),
            default => throw new InvalidArgumentException("y-site-kit has no admin area [{$area}]."),
        };
    }

    public static function pages(): AdminPages
    {
        return app(AdminPages::class);
    }
}
