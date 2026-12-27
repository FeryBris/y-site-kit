<?php

use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use YSiteKit\Queue\QueuedEmails;
use YSiteKit\Queue\QueueJobs;
use YSiteKit\Queue\QueueRunMarker;
use YSiteKit\Queue\QueueRunStats;
use YSiteKit\Queue\RunQueueController;

class QueueTestEmail extends Notification {}

class QueueTestMail extends Mailable {}

beforeEach(function () {
    $this->loadLaravelMigrations();
    $this->state = sys_get_temp_dir().'/y-site-kit-queue-'.getmypid();
    @mkdir($this->state);
    config([
        'y-site-kit.modules' => ['scheduler', 'queue'],
        'y-site-kit.scheduler.state_path' => $this->state,
        'y-site-kit.queue.secret' => 'cron-secret',
        'y-site-kit.queue.ip' => null,
        'y-site-kit.queue.time_budget' => 15,
    ]);
    Route::get('/run-schedule', RunQueueController::class);
    QueueJobs::labelUsing(null);
});

afterEach(function () {
    $this->app->maintenanceMode()->deactivate();
    array_map('unlink', glob($this->state.'/*') ?: []);
    @rmdir($this->state);
});

function job(string $class, string $table = 'jobs'): void
{
    $payload = json_encode(['displayName' => $class]);
    $table === 'jobs'
        ? DB::table('jobs')->insert(['queue' => 'default', 'payload' => $payload, 'attempts' => 0, 'available_at' => time(), 'created_at' => time()])
        : DB::table('failed_jobs')->insert(['uuid' => (string) str()->uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => $payload, 'exception' => "RuntimeException: Broken\n#0 trace", 'failed_at' => now()]);
}

it('rejects a call without the secret or from another IP', function () {
    $this->get('/run-schedule?key=wrong')->assertForbidden();

    config(['y-site-kit.queue.ip' => '10.0.0.1, 10.0.0.2']);
    $this->get('/run-schedule?key=cron-secret')->assertForbidden();
});

it('runs and counts the run, and skips one while the previous is busy', function () {
    $this->get('/run-schedule?key=cron-secret')->assertOk()->assertJson(['status' => 'success']);

    $lock = Cache::lock('run-schedule', 60);
    $lock->get();
    $this->get('/run-schedule?key=cron-secret')->assertStatus(202)->assertJson(['status' => 'busy']);
    $lock->release();

    $summary = QueueRunStats::summary();
    expect($summary['today']['runs'])->toBe(1)
        ->and($summary['today']['busy'])->toBe(1)
        ->and($summary['lastRun']['ms'])->toBeInt();
});

it('says when the previous run was killed, once', function () {
    file_put_contents(QueueRunMarker::path(), (string) now()->subMinutes(2)->timestamp);
    Log::spy();

    $this->get('/run-schedule?key=cron-secret')->assertOk();
    $this->get('/run-schedule?key=cron-secret')->assertOk();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'did not finish'))->once();
    expect(file_get_contents(QueueRunMarker::path()))->toBe('');
});

it('keeps only the heartbeat during maintenance', function () {
    // The maintenance module's middleware lets /run-schedule through.
    config(['y-site-kit.modules' => ['scheduler', 'queue', 'maintenance']]);
    $this->app->maintenanceMode()->activate([]);

    $this->get('/run-schedule?key=cron-secret')->assertOk()->assertJson(['status' => 'maintenance']);

    expect(QueueRunStats::summary()['today']['runs'])->toBe(0);
});

it('lists waiting and failed jobs, named by the site', function () {
    job(QueueTestEmail::class);
    job('App\\Jobs\\MakeImageVariants');
    job(QueueTestEmail::class, 'failed_jobs');
    QueueJobs::labelUsing(fn (string $class) => $class === QueueTestEmail::class ? 'E-mail: Test' : null);

    expect(QueueJobs::waiting()->pluck('name')->all())->toBe(['E-mail: Test', 'MakeImageVariants'])
        ->and(QueueJobs::failed()->first()['error'])->toBe('RuntimeException: Broken')
        ->and(QueueJobs::totals())->toMatchArray(['waiting' => 2, 'running' => 0, 'failed' => 1, 'failedDay' => 1])
        ->and(QueueJobs::counts())->toBe(['default' => 2]);
});

it('picks the e-mails out of the queue - notifications and Mailables', function () {
    job(QueueTestEmail::class);
    job('App\\Jobs\\MakeImageVariants');
    job(QueueTestMail::class);
    job(QueueTestEmail::class, 'failed_jobs');

    expect(QueuedEmails::waiting()->pluck('class')->all())->toBe([QueueTestEmail::class, QueueTestMail::class])
        ->and(QueuedEmails::failed()->first()['error'])->toBe('RuntimeException: Broken');
});
