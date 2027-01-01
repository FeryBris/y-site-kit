<?php

namespace YSiteKit\Admin;

use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use YSiteKit\Mail\SentEmailsController;
use YSiteKit\Passwords\WeakPasswordsController;
use YSiteKit\Threats\SuspiciousPatternsController;

/**
 * The admin areas whose backend is the kit's - controller, requests and
 * routes; the Vue page stays the site's (AdminPages renders it). A site
 * opts in by adding an area's routes inside its admin group, where the
 * area sat before (the group's prefix, names and middleware apply):
 *
 *     Route::ySiteKitArea('weak-passwords');   // Systém > Slabé heslá: admin.weak-passwords.*
 *     Route::ySiteKitArea('threat-patterns');  // Systém > Hrozby: /threats, admin.threat-patterns.*
 *     Route::ySiteKitArea('sent-emails');      // Systém > Odoslané e-maily: admin.sent-emails.index
 */
final class AdminAreas
{
    public const WEAK_PASSWORDS = 'weak-passwords';

    public const THREAT_PATTERNS = 'threat-patterns';

    public const SENT_EMAILS = 'sent-emails';

    public const AREAS = [self::WEAK_PASSWORDS, self::THREAT_PATTERNS, self::SENT_EMAILS];

    public static function routes(string $area): void
    {
        match ($area) {
            self::WEAK_PASSWORDS => Route::prefix('weak-passwords')->name('weak-passwords.')->controller(WeakPasswordsController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::delete('/{weakPassword}', 'destroy')->name('destroy');
            }),
            self::THREAT_PATTERNS => Route::prefix('threats')->name('threat-patterns.')->controller(SuspiciousPatternsController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::put('/{suspiciousPattern}', 'update')->name('update');
                Route::delete('/{suspiciousPattern}', 'destroy')->name('destroy');
            }),
            self::SENT_EMAILS => Route::get('sent-emails', [SentEmailsController::class, 'index'])->name('sent-emails.index'),
            default => throw new InvalidArgumentException("y-site-kit has no admin area [{$area}]."),
        };
    }

    public static function pages(): AdminPages
    {
        return app(AdminPages::class);
    }
}
