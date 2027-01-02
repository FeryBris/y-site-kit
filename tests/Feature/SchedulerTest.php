<?php

use Illuminate\Support\Facades\Cache;
use YSiteKit\Errors\ErrorLog;
use YSiteKit\Health\HealthChecks;
use YSiteKit\Scheduler\ScheduleCatchUp;
use YSiteKit\Scheduler\SchedulerHeartbeat;
use YSiteKit\Scheduler\SchedulerStoppedException;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/y-site-kit-'.uniqid();
    mkdir($this->dir);
    config(['y-site-kit.scheduler.state_path' => $this->dir, 'y-site-kit.scheduler.stale_minutes' => 15]);
});

afterEach(function () {
    array_map('unlink', glob($this->dir.'/*'));
    rmdir($this->dir);
});

function lastBeatMinutesAgo(int $minutes): void
{
    SchedulerHeartbeat::beat();
    touch(config('y-site-kit.scheduler.state_path').'/scheduler-heartbeat', now()->subMinutes($minutes)->getTimestamp());
}

it('has no scheduler check without the module', function () {
    config(['y-site-kit.modules' => []]);

    expect(HealthChecks::run())->toHaveKeys(['database', 'cache'])->not->toHaveKey('scheduler');
});

it('fails the scheduler check when the cron stopped', function (int $minutesAgo, bool $passes) {
    config(['y-site-kit.modules' => ['scheduler']]);
    lastBeatMinutesAgo($minutesAgo);

    expect(HealthChecks::run()['scheduler'])->toBe($passes);
})->with([
    'just ran' => [1, true],
    'stopped' => [20, false],
]);

it('passes while the cron has never run, and with watching off', function () {
    config(['y-site-kit.modules' => ['scheduler']]);
    expect(SchedulerHeartbeat::isStale())->toBeFalse();

    lastBeatMinutesAgo(60);
    config(['y-site-kit.scheduler.stale_minutes' => 0]);
    expect(SchedulerHeartbeat::isStale())->toBeFalse();
});

it('reports a stopped cron to the errors module, at most every 10 minutes', function () {
    $this->loadLaravelMigrations();
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    config(['y-site-kit.modules' => ['scheduler', 'errors']]);
    lastBeatMinutesAgo(30);

    SchedulerHeartbeat::check();
    SchedulerHeartbeat::check();

    $log = ErrorLog::sole();
    expect($log->class)->toBe(SchedulerStoppedException::class)->and($log->occurrences)->toBe(1);
});

it('starts the clock on the first check when the cron never ran', function () {
    config(['y-site-kit.modules' => ['scheduler', 'errors']]);

    SchedulerHeartbeat::check();

    expect(SchedulerHeartbeat::lastRun())->not->toBeNull();
});

it('reports nothing without the errors module', function () {
    config(['y-site-kit.modules' => ['scheduler']]);
    lastBeatMinutesAgo(30);

    SchedulerHeartbeat::check();

    expect(Cache::has('scheduler-heartbeat:checked'))->toBeFalse();
});

it('finds a class a failed job needs but the code no longer has', function () {
    $gone = 'App\\Notifications\\MonthlyVisitsReportMail';
    $command = 'O:48:"Illuminate\\Notifications\\SendQueuedNotifications":1:{s:12:"notification";O:'.strlen($gone).':"'.$gone.'":0:{}}';
    $payload = fn (string $command) => json_encode(['data' => ['commandName' => 'x', 'command' => $command]]);

    expect(\YSiteKit\Scheduler\SchedulerController::missingClass($payload($command)))->toBe($gone)
        ->and(\YSiteKit\Scheduler\SchedulerController::missingClass($payload('O:48:"Illuminate\\Notifications\\SendQueuedNotifications":0:{}')))->toBeNull()
        ->and(\YSiteKit\Scheduler\SchedulerController::missingClass('{"data":{}}'))->toBeNull()
        // A class name inside a string value is text, not an object.
        ->and(\YSiteKit\Scheduler\SchedulerController::missingClass($payload('s:20:"O:3:"Foo":0:{} text";')))->toBeNull();
});

it('runs a task at the first run after its time, once', function () {
    $this->travelTo(now()->setTime(3, 0));
    expect(ScheduleCatchUp::isDue('prune', '15 4 * * *'))->toBeTrue(); // never ran

    ScheduleCatchUp::markRan('prune');
    expect(ScheduleCatchUp::isDue('prune', '15 4 * * *'))->toBeFalse()
        ->and(ScheduleCatchUp::lastRun('prune')?->getTimestamp())->toBe(now()->getTimestamp());

    // The hourly cron call after 04:15.
    $this->travelTo(now()->setTime(5, 0));
    expect(ScheduleCatchUp::isDue('prune', '15 4 * * *'))->toBeTrue();

    ScheduleCatchUp::markRan('prune');
    $this->travelTo(now()->setTime(23, 59));
    expect(ScheduleCatchUp::isDue('prune', '15 4 * * *'))->toBeFalse();
});
