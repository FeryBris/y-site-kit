<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use YSiteKit\Health\HealthController;
use YSiteKit\Scheduler\SchedulerHeartbeat;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/y-site-kit-health-'.uniqid();
    mkdir($this->dir);
    config(['y-site-kit.modules' => ['scheduler'], 'y-site-kit.scheduler.state_path' => $this->dir, 'y-site-kit.scheduler.stale_minutes' => 15]);
    Route::get('/health', HealthController::class)->name('health');
});

afterEach(function () {
    array_map('unlink', glob($this->dir.'/*'));
    rmdir($this->dir);
});

it('answers OK, never cached', function () {
    SchedulerHeartbeat::beat();

    $this->get('/health')
        ->assertOk()
        ->assertContent('OK')
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertHeader('Cache-Control', 'no-store, private');
});

it('answers 503 without details when the scheduler is stale', function () {
    SchedulerHeartbeat::beat();
    touch($this->dir.'/scheduler-heartbeat', now()->subMinutes(20)->getTimestamp());

    $this->get('/health')->assertStatus(503)->assertContent('ERROR');
});

it('answers 503 when the database is down', function () {
    DB::partialMock()->shouldReceive('select')->andThrow(new RuntimeException('down'));

    $this->get('/health')->assertStatus(503)->assertContent('ERROR');
});
