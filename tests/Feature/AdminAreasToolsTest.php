<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Route;
use YSiteKit\Admin\AdminAreas;
use YSiteKit\Logs\LogFiles;
use YSiteKit\Logs\LogsController;
use YSiteKit\Redirects\UrlRedirect;
use YSiteKit\Redirects\UrlRedirectRequest;
use YSiteKit\Redirects\UrlRedirectsController;
use YSiteKit\TestPlan\TestPlanController;
use YSiteKit\TestPlan\TestPlanResult;
use YSiteKit\TestPlan\TestPlanResultRequest;
use YSiteKit\Tests\Fixtures\TestAdminPages;

// Systém > Presmerovania, Záznamy and the Testovací plán as a site adds them.

beforeEach(function () {
    $this->loadLaravelMigrations();
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    config([
        'y-site-kit.admin_pages' => TestAdminPages::class,
        'auth.providers.users.model' => User::class,
        'site' => [],
    ]);
    app()->setLocale('sk');

    // Inside the site's admin group (prefix, names, middleware).
    Route::middleware('web')->prefix('admin/system')->name('admin.')->group(function () {
        Route::ySiteKitArea(AdminAreas::REDIRECTS);
        Route::ySiteKitArea(AdminAreas::LOGS);
        Route::ySiteKitArea(AdminAreas::TEST_PLAN);
    });
    app('router')->getRoutes()->refreshNameLookups();
});

it('lists the areas and the resources their controllers render', function () {
    expect(AdminAreas::AREAS)->toBe(['weak-passwords', 'threat-patterns', 'sent-emails', 'errors', 'scheduler', 'maintenance', 'redirects', 'logs', 'test-plan'])
        ->and(AdminAreas::resourceOf(UrlRedirectsController::class))->toBe('admin.redirects')
        ->and(AdminAreas::resourceOf(LogsController::class))->toBe('admin.logs')
        ->and(AdminAreas::resourceOf(TestPlanController::class))->toBe('admin.test-plan');
});

// Systém > Presmerovania (redirects)

it('adds the redirects routes inside the site\'s group', function () {
    expect(route('admin.redirects.index', absolute: false))->toBe('/admin/system/redirects')
        ->and(route('admin.redirects.store', absolute: false))->toBe('/admin/system/redirects')
        ->and(route('admin.redirects.update', 5, absolute: false))->toBe('/admin/system/redirects/5')
        ->and(Route::getRoutes()->getByName('admin.redirects.update')->methods())->toBe(['PUT'])
        ->and(route('admin.redirects.destroy', 5, absolute: false))->toBe('/admin/system/redirects/5')
        ->and(Route::getRoutes()->getByName('admin.redirects.index')->gatherMiddleware())->toContain('web');
});

it('lists the redirects by their old address, with their hits and links', function () {
    UrlRedirect::create(['from_path' => '/stary-web/z', 'to_url' => '/']);
    $first = UrlRedirect::create(['from_path' => '/stary-web/a', 'to_url' => '/clanky', 'note' => 'Články']);
    $first->forceFill(['hits' => 3, 'last_hit_at' => '2027-01-05 10:00'])->save();

    $this->get(route('admin.redirects.index'))
        ->assertOk()
        ->assertJsonPath('page', 'admin.redirects.index')
        ->assertJsonPath('props.prefill', null)
        ->assertJsonPath('props.items.0', [
            'id' => $first->id, 'fromPath' => '/stary-web/a', 'toUrl' => '/clanky', 'note' => 'Články', 'hits' => 3,
            'lastHitLabel' => '5. 1. 2027',
            'updateUrl' => route('admin.redirects.update', $first), 'destroyUrl' => route('admin.redirects.destroy', $first),
        ])
        ->assertJsonCount(2, 'props.items')
        // No missing pages list on this site: no link to it.
        ->assertJsonPath('urls', []);
});

it('fills the form with a missing address from the site\'s traffic page, and links back to it', function () {
    app('translator')->addLines(['redirects.from_traffic' => 'Z Prevádzky'], 'sk');
    Route::middleware('web')->get('admin/system/traffic/{type?}', fn () => null)->name('admin.traffic.index');
    app('router')->getRoutes()->refreshNameLookups();

    $this->get(route('admin.redirects.index', ['z' => ' /stara-stranka ']))
        ->assertJsonPath('props.prefill', ['fromPath' => '/stara-stranka', 'note' => 'Z Prevádzky'])
        ->assertJsonPath('urls.traffic', route('admin.traffic.index', ['type' => 'errors']));
});

it('adds a redirect, cleaning up what is typed, and refuses a bad one', function () {
    $this->from('/admin/system/redirects')->post(route('admin.redirects.store'), [
        'from_path' => 'https://example.sk/Stara/Stranka/*',
        'to_url' => ' /clanky ',
    ])->assertRedirect('/admin/system/redirects')
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'admin.redirects.created');
    expect(UrlRedirect::sole())->from_path->toBe('/stara/stranka/*')->to_url->toBe('/clanky');

    $this->post(route('admin.redirects.store'), ['from_path' => '/', 'to_url' => 'javascript:alert(1)'])
        ->assertSessionHasErrors(['from_path', 'to_url']);
    $this->post(route('admin.redirects.store'), ['from_path' => '/Stara/Stranka/*', 'to_url' => '/'])
        ->assertSessionHasErrors('from_path');
    $this->post(route('admin.redirects.store'), ['from_path' => '/ina', 'to_url' => '/ina'])
        ->assertSessionHasErrors('to_url');
});

it('changes and deletes a redirect', function () {
    $redirect = UrlRedirect::create(['from_path' => '/stara', 'to_url' => '/']);

    // Its own address isn't taken by itself.
    $this->put(route('admin.redirects.update', $redirect), ['from_path' => '/stara', 'to_url' => '/nova', 'note' => 'Nová'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'admin.redirects.updated');
    expect($redirect->fresh())->to_url->toBe('/nova')->note->toBe('Nová');

    $this->delete(route('admin.redirects.destroy', $redirect))->assertSessionHas('status', 'admin.redirects.deleted');
    expect(UrlRedirect::count())->toBe(0);

    $this->delete(route('admin.redirects.destroy', 999))->assertNotFound();
});

it('names the fields and messages in the site\'s texts', function () {
    app('translator')->addLines(['admin.redirects.attributes' => ['to_url' => 'nová adresa'], 'admin.redirects.messages' => ['to_url.regex' => 'Adresa začína / alebo http.']], 'sk');

    expect((new UrlRedirectRequest)->attributes())->toBe(['to_url' => 'nová adresa'])
        ->and((new UrlRedirectRequest)->messages())->toBe(['to_url.regex' => 'Adresa začína / alebo http.']);

    app()->setLocale('en');
    expect((new UrlRedirectRequest)->attributes())->toBe([]);
});

// Systém > Záznamy (logs)

function adminAreasLog(string $name, string $content, int $age = 0): string
{
    @mkdir(storage_path('logs'), 0777, true);
    $path = storage_path("logs/{$name}");
    file_put_contents($path, $content);
    touch($path, time() - $age);

    return $path;
}

afterEach(fn () => array_map('unlink', glob(storage_path('logs/areas-*.log')) ?: []));

it('adds the logs routes inside the site\'s group', function () {
    expect(route('admin.logs.index', absolute: false))->toBe('/admin/system/logs')
        ->and(route('admin.logs.download', 'laravel.log', absolute: false))->toBe('/admin/system/logs/laravel.log/download');
});

it('shows the end of a log, oldest line first, the newest log unless asked', function () {
    adminAreasLog('areas-old.log', "stary\n", 3600);
    adminAreasLog('areas-new.log', implode("\n", array_map(fn ($i) => "line {$i}", range(1, 300)))."\n", -60);

    $response = $this->get(route('admin.logs.index', ['lines' => 200]))
        ->assertOk()
        ->assertJsonPath('page', 'admin.logs.index')
        ->assertJsonPath('props.files.0.name', 'areas-new.log')
        ->assertJsonPath('props.files.0.downloadUrl', route('admin.logs.download', 'areas-new.log'))
        ->assertJsonPath('props.lines', 200)
        ->assertJsonPath('props.lineOptions', LogsController::LINE_OPTIONS)
        ->assertJsonPath('props.log.isCut', true);
    expect($response->json('props.file'))->toBe(file_exists(storage_path('logs/laravel.log')) ? 'laravel.log' : 'areas-new.log');

    $this->get(route('admin.logs.index', ['file' => 'areas-old.log', 'lines' => 7]))
        ->assertJsonPath('props.file', 'areas-old.log')
        ->assertJsonPath('props.lines', 200)
        ->assertJsonPath('props.log', ['text' => 'stary', 'isCut' => false]);
});

it('reads a long log backwards in chunks', function () {
    $path = adminAreasLog('areas-long.log', str_repeat(str_repeat('x', 999)."\n", 500));

    $tail = LogFiles::tail($path, 3);

    expect(explode("\n", $tail['text']))->toHaveCount(3)
        ->and($tail['isCut'])->toBeTrue();
});

it('falls back to a listed file and never opens another path', function () {
    adminAreasLog('areas-one.log', "x\n");

    expect($this->get(route('admin.logs.index', ['file' => '../../.env']))->json('props.file'))->not->toBe('../../.env');
    expect(LogFiles::path('../../.env'))->toBeNull();

    $this->get(route('admin.logs.index').'/..%2F..%2F.env/download')->assertNotFound();
    $this->get(route('admin.logs.download', 'missing.log'))->assertNotFound();
    $this->get(route('admin.logs.download', 'areas-one.log'))->assertOk()->assertDownload('areas-one.log');
});

// Testovací plán (test-plan)

function adminAreasTestPlan(): void
{
    config([
        'mail-templates' => ['auth.welcome' => ['name' => 'Uvítanie']],
        'test-plan' => [
            ['key' => 'prep', 'title' => 'Pred testovaním', 'cases' => [
                'prep.addresses' => ['title' => 'Adresy', 'steps' => ['Priprav'], 'expect' => ['Máš'], 'emails' => ['auth.welcome', 'Pozvánka']],
            ]],
            ['key' => 'web', 'title' => 'Web', 'cases' => [
                'web.contact' => ['title' => 'Kontakt', 'steps' => ['Pošli'], 'expect' => ['Príde']],
            ]],
        ],
    ]);
}

it('adds the test plan routes inside the site\'s group', function () {
    expect(route('admin.test-plan.index', absolute: false))->toBe('/admin/system/test-plan')
        ->and(route('admin.test-plan.update', 'web.contact', absolute: false))->toBe('/admin/system/test-plan/web.contact')
        ->and(Route::getRoutes()->getByName('admin.test-plan.update')->methods())->toBe(['PUT'])
        ->and(Route::getRoutes()->getByName('admin.test-plan.reset')->methods())->toBe(['DELETE']);
});

it('shows the cases with their outcome, the e-mails named as the site\'s templates', function () {
    adminAreasTestPlan();
    $user = User::forceCreate(['name' => 'Jana', 'email' => 'jana@example.test', 'password' => 'x']);
    TestPlanResult::create(['case_key' => 'web.contact', 'status' => 'failed', 'note' => 'Pätička', 'user_id' => $user->id]);

    $response = $this->get(route('admin.test-plan.index'))
        ->assertOk()
        ->assertJsonPath('page', 'admin.test-plan.index')
        ->assertJsonCount(2, 'props.sections')
        ->assertJsonPath('props.sections.0.cases.0.key', 'prep.addresses')
        ->assertJsonPath('props.sections.0.cases.0.emails', ['Uvítanie', 'Pozvánka'])
        ->assertJsonPath('props.sections.0.cases.0.updateUrl', route('admin.test-plan.update', 'prep.addresses'));
    expect($response->json('props.results')['web.contact'])->toMatchArray(['status' => 'failed', 'note' => 'Pätička']);
});

it('stores an outcome with who checked it, forgets a cleared one, refuses an unknown case or status', function () {
    adminAreasTestPlan();
    $user = User::forceCreate(['name' => 'Jana', 'email' => 'jana@example.test', 'password' => 'x']);

    $this->actingAs($user)->from('/admin/system/test-plan')->put(route('admin.test-plan.update', 'web.contact'), ['status' => 'passed', 'note' => '  iPhone  '])
        ->assertRedirect('/admin/system/test-plan')
        ->assertSessionMissing('status');
    expect(TestPlanResult::sole())->status->toBe('passed')->note->toBe('iPhone')->user_id->toBe($user->id);

    $this->put(route('admin.test-plan.update', 'web.contact'), ['status' => null, 'note' => '']);
    expect(TestPlanResult::count())->toBe(0);

    $this->put(route('admin.test-plan.update', 'nope'), ['status' => 'passed'])->assertNotFound();
    $this->put(route('admin.test-plan.update', 'web.contact'), ['status' => 'great'])->assertSessionHasErrors('status');
});

it('starts over', function () {
    adminAreasTestPlan();
    TestPlanResult::create(['case_key' => 'web.contact', 'status' => 'passed']);

    $this->delete(route('admin.test-plan.reset'))->assertSessionHas('status', 'admin.test-plan.reset');
    expect(TestPlanResult::count())->toBe(0);
});

it('names the fields in the site\'s texts, its own wording first', function () {
    app('translator')->addLines(['validation-messages.admin.test-plan.attributes' => ['status' => 'Výsledok', 'note' => 'Poznámka']], 'sk');
    expect((new TestPlanResultRequest)->attributes())->toBe(['status' => 'Výsledok', 'note' => 'Poznámka'])
        ->and((new TestPlanResultRequest)->messages())->toBe([]);

    app('translator')->addLines(['site.validation-messages.admin.test-plan.attributes' => ['note' => 'Poznámka testera']], 'sk');
    expect((new TestPlanResultRequest)->attributes())->toBe(['status' => 'Výsledok', 'note' => 'Poznámka testera']);
});
