<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance as FrameworkMaintenance;
use Illuminate\Support\Facades\Route;
use YSiteKit\Maintenance\Maintenance;
use YSiteKit\Maintenance\PreventRequestsDuringMaintenance;

beforeEach(function () {
    config(['y-site-kit.modules' => ['maintenance']]);
    Route::middleware(FrameworkMaintenance::class)->group(function () {
        Route::get('/akce/archiv', fn () => 'archiv');
        Route::get('/run-schedule', fn () => 'ran');
    });
});

afterEach(fn () => Maintenance::up());

it('puts the site down with a secret and up again', function () {
    expect(Maintenance::state())->toBe(['isOn' => false, 'bypassUrl' => null]);

    $secret = Maintenance::down();

    expect(Maintenance::isOn())->toBeTrue()
        ->and(Maintenance::secret())->toBe($secret)
        ->and(Maintenance::bypassUrl())->toBe(url($secret));
    $this->get('/akce/archiv')->assertStatus(503);

    Maintenance::up();

    expect(Maintenance::state()['isOn'])->toBeFalse();
    $this->get('/akce/archiv')->assertOk();
});

it('lets the bypass cookie through', function () {
    $secret = Maintenance::down();

    $this->withUnencryptedCookie('laravel_maintenance', Maintenance::bypassCookie($secret)->getValue())
        ->get('/akce/archiv')->assertOk()->assertSee('archiv');
});

it('takes a bypass link carrying a page to that page with the cookie', function () {
    $secret = Maintenance::down();

    $this->get("/{$secret}/akce/archiv?x=1")
        ->assertRedirect('http://localhost/akce/archiv?x=1')
        ->assertCookie('laravel_maintenance');
});

it('keeps the cron call answering', function () {
    Maintenance::down();

    $this->get('/run-schedule')->assertOk();
});

it('is Laravel\'s own middleware without the module', function () {
    config(['y-site-kit.modules' => []]);
    expect(app(FrameworkMaintenance::class))->not->toBeInstanceOf(PreventRequestsDuringMaintenance::class);

    config(['y-site-kit.modules' => ['maintenance']]);
    expect(app(FrameworkMaintenance::class))->toBeInstanceOf(PreventRequestsDuringMaintenance::class);
});
