<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Route;
use YSiteKit\TestPlan\TestPlan;
use YSiteKit\TestPlan\TestPlanResult;

beforeEach(function () {
    $this->loadLaravelMigrations();
    (require __DIR__.'/../../database/migrations/create_test_plan_results_table.php')->up();
    config(['auth.providers.users.model' => User::class, 'test-plan' => [
        ['key' => 'prep', 'title' => 'Pred testovaním', 'cases' => [
            'prep.addresses' => ['title' => 'Adresy', 'steps' => ['Priprav'], 'expect' => ['Máš'], 'emails' => ['welcome']],
        ]],
        ['key' => 'web', 'title' => 'Web', 'description' => 'Stránky', 'cases' => [
            'web.contact' => ['title' => 'Kontakt', 'steps' => ['Pošli'], 'expect' => ['Príde'], 'cleanup' => 'Zmaž'],
        ]],
    ]]);
    Route::post('admin/test-plan/{case}', fn () => null)->name('admin.test-plan.update');
    Route::getRoutes()->refreshNameLookups();
    $this->user = User::forceCreate(['name' => 'Jana', 'email' => 'jana@example.test', 'password' => 'x']);
});

it('gives the sections with e-mail names and update links', function () {
    $sections = TestPlan::sections(fn (string $key) => "Šablóna {$key}");

    expect(TestPlan::keys())->toBe(['prep.addresses', 'web.contact'])
        ->and(TestPlan::has('web.contact'))->toBeTrue()
        ->and(TestPlan::has('web.nothing'))->toBeFalse()
        ->and($sections[0]['cases'][0])->toMatchArray(['key' => 'prep.addresses', 'emails' => ['Šablóna welcome'], 'cleanup' => null])
        ->and($sections[0]['cases'][0]['updateUrl'])->toEndWith('/admin/test-plan/prep.addresses')
        ->and($sections[1])->toMatchArray(['key' => 'web', 'description' => 'Stránky'])
        ->and($sections[1]['cases'][0]['cleanup'])->toBe('Zmaž');
});

it('records, clears and resets the outcomes', function () {
    TestPlan::record('prep.addresses', 'passed', '  ok  ', $this->user);
    TestPlan::record('web.contact', null, 'len poznámka', $this->user);

    $results = TestPlan::results();
    expect($results['prep.addresses'])->toMatchArray(['status' => 'passed', 'note' => 'ok', 'by' => 'Jana'])
        ->and($results['web.contact'])->toMatchArray(['status' => null, 'note' => 'len poznámka']);

    TestPlan::record('web.contact', null, ' ', $this->user);
    expect(TestPlanResult::count())->toBe(1);

    TestPlan::reset();
    expect(TestPlanResult::count())->toBe(0)->and(TestPlanResult::STATUSES)->toBe(['passed', 'failed', 'skipped']);
});
