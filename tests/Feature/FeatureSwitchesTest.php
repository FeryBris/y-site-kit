<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Audit\AuditLog;
use YSiteKit\Features\Features;
use YSiteKit\Features\FeatureStore;
use YSiteKit\Features\RequireFeature;
use YSiteKit\Features\FeatureSwitch;
use YSiteKit\Modules;
use YSiteKit\SiteFeatures;
use YSiteKit\TestPlan\TestPlan;

beforeEach(function () {
    $this->loadLaravelMigrations();
    Schema::table('users', fn (Blueprint $table) => $table->boolean('is_superadmin')->default(false));
    (require __DIR__.'/../../database/migrations/create_feature_switches_table.php')->up();
    (require __DIR__.'/../../database/migrations/create_audit_logs_table.php')->up();

    config([
        'y-site-kit.modules' => ['feature-switches', 'audit', 'web-vitals', 'weekly-summary'],
        'y-site-kit.module_features' => ['web-vitals' => 'web_vitals', 'weekly-summary' => 'weekly_summary'],
        'y-site-kit.feature_switches.optional' => ['web_vitals', 'weekly_summary', 'bulk_actions'],
        'features' => ['web_vitals' => true, 'weekly_summary' => false, 'bulk_actions' => false, 'two_factor' => true],
    ]);
    Features::forget();

    $this->user = User::forceCreate(['name' => 'Fero', 'email' => 'fero@example.test', 'password' => 'x', 'is_superadmin' => true]);
    $this->actingAs($this->user);
});

it('reads a feature from the config while nobody switched it', function () {
    expect(Features::on('web_vitals'))->toBeTrue()
        ->and(Features::on('bulk_actions'))->toBeFalse()
        ->and(Features::on('two_factor'))->toBeTrue()
        ->and(Features::on('unknown'))->toBeFalse()
        ->and(Features::switches())->toBe([
            ['key' => 'web_vitals', 'isOn' => true, 'default' => true, 'isChanged' => false],
            ['key' => 'weekly_summary', 'isOn' => false, 'default' => false, 'isChanged' => false],
            ['key' => 'bulk_actions', 'isOn' => false, 'default' => false, 'isChanged' => false],
        ]);
});

it('turns a feature on and off at once, the default back without a row, each change in the audit log', function () {
    Features::set('bulk_actions', true, 'Hromadné úpravy');

    expect(Features::on('bulk_actions'))->toBeTrue()
        ->and(FeatureSwitch::query()->where('key', 'bulk_actions')->value('enabled'))->toBeTrue()
        ->and(Features::switches()[2])->toMatchArray(['isOn' => true, 'default' => false, 'isChanged' => true]);

    Features::set('bulk_actions', false, 'Hromadné úpravy');

    expect(Features::on('bulk_actions'))->toBeFalse()
        ->and(FeatureSwitch::query()->count())->toBe(0);

    $logs = AuditLog::query()->orderBy('id')->get();
    expect($logs)->toHaveCount(2)
        ->and($logs[0]->only(['action', 'subject_type', 'subject_label', 'user_name']))->toBe(['action' => 'updated', 'subject_type' => 'FeatureSwitch', 'subject_label' => 'Hromadné úpravy', 'user_name' => 'Fero'])
        ->and($logs[0]->changes)->toBe(['enabled' => ['old' => false, 'new' => true]])
        ->and($logs[1]->changes)->toBe(['enabled' => ['old' => true, 'new' => false]]);
});

it('records nothing when the switch stays as it is', function () {
    Features::set('web_vitals', true);

    expect(AuditLog::query()->count())->toBe(0)->and(FeatureSwitch::query()->count())->toBe(0);
});

it('switches only the listed features, and none without the module', function () {
    expect(fn () => Features::set('two_factor', false))->toThrow(InvalidArgumentException::class);

    DB::table('feature_switches')->insert(['key' => 'two_factor', 'enabled' => false]);
    Features::forget();
    expect(Features::on('two_factor'))->toBeTrue();

    Features::set('web_vitals', false);
    config(['y-site-kit.modules' => ['audit', 'web-vitals']]);
    Features::forget();

    expect(Features::optional())->toBe([])
        ->and(Features::on('web_vitals'))->toBeTrue();
});

it('keeps the switches in the cache and clears it on a change', function () {
    Features::set('bulk_actions', true);
    expect(Features::on('bulk_actions'))->toBeTrue()
        ->and(Cache::get(Features::CACHE_KEY))->toBe(['bulk_actions' => true]);

    // The next request reads the cache, not the table.
    DB::table('feature_switches')->delete();
    app(FeatureStore::class)->rows = null;
    expect(Features::on('bulk_actions'))->toBeTrue();

    Features::set('bulk_actions', false);
    expect(Cache::has(Features::CACHE_KEY))->toBeFalse()->and(Features::on('bulk_actions'))->toBeFalse();
});

it('falls back to the config before the table is migrated', function () {
    Schema::drop('feature_switches');
    Features::forget();

    expect(Features::on('web_vitals'))->toBeTrue()->and(Features::on('bulk_actions'))->toBeFalse();
});

it('ties a module to its feature: off with the switch, the scheduled task gone', function () {
    $summary = fn () => collect(app(Schedule::class)->events())->contains(fn ($event) => $event->description === 'weekly-summary:send');

    expect(Modules::enabled(Modules::WEB_VITALS))->toBeTrue()
        ->and(Modules::enabled(Modules::WEEKLY_SUMMARY))->toBeFalse()
        ->and(Modules::enabled(Modules::AUDIT))->toBeTrue()
        ->and($summary())->toBeFalse();

    Features::set('web_vitals', false);
    Features::set('weekly_summary', true);

    expect(Modules::enabled(Modules::WEB_VITALS))->toBeFalse()
        ->and(Modules::enabled(Modules::WEEKLY_SUMMARY))->toBeTrue();
});

it('answers 404 on a route whose feature is off, or an empty 204 for a collector', function () {
    Route::get('/bulk', fn () => 'ok')->middleware('feature:bulk_actions');
    Route::post('/beacon', fn () => 'ok')->middleware('feature:bulk_actions,quiet');

    $this->get('/bulk')->assertNotFound();
    $this->post('/beacon')->assertNoContent();

    Features::set('bulk_actions', true);

    $this->get('/bulk')->assertOk()->assertSee('ok');
    $this->post('/beacon')->assertOk();
});

it('tells whether a route\'s features are on, for the links a page offers', function () {
    $bulk = Route::post('/bulk', fn () => 'ok')->middleware(['web', 'feature:bulk_actions']);
    $plain = Route::get('/plain', fn () => 'ok')->middleware('web');

    expect(RequireFeature::allows($bulk))->toBeFalse()->and(RequireFeature::allows($plain))->toBeTrue();

    Features::set('bulk_actions', true);

    expect(RequireFeature::allows($bulk))->toBeTrue();
});

it('hides a test plan section or case while its feature is off', function () {
    config(['test-plan' => [
        ['key' => 'web', 'title' => 'Web', 'cases' => [
            'web.home' => ['title' => 'Domov', 'steps' => ['Otvor'], 'expect' => ['Je']],
            'web.bulk' => ['title' => 'Hromadne', 'steps' => ['Označ'], 'expect' => ['Zmení'], 'feature' => 'bulk_actions'],
        ]],
        ['key' => 'summary', 'title' => 'Prehľad', 'feature' => 'weekly_summary', 'cases' => [
            'summary.mail' => ['title' => 'E-mail', 'steps' => ['Počkaj'], 'expect' => ['Príde']],
        ]],
        ['key' => 'vitals', 'title' => 'Rýchlosť', 'cases' => [
            'vitals.card' => ['title' => 'Karta', 'steps' => ['Otvor'], 'expect' => ['Je'], 'feature' => 'bulk_actions'],
        ]],
    ]]);

    expect(TestPlan::keys())->toBe(['web.home'])
        ->and(array_column(TestPlan::sections(), 'key'))->toBe(['web']);

    Features::set('bulk_actions', true);
    Features::set('weekly_summary', true);

    expect(TestPlan::keys())->toBe(['web.home', 'web.bulk', 'summary.mail', 'vitals.card'])
        ->and(TestPlan::has('web.bulk'))->toBeTrue();
});

it('leaves a feature switched off by the superadmin out of the hub', function () {
    config([
        'features' => [...config('features'), 'page_views' => true],
        'y-site-kit.feature_switches.optional' => ['page_views'],
    ]);
    Route::get('/admin/page-views', fn () => 'ok')->name('admin.page-views.index');
    Route::getRoutes()->refreshNameLookups();

    expect(SiteFeatures::list())->toContain('PV');

    Features::set('page_views', false);

    expect(SiteFeatures::list())->not->toContain('PV');
});
