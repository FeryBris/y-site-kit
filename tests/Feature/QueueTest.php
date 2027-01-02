<?php

use Illuminate\Bus\Queueable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use YSiteKit\Errors\ErrorLog;
use YSiteKit\Queue\FailedJobs;
use YSiteKit\Queue\JobHistory;
use YSiteKit\Queue\QueuedEmails;
use YSiteKit\Queue\QueueJobs;
use YSiteKit\Queue\QueueRunMarker;
use YSiteKit\Queue\QueueRunStats;
use YSiteKit\Queue\QueueWaitAlert;
use YSiteKit\Queue\QueueWaitingTooLong;
use YSiteKit\Queue\RunQueueController;
use YSiteKit\Queue\WorkerHeartbeat;
use YSiteKit\Scheduler\SchedulerHeartbeat;

class QueueTestEmail extends Notification {}

class QueueTestMail extends Mailable {}

/** Stands in for queue:work and keeps the options of each call. */
class QueueTestWorker extends Command
{
    protected $signature = 'queue:work {connection?} {--queue=} {--stop-when-empty} {--sleep=3} {--max-time=0} {--max-jobs=0}';

    /** @var list<array<string, mixed>> */
    public array $runs = [];

    public function handle(): int
    {
        $this->runs[] = $this->options();

        return self::SUCCESS;
    }
}

function queueTestFakeWorker(): QueueTestWorker
{
    $worker = new QueueTestWorker;
    app(Kernel::class)->registerCommand($worker);

    return $worker;
}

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

it('says so in the log during maintenance, beats, and runs nothing; a wrong key stays a 403', function () {
    config(['y-site-kit.modules' => ['scheduler', 'queue', 'maintenance']]);
    $this->app->maintenanceMode()->activate([]);
    $worker = queueTestFakeWorker();

    $this->get('/run-schedule?key=wrong')->assertForbidden();

    Log::spy();
    $this->get('/run-schedule?key=cron-secret')->assertOk()->assertJson(['status' => 'maintenance']);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message) => str_contains($message, 'maintenance mode'));
    Log::shouldNotHaveReceived('info', fn (string $message) => str_contains($message, 'still running'));
    expect(SchedulerHeartbeat::lastRun())->not->toBeNull()
        ->and($worker->runs)->toBe([]);
});

it('works image variants only with half the time budget left', function () {
    config(['queue.default' => 'database']);
    dispatch(fn () => null)->onQueue(RunQueueController::MEDIA_QUEUE);

    config(['y-site-kit.queue.time_budget' => 1]);
    $this->get('/run-schedule?key=cron-secret')->assertOk();
    expect(DB::table('jobs')->count())->toBe(1);

    config(['y-site-kit.queue.time_budget' => 600]);
    $this->get('/run-schedule?key=cron-secret')->assertOk();
    expect(DB::table('jobs')->count())->toBe(0);
});

it('does not let the worker sleep on an empty queue', function () {
    $worker = queueTestFakeWorker();

    $this->get('/run-schedule?key=cron-secret')->assertOk();

    // The worker's default --sleep=3 held every idle run for 3 s.
    expect($worker->runs)->toHaveCount(1)
        ->and($worker->runs[0]['sleep'])->toBe(0);
});

it('logs a run only when it did something', function () {
    config(['queue.default' => 'database']);
    Log::spy();

    $this->get('/run-schedule?key=cron-secret')->assertOk();
    Log::shouldNotHaveReceived('info', fn (string $message) => str_contains($message, 'Queue run'));

    dispatch(fn () => null);
    $this->get('/run-schedule?key=cron-secret')->assertOk();
    Log::shouldHaveReceived('info')->withArgs(fn (string $message) => str_contains($message, 'finished'))->once();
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

it('with a worker daemon runs only the scheduler and leaves the queue to the worker', function () {
    config(['y-site-kit.queue.worker' => true, 'queue.default' => 'database']);
    job(QueueTestEmail::class);

    $this->get('/run-schedule?key=cron-secret')->assertOk()->assertJson(['status' => 'success']);

    expect(DB::table('jobs')->count())->toBe(1)
        ->and(QueueRunStats::summary()['today']['runs'])->toBe(1);
});

it('tells a stopped worker by its heartbeat', function () {
    config(['y-site-kit.queue.worker' => true, 'y-site-kit.queue.worker_stale_minutes' => 5, 'queue.default' => 'redis']);

    expect(WorkerHeartbeat::lastSeen())->toBeNull()->and(WorkerHeartbeat::isStale())->toBeFalse();

    event(new Looping('redis', 'default,media'));
    expect(WorkerHeartbeat::worker())->toBe('redis: default,media')->and(WorkerHeartbeat::isStale())->toBeFalse();

    // Another connection's worker (e.g. a one-off queue:work --connection=database) doesn't count.
    WorkerHeartbeat::beat('database', 'default');
    expect(WorkerHeartbeat::worker())->toBe('redis: default,media');

    touch(sys_get_temp_dir().'/y-site-kit-queue-'.getmypid().'/queue-worker-heartbeat', now()->subMinutes(10)->timestamp);
    expect(WorkerHeartbeat::isStale())->toBeTrue();
});

it('reads the jobs table, and a worker on Redis by its sizes', function () {
    config(['queue.default' => 'database', 'queue.connections.database.driver' => 'database']);
    job(QueueTestEmail::class);
    expect(QueueJobs::counts())->toBe(['default' => 1])->and(QueueJobs::waiting())->toHaveCount(1);

    // A worker on Redis: its sizes, no list.
    config(['y-site-kit.queue.worker' => true, 'queue.default' => 'redis', 'queue.connections.redis.driver' => 'redis']);
    expect(QueueJobs::isDatabase())->toBeFalse()->and(QueueJobs::waiting())->toBeEmpty();
});

it('prunes failed jobs older than the kept days', function () {
    config(['queue.failed.driver' => 'database-uuids', 'queue.failed.database' => config('database.default'), 'queue.failed.table' => 'failed_jobs']);
    app()->forgetInstance('queue.failer');
    $row = fn ($at) => ['uuid' => (string) str()->uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'RuntimeException', 'failed_at' => $at];
    DB::table('failed_jobs')->insert([$row(now()->subDays(31)), $row(now()->subDays(29))]);

    expect(FailedJobs::pruneOld())->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(1);

    config(['y-site-kit.queue.failed_days' => 0]);
    expect(FailedJobs::pruneOld())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(1);
});

class QueueHistoryJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1;

    public function __construct(public bool $breaks = false) {}

    public function handle(): void
    {
        if ($this->breaks) {
            throw new RuntimeException("Mail server said no\nand more");
        }
    }
}

it('keeps a history of the jobs that ran, done or failed', function () {
    config(['queue.default' => 'database', 'queue.connections.database.table' => 'jobs', 'queue.failed.driver' => 'null']);
    QueueHistoryJob::dispatch();
    QueueHistoryJob::dispatch(true);
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true]);

    $history = JobHistory::recent();

    expect($history)->toHaveCount(2)
        ->and($history->pluck('status')->sort()->values()->all())->toBe(['done', 'failed'])
        ->and($history->firstWhere('status', 'failed')['error'])->toBe('RuntimeException: Mail server said no')
        ->and($history->first()['job'])->toBe('QueueHistoryJob')
        ->and($history->first()['ms'])->toBeInt();
});

it('reports a stuck queue once, as an error', function () {
    config(['y-site-kit.modules' => ['scheduler', 'queue', 'errors'], 'queue.default' => 'database', 'y-site-kit.queue.alert_minutes' => 120]);
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    Cache::forget('queue-wait-alert:checked');
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->subMinutes(90)->getTimestamp(), 'created_at' => now()->subMinutes(90)->getTimestamp()]);

    expect(QueueWaitAlert::check())->toBeNull();

    Cache::forget('queue-wait-alert:checked');
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->subMinutes(150)->getTimestamp(), 'created_at' => now()->subMinutes(150)->getTimestamp()]);

    expect(QueueWaitAlert::check())->not->toBeNull()
        ->and(ErrorLog::where('class', QueueWaitingTooLong::class)->count())->toBe(1)
        // Checked again within 15 minutes: nothing.
        ->and(QueueWaitAlert::check())->toBeNull();
});

it('names the cause of a stuck queue when the scheduler runs but nothing works the queue', function () {
    // Nothing known yet: the usual hint.
    expect(QueueWaitAlert::cause())->toBeNull();

    SchedulerHeartbeat::beat();
    expect(QueueWaitAlert::cause())->toContain('nothing works the queue (/run-schedule: never)')->toContain('QUEUE_WORKER=true');

    QueueRunStats::runFinished(120, 20.0);
    expect(QueueWaitAlert::cause())->toBeNull();

    config(['y-site-kit.queue.worker' => true]);
    expect(QueueWaitAlert::cause())->toBeNull();
});

it('sums the history per job, slowest first, and leaves quiet jobs out', function () {
    $state = config('y-site-kit.scheduler.state_path');
    $entry = fn (string $job, int $ms, string $status = 'done') => ['job' => $job, 'queue' => 'default', 'at' => now()->toIso8601String(), 'ms' => $ms, 'status' => $status, 'error' => null];
    file_put_contents($state.'/job-history.json', json_encode([
        $entry('SendMail', 100), $entry('SendMail', 300), $entry('SendMail', 50, 'failed'), $entry('Rebuild', 2000),
    ]));

    $jobs = JobHistory::byJob();

    expect($jobs->pluck('job')->all())->toBe(['Rebuild', 'SendMail'])
        ->and($jobs[1])->toMatchArray(['runs' => 3, 'failed' => 1, 'avgMs' => 150, 'maxMs' => 300]);

    @unlink($state.'/job-history.json');
    config(['queue.default' => 'database', 'queue.failed.driver' => 'null', 'y-site-kit.queue.quiet_jobs' => ['QueueHistoryJob']]);
    QueueHistoryJob::dispatch();
    QueueHistoryJob::dispatch(true);
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true]);

    expect(JobHistory::recent()->pluck('status')->all())->toBe(['failed']);
});

class QueueTaggedJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use SerializesModels;

    public function __construct(public User $user) {}

    public function handle(): void {}
}

it('tags each job with the records it carries, to find a record\'s jobs', function () {
    $this->loadLaravelMigrations();
    config(['queue.default' => 'database', 'queue.connections.database.table' => 'jobs', 'queue.failed.driver' => 'null']);
    $user = User::forceCreate(['name' => 'X', 'email' => 'x@example.test', 'password' => 'x']);
    QueueTaggedJob::dispatch($user);
    QueueHistoryJob::dispatch();
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true]);

    expect(JobHistory::recent()->firstWhere('job', 'QueueTaggedJob')['tags'])->toBe(["User:{$user->id}"])
        ->and(JobHistory::recent()->firstWhere('job', 'QueueHistoryJob')['tags'])->toBe([])
        ->and(JobHistory::forTag("User:{$user->id}")->pluck('job')->all())->toBe(['QueueTaggedJob']);
});
