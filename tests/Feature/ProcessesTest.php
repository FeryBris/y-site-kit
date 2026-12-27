<?php

use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use YSiteKit\Health\Processes;
use YSiteKit\Health\SiteStatus;
use YSiteKit\Queue\QueueRunStats;
use YSiteKit\Queue\WorkerHeartbeat;
use YSiteKit\Scheduler\SchedulerHeartbeat;
use YSiteKit\SiteCheck\ServerChecks;

beforeEach(function () {
    $this->loadLaravelMigrations();
    $this->state = sys_get_temp_dir().'/y-site-kit-processes-'.getmypid();
    @mkdir($this->state);
    config([
        'y-site-kit.modules' => ['scheduler', 'queue'],
        'y-site-kit.scheduler.state_path' => $this->state,
        'y-site-kit.scheduler.stale_minutes' => 15,
        'y-site-kit.queue.worker_stale_minutes' => 5,
        'queue.default' => 'database',
        'queue.connections.database.driver' => 'database',
    ]);
    Processes::forgetReverb();
});

afterEach(function () {
    $this->app->maintenanceMode()->deactivate();
    array_map('unlink', glob($this->state.'/*') ?: []);
    @rmdir($this->state);
});

function heartbeatMinutesAgo(int $minutes): void
{
    SchedulerHeartbeat::beat();
    touch(config('y-site-kit.scheduler.state_path').'/scheduler-heartbeat', now()->subMinutes($minutes)->getTimestamp());
}

function readyJob(int $minutesAgo): void
{
    $at = now()->subMinutes($minutesAgo)->getTimestamp();
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => $at, 'created_at' => $at]);
}

function process(string $key): ?array
{
    return collect(Processes::check())->firstWhere('key', $key);
}

it('checks only what the site declares', function () {
    expect(Processes::needed())->toBe([])->and(Processes::check())->toBe([]);

    config(['y-site-kit.processes' => ['scheduler' => true, 'queue' => 'run-schedule', 'reverb' => false]]);
    expect(Processes::needed())->toBe(['scheduler' => true, 'queue' => 'run-schedule'])
        ->and(collect(Processes::check())->pluck('key')->all())->toBe(['scheduler', 'queue']);

    // An unknown queue mode isn't a need.
    config(['y-site-kit.processes' => ['queue' => 'cron']]);
    expect(Processes::needed())->toBe([]);
});

it('tells a scheduler that never ran, stopped or runs', function (?int $minutesAgo, string $status, ?string $reason) {
    config(['y-site-kit.processes' => ['scheduler' => true]]);
    if ($minutesAgo !== null) {
        heartbeatMinutesAgo($minutesAgo);
    }

    expect(process('scheduler'))->toMatchArray(['status' => $status, 'reason' => $reason]);
})->with([
    'never' => [null, 'warning', Processes::NEVER],
    'stopped' => [30, 'error', Processes::STALE],
    'runs' => [1, 'ok', null],
]);

it('tells a scheduler that runs while nothing calls /run-schedule - the queue is never worked', function () {
    config(['y-site-kit.processes' => ['scheduler' => true, 'queue' => 'run-schedule']]);
    heartbeatMinutesAgo(1);

    // E.g. Ploi's Scheduler (schedule:run) instead of the cron's /run-schedule.
    expect(process('queue'))->toMatchArray(['mode' => 'run-schedule', 'status' => 'error', 'reason' => Processes::NOT_CALLED]);

    QueueRunStats::runFinished(120, 30.0);
    expect(process('queue'))->toMatchArray(['status' => 'ok', 'reason' => null]);

    // A call long ago.
    $this->travel(20)->minutes();
    heartbeatMinutesAgo(1);
    expect(process('queue')['reason'])->toBe(Processes::NOT_CALLED);

    // Maintenance: /run-schedule only beats, so its calls don't count.
    $this->app->maintenanceMode()->activate([]);
    expect(process('queue')['status'])->toBe('ok');
});

it('says the queue stopped with the scheduler, and warns about a job waiting too long', function () {
    config(['y-site-kit.processes' => ['queue' => 'run-schedule'], 'y-site-kit.queue.wait_minutes' => 30]);
    heartbeatMinutesAgo(30);
    expect(process('queue'))->toMatchArray(['status' => 'error', 'reason' => Processes::STALE]);

    heartbeatMinutesAgo(1);
    QueueRunStats::runFinished(120, 30.0);
    readyJob(10);
    expect(process('queue')['status'])->toBe('ok');

    readyJob(45);
    expect(process('queue'))->toMatchArray(['status' => 'warning', 'reason' => Processes::WAITING]);

    // Delayed to later or taken by a run - not waiting.
    DB::table('jobs')->delete();
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->addHour()->getTimestamp(), 'created_at' => now()->subHours(3)->getTimestamp()]);
    expect(process('queue')['status'])->toBe('ok');
});

it('reads a declared worker by its heartbeat - kept without worker mode', function () {
    config(['y-site-kit.processes' => ['queue' => 'worker'], 'y-site-kit.queue.worker' => false]);
    expect(WorkerHeartbeat::isWorkerMode())->toBeFalse()
        ->and(WorkerHeartbeat::isWatched())->toBeTrue()
        ->and(process('queue'))->toMatchArray(['mode' => 'worker', 'status' => 'warning', 'reason' => Processes::NEVER]);

    event(new Looping('database', 'default,media'));
    expect(process('queue')['status'])->toBe('ok');

    touch($this->state.'/queue-worker-heartbeat', now()->subMinutes(10)->getTimestamp());
    expect(process('queue'))->toMatchArray(['status' => 'error', 'reason' => Processes::STALE]);
});

it('does not flag a worker that never ran where it is not watched', function () {
    config(['y-site-kit.processes' => ['queue' => 'worker'], 'y-site-kit.queue.worker_stale_minutes' => 0]);

    expect(process('queue'))->toMatchArray(['status' => 'ok', 'reason' => null]);
});

it('asks the Reverb server where it listens, briefly cached', function () {
    config([
        'y-site-kit.processes' => ['reverb' => true],
        'broadcasting.default' => 'reverb',
        'reverb.servers.reverb.host' => '0.0.0.0',
        'reverb.servers.reverb.port' => 8080,
    ]);
    $isUp = true;
    Http::fake(function () use (&$isUp) {
        return $isUp ? Http::response('{"health":"OK"}') : Http::response('', 502);
    });

    expect(process('reverb'))->toMatchArray(['status' => 'ok', 'reason' => null]);
    Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:8080/up');

    // Stopped: the cached answer until it expires.
    $isUp = false;
    expect(process('reverb')['status'])->toBe('ok');

    Processes::forgetReverb();
    expect(process('reverb'))->toMatchArray(['status' => 'error', 'reason' => Processes::DOWN]);
});

it('warns on production when the site needs Reverb but does not broadcast with it', function () {
    config(['y-site-kit.processes' => ['reverb' => true], 'broadcasting.default' => 'log']);
    Http::fake();

    expect(process('reverb'))->toMatchArray(['status' => 'ok', 'reason' => Processes::OFF]);

    $this->app['env'] = 'production';
    expect(process('reverb'))->toMatchArray(['status' => 'warning', 'reason' => Processes::OFF]);
    Http::assertNothingSent();
    $this->app['env'] = 'testing';
});

it('puts the declared processes into the status checks', function () {
    config([
        'y-site-kit.processes' => ['scheduler' => true, 'queue' => 'run-schedule', 'reverb' => true],
        'broadcasting.default' => 'reverb',
    ]);
    Http::fake(['*' => Http::response('', 502)]);
    heartbeatMinutesAgo(1);

    $status = new class extends SiteStatus {};
    $checks = collect($status->read()['checks']);

    expect($checks->where('key', 'queue'))->toHaveCount(1)
        ->and($checks->firstWhere('key', 'queue')['status'])->toBe('error')
        ->and($checks->firstWhere('key', 'queue')['detail'])->toContain('nothing works the queue')
        ->and($checks->firstWhere('key', 'reverb')['status'])->toBe('error');
});

it('lists the queue and Reverb in Kontrola webu', function () {
    app()->setLocale('sk');
    config([
        'y-site-kit.processes' => ['scheduler' => true, 'queue' => 'worker', 'reverb' => true],
        'broadcasting.default' => 'log',
    ]);
    heartbeatMinutesAgo(1);

    $results = collect((new ServerChecks)->run())->where('group', 'Cron a fronta')->keyBy('label');

    expect($results->keys()->all())->toBe(['Plánovač (cron)', 'Fronta (queue:work)', 'Reverb (živé aktualizácie)'])
        ->and($results['Fronta (queue:work)'])->toMatchArray(['status' => 'warning', 'detail' => 'Ešte nebežal - beží worker (php artisan queue:work)?'])
        ->and($results['Reverb (živé aktualizácie)']['detail'])->toBe('Nepoužíva sa - BROADCAST_CONNECTION = log');
});
