<?php

namespace YSiteKit\Admin;

use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use YSiteKit\Errors\ErrorsController;
use YSiteKit\Logs\LogsController;
use YSiteKit\Mail\SentEmailsController;
use YSiteKit\Maintenance\MaintenanceController;
use YSiteKit\Passwords\WeakPasswordsController;
use YSiteKit\Redirects\UrlRedirectsController;
use YSiteKit\Scheduler\SchedulerController;
use YSiteKit\TestPlan\TestPlanController;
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
 *     Route::ySiteKitArea('errors');           // Systém > Chyby: admin.errors.*
 *     Route::ySiteKitArea('scheduler');        // Systém > Plánovač a fronta: admin.scheduler.*
 *     Route::ySiteKitArea('maintenance');      // Systém > Údržba: admin.maintenance.*
 *     Route::ySiteKitArea('redirects');        // Systém > Presmerovania: admin.redirects.*
 *     Route::ySiteKitArea('logs');             // Systém > Záznamy: admin.logs.*
 *     Route::ySiteKitArea('test-plan');        // Testovací plán: admin.test-plan.*
 */
final class AdminAreas
{
    public const WEAK_PASSWORDS = 'weak-passwords';

    public const THREAT_PATTERNS = 'threat-patterns';

    public const SENT_EMAILS = 'sent-emails';

    public const ERRORS = 'errors';

    public const SCHEDULER = 'scheduler';

    public const MAINTENANCE = 'maintenance';

    public const REDIRECTS = 'redirects';

    public const LOGS = 'logs';

    public const TEST_PLAN = 'test-plan';

    public const AREAS = [
        self::WEAK_PASSWORDS, self::THREAT_PATTERNS, self::SENT_EMAILS, self::ERRORS, self::SCHEDULER, self::MAINTENANCE,
        self::REDIRECTS, self::LOGS, self::TEST_PLAN,
    ];

    /** The areas' controllers, each naming the resource it renders (RESOURCE). */
    public const CONTROLLERS = [
        WeakPasswordsController::class,
        SuspiciousPatternsController::class,
        SentEmailsController::class,
        ErrorsController::class,
        SchedulerController::class,
        MaintenanceController::class,
        UrlRedirectsController::class,
        LogsController::class,
        TestPlanController::class,
    ];

    /**
     * The resource ("admin.scheduler") a kit area's controller renders, or
     * null for another class - so a site's page URLs (`urls`) take the
     * area's dotted routes ("failed.retry-all") as its own controllers'.
     */
    public static function resourceOf(?string $controllerClass): ?string
    {
        return in_array($controllerClass, self::CONTROLLERS, true) ? constant("{$controllerClass}::RESOURCE") : null;
    }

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
            self::ERRORS => Route::name('errors.')->controller(ErrorsController::class)->group(function () {
                Route::get('errors', 'index')->name('index');
                Route::post('errors/{errorLog}/resolve', 'resolve')->name('resolve');
                Route::delete('errors/resolved', 'destroyResolved')->name('destroy-resolved');
            }),
            self::SCHEDULER => Route::prefix('scheduler')->name('scheduler.')->controller(SchedulerController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/tasks/{task}/run', 'run')->name('run')->where('task', '[\w:.-]+');
                Route::delete('/jobs/{id}', 'destroyJob')->name('jobs.destroy')->whereNumber('id');
                Route::post('/failed/retry', 'retryAll')->name('failed.retry-all');
                Route::delete('/failed', 'flushFailed')->name('failed.flush');
                Route::post('/failed/{uuid}/retry', 'retry')->name('failed.retry')->whereUuid('uuid');
                Route::delete('/failed/{uuid}', 'destroyFailed')->name('failed.destroy')->whereUuid('uuid');
            }),
            self::MAINTENANCE => Route::prefix('maintenance')->name('maintenance.')->controller(MaintenanceController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/{action}', 'run')->name('run')->where('action', '[a-z0-9-]+'); // an unknown one: 404 (commands())
                Route::get('/backups/{file}', 'downloadBackup')->name('backup')->where('file', '[\w.-]+');
            }),
            self::REDIRECTS => Route::prefix('redirects')->name('redirects.')->controller(UrlRedirectsController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::put('/{urlRedirect}', 'update')->name('update');
                Route::delete('/{urlRedirect}', 'destroy')->name('destroy');
            }),
            self::LOGS => Route::prefix('logs')->name('logs.')->controller(LogsController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/{file}/download', 'download')->name('download')->where('file', '[\w.-]+\.log');
            }),
            self::TEST_PLAN => Route::prefix('test-plan')->name('test-plan.')->controller(TestPlanController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::put('/{case}', 'update')->name('update');
                Route::delete('/', 'reset')->name('reset');
            }),
            default => throw new InvalidArgumentException("y-site-kit has no admin area [{$area}]."),
        };
    }

    public static function pages(): AdminPages
    {
        return app(AdminPages::class);
    }
}
