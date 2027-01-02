<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use YSiteKit\Admin\AdminAreas;
use YSiteKit\Admin\SiteTexts;
use YSiteKit\Audit\AuditLog;
use YSiteKit\Backups\DatabaseBackup;
use YSiteKit\Errors\ErrorLog;
use YSiteKit\Errors\ErrorsController;
use YSiteKit\Mail\EmailLog;
use YSiteKit\Maintenance\MaintenanceActions;
use YSiteKit\Maintenance\MaintenanceController;
use YSiteKit\Performance\SlowLog;
use YSiteKit\Scheduler\RecordsTaskRuns;
use YSiteKit\Scheduler\ScheduleCatchUp;
use YSiteKit\Scheduler\SchedulerController;
use YSiteKit\Tests\Fixtures\TestAdminPages;

/** A site's checked links (its LinkChecker's model). */
class AdminAreasSystemLinkCheck extends Model
{
    protected $table = 'link_checks';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['sources' => 'array', 'checked_at' => 'datetime'];
    }

    #[Scope]
    protected function broken(Builder $query): void
    {
        $query->where('failures', '>=', 2);
    }
}

/** A site's own Plánovač runs. */
class AdminAreasSystemHooks implements RecordsTaskRuns
{
    /** @var array<string, array{status: string, runtime: ?float}> */
    public static array $recorded = [];

    public function last(Event $event): ?array
    {
        return $event->description === 'sitemap:generate'
            ? ['at' => now()->subMinute(), 'status' => 'failed', 'runtime' => 1.5]
            : null;
    }

    public function record(Event $event, string $status, ?float $runtime = null): void
    {
        self::$recorded[(string) $event->description] = ['status' => $status, 'runtime' => $runtime];
    }
}

beforeEach(function () {
    $this->loadLaravelMigrations();
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    $this->state = sys_get_temp_dir().'/y-site-kit-areas-'.getmypid();
    @mkdir($this->state);
    config([
        'y-site-kit.modules' => ['errors', 'mail-log', 'audit', 'scheduler', 'queue', 'backups', 'sitemap'],
        'y-site-kit.admin_pages' => TestAdminPages::class,
        'y-site-kit.scheduler.state_path' => $this->state,
        'y-site-kit.queue.time_budget' => 15,
        'site' => [],
        'queue.failed.database' => config('database.default'),
    ]);
    app()->setLocale('sk');

    // As a site adds them: inside its admin group (prefix, names, middleware).
    Route::middleware('web')->prefix('admin/system')->name('admin.')->group(function () {
        Route::ySiteKitArea(AdminAreas::ERRORS);
        Route::ySiteKitArea(AdminAreas::SCHEDULER);
        Route::ySiteKitArea(AdminAreas::MAINTENANCE);
    });
    app('router')->getRoutes()->refreshNameLookups();
});

afterEach(function () {
    array_map('unlink', glob($this->state.'/*') ?: []);
    @rmdir($this->state);
});

// The site's texts (texts of its lang files, its own wording under site.)

it('speaks in the site\'s texts, its own wording first', function () {
    app('translator')->addLines(['scheduler.busy' => 'Beží', 'audit.types.User' => 'Používateľ'], 'sk');
    expect(SiteTexts::get('scheduler.busy'))->toBe('Beží');

    app('translator')->addLines(['site.scheduler.busy' => 'Plánovač práve beží', 'site.audit_types.Hook' => 'Háčik'], 'sk');
    expect(SiteTexts::get('scheduler.busy'))->toBe('Plánovač práve beží')
        ->and(SiteTexts::list('audit.types', 'audit_types'))->toBe(['User' => 'Používateľ', 'Hook' => 'Háčik']);
});

it('names the resource each area\'s controller renders', function () {
    expect(AdminAreas::resourceOf(SchedulerController::class))->toBe('admin.scheduler')
        ->and(AdminAreas::resourceOf(ErrorsController::class))->toBe('admin.errors')
        ->and(AdminAreas::resourceOf(MaintenanceController::class))->toBe('admin.maintenance')
        ->and(collect(AdminAreas::CONTROLLERS)->map(fn (string $class) => AdminAreas::resourceOf($class))->all())
        ->toBe(['admin.weak-passwords', 'admin.threat-patterns', 'admin.sent-emails', 'admin.errors', 'admin.scheduler', 'admin.maintenance', 'admin.redirects', 'admin.logs', 'admin.test-plan'])
        ->and(AdminAreas::resourceOf(SiteTexts::class))->toBeNull()
        ->and(AdminAreas::resourceOf(null))->toBeNull();
});

// Systém > Chyby (errors)

it('adds the errors routes inside the site\'s group', function () {
    expect(route('admin.errors.index', absolute: false))->toBe('/admin/system/errors')
        ->and(route('admin.errors.resolve', 5, absolute: false))->toBe('/admin/system/errors/5/resolve')
        ->and(route('admin.errors.destroy-resolved', absolute: false))->toBe('/admin/system/errors/resolved')
        ->and(Route::getRoutes()->getByName('admin.errors.resolve')->methods())->toBe(['POST'])
        ->and(Route::getRoutes()->getByName('admin.errors.destroy-resolved')->methods())->toBe(['DELETE']);
});

function adminAreasError(string $message, array $attributes = []): ErrorLog
{
    return ErrorLog::create([
        'fingerprint' => sha1($message), 'class' => RuntimeException::class, 'message' => $message,
        'file' => 'app/Foo.php', 'line' => 12, 'url' => 'https://site.test/foo', 'method' => 'GET',
        'occurrences' => 1, 'first_seen_at' => now(), 'last_seen_at' => now(), ...$attributes,
    ]);
}

it('lists the open errors, newest on top, and marks one resolved or open again', function () {
    $old = adminAreasError('Old', ['last_seen_at' => now()->subDay()]);
    $new = adminAreasError('New');
    adminAreasError('Done', ['resolved_at' => now()]);

    $this->get(route('admin.errors.index'))
        ->assertOk()
        ->assertJsonPath('page', 'admin.errors.index')
        ->assertJsonPath('props.filters', ['status' => 'open'])
        ->assertJsonPath('props.counts', ['open' => 2, 'resolved' => 1])
        ->assertJsonPath('props.items.0.message', 'New')
        ->assertJsonPath('props.items.0.location', 'app/Foo.php:12')
        ->assertJsonPath('props.items.0.resolveUrl', route('admin.errors.resolve', $new))
        ->assertJsonPath('props.items.0.isResolved', false)
        ->assertJsonPath('props.items.1.message', 'Old')
        ->assertJsonPath('props.brokenLinks', []);

    $this->get(route('admin.errors.index', ['status' => 'resolved']))->assertJsonCount(1, 'props.items');
    $this->get(route('admin.errors.index', ['status' => 'all']))->assertJsonCount(3, 'props.items');

    $this->post(route('admin.errors.resolve', $old))->assertRedirect();
    expect($old->fresh()->resolved_at)->not->toBeNull();
    $this->post(route('admin.errors.resolve', $old));
    expect($old->fresh()->resolved_at)->toBeNull();
});

it('deletes every resolved error at once, keeping the open ones', function () {
    app('translator')->addLines(['errors.deleted_resolved' => 'Zmazané: :count'], 'sk');
    adminAreasError('First', ['resolved_at' => now()]);
    adminAreasError('Second');

    $this->delete(route('admin.errors.destroy-resolved'))
        ->assertRedirect()
        ->assertSessionHas('notifications', [['type' => 'success', 'message' => 'Zmazané: 1']]);
    expect(ErrorLog::pluck('message')->all())->toBe(['Second']);
});

it('shows what else the error\'s request did: its e-mails and changed records, named as in Záznam zmien', function () {
    app('translator')->addLines(['audit.actions.updated' => 'Zmenené', 'audit.types.User' => 'Používateľ'], 'sk');
    app('translator')->addLines(['site.audit_actions.updated' => 'Upravené'], 'sk');
    adminAreasError('Boom', ['request_id' => 'req-1']);
    EmailLog::create(['notification_class' => 'mail', 'channel' => 'mail', 'to' => 'a@example.test', 'subject' => 'Potvrdenie', 'request_id' => 'req-1', 'sent_at' => now()->subSecond()]);
    EmailLog::create(['notification_class' => 'mail', 'channel' => 'mail', 'subject' => 'Iná požiadavka', 'request_id' => 'req-2', 'sent_at' => now()]);
    $user = User::forceCreate(['name' => 'Jana', 'email' => 'jana@example.test', 'password' => 'x']);
    $this->actingAs($user);
    Context::add('request_id', 'req-1');
    AuditLog::record('updated', $user, 'Účet');
    Context::flush();

    $this->get(route('admin.errors.index'))
        ->assertJsonCount(2, 'props.items.0.during')
        ->assertJsonPath('props.items.0.during.0.kind', 'E-mail')
        ->assertJsonPath('props.items.0.during.0.text', 'Potvrdenie → a@example.test')
        ->assertJsonPath('props.items.0.during.1.kind', 'Upravené')
        ->assertJsonPath('props.items.0.during.1.text', 'Používateľ Účet · Jana');
});

it('lists slow queries and the other services the site called, flagging one that keeps failing', function () {
    config(['y-site-kit.http.alert_failures' => 2, 'y-site-kit.slow.query_ms' => 1000]);
    SlowLog::add(SlowLog::QUERY, 'select * from articles where id = ?', 2100, 'web.articles.show');
    Http::fake(['api.example.test/*' => Http::response('ok'), 'down.example.test/*' => Http::response('', 503)]);
    Http::get('https://api.example.test/a');
    Http::get('https://down.example.test/a');
    Http::get('https://down.example.test/a');

    $response = $this->get(route('admin.errors.index'))
        ->assertJsonCount(0, 'props.slow.requests')
        ->assertJsonCount(2, 'props.services')
        ->assertJsonPath('props.services.0.host', 'down.example.test')
        ->assertJsonPath('props.services.0.isFailing', true)
        ->assertJsonPath('props.services.1.isFailing', false);
    expect(collect($response->json('props.slow.queries'))->first())
        ->toMatchArray(['key' => 'select * from articles where id = ?', 'maxMs' => 2100]);
});

it('lists the broken links from the site\'s link model', function () {
    app('translator')->addLines(['links.not_checked' => 'Ešte neoverený'], 'sk');
    Schema::create('link_checks', function (Blueprint $table) {
        $table->id();
        $table->string('url');
        $table->json('sources')->nullable();
        $table->unsignedSmallInteger('status')->nullable();
        $table->string('error')->nullable();
        $table->unsignedInteger('failures')->default(0);
        $table->timestamp('checked_at')->nullable();
        $table->timestamps();
    });
    AdminAreasSystemLinkCheck::create(['url' => 'https://b.test', 'status' => 404, 'failures' => 2, 'sources' => ['Článok X'], 'checked_at' => now()]);
    AdminAreasSystemLinkCheck::create(['url' => 'https://a.test', 'failures' => 3]);
    AdminAreasSystemLinkCheck::create(['url' => 'https://ok.test', 'status' => 500, 'failures' => 1]);

    expect(ErrorsController::linkModel())->toBeNull();
    config(['y-site-kit.errors.link_model' => AdminAreasSystemLinkCheck::class]);
    expect(ErrorsController::linkModel())->toBe(AdminAreasSystemLinkCheck::class);

    $this->get(route('admin.errors.index'))
        ->assertJsonCount(2, 'props.brokenLinks')
        ->assertJsonPath('props.brokenLinks.0.url', 'https://a.test')
        ->assertJsonPath('props.brokenLinks.0.problem', 'Ešte neoverený')
        ->assertJsonPath('props.brokenLinks.0.checkedAt', null)
        ->assertJsonPath('props.brokenLinks.1.problem', 'HTTP 404')
        ->assertJsonPath('props.brokenLinks.1.sources', ['Článok X'])
        ->assertJsonPath('props.brokenLinks.1.checkedAt', now()->format('d.m.Y H:i'));
});

// Systém > Plánovač a fronta (scheduler)

function adminAreasSchedule(): void
{
    app('translator')->addLines([
        'scheduler.daily' => 'denne o :time',
        'scheduler.descriptions.sitemap:generate' => 'Znova vytvorí sitemapu.',
        'scheduler.ran' => 'Hotovo: :task',
        'scheduler.busy' => 'Beží',
        'scheduler.run_failed' => 'Zlyhalo: :task - :error',
    ], 'sk');
    app('translator')->addLines(['site.scheduler_tasks.prune:old' => 'Zmaže staré záznamy.'], 'sk');
    $schedule = app(Schedule::class);
    $schedule->call(fn () => null)->name('sitemap:generate')->dailyAt('4:15');
    $schedule->call(fn () => Cache::put('pruned', true))->name('prune:old')->dailyAt('3:00');
    $schedule->call(fn () => throw new RuntimeException('Disk full'))->name('broken:task')->dailyAt('2:00');
}

function adminAreasFailedJob(): string
{
    $uuid = (string) Str::uuid();
    DB::table('failed_jobs')->insert([
        'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default',
        'payload' => json_encode(['uuid' => $uuid, 'displayName' => 'App\\Jobs\\RebuildSitemap', 'attempts' => 3]),
        'exception' => "RuntimeException: Connection refused\n#0 trace", 'failed_at' => now(),
    ]);

    return $uuid;
}

it('adds the scheduler routes inside the site\'s group', function () {
    $uuid = (string) Str::uuid();

    expect(route('admin.scheduler.index', absolute: false))->toBe('/admin/system/scheduler')
        ->and(route('admin.scheduler.run', 'prune:old', absolute: false))->toBe('/admin/system/scheduler/tasks/prune:old/run')
        ->and(route('admin.scheduler.jobs.destroy', 5, absolute: false))->toBe('/admin/system/scheduler/jobs/5')
        ->and(route('admin.scheduler.failed.retry-all', absolute: false))->toBe('/admin/system/scheduler/failed/retry')
        ->and(route('admin.scheduler.failed.flush', absolute: false))->toBe('/admin/system/scheduler/failed')
        ->and(route('admin.scheduler.failed.retry', $uuid, absolute: false))->toBe("/admin/system/scheduler/failed/{$uuid}/retry")
        ->and(route('admin.scheduler.failed.destroy', $uuid, absolute: false))->toBe("/admin/system/scheduler/failed/{$uuid}");
});

it('lists every scheduled task with its own schedule, words, last and next run', function () {
    $this->travelTo(now()->setTime(12, 0));
    adminAreasSchedule();
    ScheduleCatchUp::markRan('sitemap:generate');

    $response = $this->get(route('admin.scheduler.index'))
        ->assertOk()
        ->assertJsonPath('page', 'admin.scheduler.index')
        ->assertJsonPath('urls', ['retryAll' => route('admin.scheduler.failed.retry-all'), 'deleteAll' => route('admin.scheduler.failed.flush')])
        ->assertJsonPath('props.cron.timeBudget', 15)
        ->assertJsonPath('props.cron.isStale', true)
        ->assertJsonPath('props.tag', null);
    $tasks = collect($response->json('props.tasks'))->keyBy('name');

    expect($tasks['sitemap:generate'])->toBe([
        'name' => 'sitemap:generate',
        'description' => 'Znova vytvorí sitemapu.',
        'schedule' => 'denne o 4:15',
        'lastRun' => now()->format('d.m.Y H:i'),
        'nextDue' => now()->addDay()->setTime(4, 15)->format('d.m.Y H:i'),
        'isWaiting' => false,
        'isFailed' => false,
        'runtime' => null,
        'runUrl' => route('admin.scheduler.run', 'sitemap:generate'),
    ])
        ->and($tasks['prune:old']['description'])->toBe('Zmaže staré záznamy.')
        ->and($tasks['prune:old']['isWaiting'])->toBeTrue();
});

it('describes the schedules in words', function (string $expression, string $words) {
    app('translator')->addLines([
        'scheduler.every_minute' => 'každú minútu', 'scheduler.every_minutes' => 'každých :minutes minút',
        'scheduler.hourly' => 'každú hodinu', 'scheduler.hourly_minute' => 'o :minute. minúte',
        'scheduler.daily' => 'denne o :time', 'scheduler.monthly' => ':day. deň v mesiaci o :time',
        'scheduler.quarterly' => ':day. deň štvrťroka o :time', 'scheduler.weekly' => 'každý týždeň - :day o :time',
        'scheduler.weekdays' => ['nedeľa', 'pondelok', 'utorok', 'streda', 'štvrtok', 'piatok', 'sobota'],
    ], 'sk');

    expect(SchedulerController::describe($expression))->toBe($words);
})->with([
    ['* * * * *', 'každú minútu'],
    ['*/5 * * * *', 'každých 5 minút'],
    ['0 * * * *', 'každú hodinu'],
    ['20 * * * *', 'každú hodinu o 20. minúte'],
    ['30 3 * * *', 'denne o 3:30'],
    ['10 8 1 * *', '1. deň v mesiaci o 8:10'],
    ['0 4 1 1-12/3 *', '1. deň štvrťroka o 4:00'],
    ['0 9 * * 1', 'každý týždeň - pondelok o 9:00'],
    ['0 9 * * 7', 'každý týždeň - nedeľa o 9:00'],
    ['0 9 1 1 *', '0 9 1 1 *'],
]);

it('runs a task now, never beside a running cron call, and reports a failed one', function () {
    adminAreasSchedule();

    $this->post(route('admin.scheduler.run', 'prune:old'))
        ->assertRedirect()
        ->assertSessionHas('notifications', fn (array $notes) => $notes[0]['type'] === 'success' && $notes[0]['message'] === 'Hotovo: prune:old');
    expect(Cache::pull('pruned'))->toBeTrue();

    $this->post(route('admin.scheduler.run', 'broken:task'))
        ->assertSessionHas('notifications', [['type' => 'error', 'message' => 'Zlyhalo: broken:task - Disk full']]);

    $lock = Cache::lock('run-schedule', 60);
    $lock->get();
    $this->post(route('admin.scheduler.run', 'prune:old'))
        ->assertSessionHas('notifications', [['type' => 'warning', 'message' => 'Beží']]);
    expect(Cache::has('pruned'))->toBeFalse();
    $lock->release();

    $this->post(route('admin.scheduler.run', 'no-such-task'))->assertNotFound();
});

it('shows the task runs the site records itself', function () {
    adminAreasSchedule();
    AdminAreasSystemHooks::$recorded = [];
    expect(SchedulerController::runs())->toBeNull();

    config(['site.scheduler.runs' => AdminAreasSystemHooks::class]);
    expect(SchedulerController::runs())->toBeInstanceOf(AdminAreasSystemHooks::class);
    config(['site.scheduler.runs' => null, 'y-site-kit.scheduler.runs' => AdminAreasSystemHooks::class]);

    $tasks = collect($this->get(route('admin.scheduler.index'))->json('props.tasks'))->keyBy('name');
    expect($tasks['sitemap:generate'])->toMatchArray([
        'lastRun' => now()->subMinute()->format('d.m.Y H:i'), 'isFailed' => true, 'runtime' => 1.5, 'isWaiting' => false,
    ])
        ->and($tasks['prune:old'])->toMatchArray(['isWaiting' => true, 'isFailed' => false, 'lastRun' => null]);

    $this->post(route('admin.scheduler.run', 'prune:old'))->assertRedirect();
    $this->post(route('admin.scheduler.run', 'broken:task'))->assertRedirect();
    expect(AdminAreasSystemHooks::$recorded['prune:old']['status'])->toBe('ok')
        ->and(AdminAreasSystemHooks::$recorded['broken:task']['status'])->toBe('failed');
});

it('shows waiting and failed jobs and retries or deletes failed ones', function () {
    app('translator')->addLines(['scheduler.retried' => 'Znova vo fronte', 'scheduler.failed_deleted' => 'Zmazaná', 'scheduler.failed_flushed' => 'Všetky zmazané'], 'sk');
    DB::table('jobs')->insert([
        'queue' => 'media', 'payload' => json_encode(['displayName' => 'App\\Jobs\\GenerateMediaVariantsJob']),
        'attempts' => 0, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp(),
    ]);
    $uuid = adminAreasFailedJob();

    $this->get(route('admin.scheduler.index'))
        ->assertJsonPath('props.queues', ['media' => 1])
        ->assertJsonPath('props.waiting.0.name', 'GenerateMediaVariantsJob')
        ->assertJsonPath('props.waiting.0.deleteUrl', fn ($url) => str_starts_with($url, route('admin.scheduler.index').'/jobs/'))
        ->assertJsonPath('props.failed.0.name', 'RebuildSitemap')
        ->assertJsonPath('props.failed.0.error', 'RuntimeException: Connection refused')
        ->assertJsonPath('props.failed.0.retryUrl', route('admin.scheduler.failed.retry', $uuid))
        ->assertJsonPath('props.failed.0.deleteUrl', route('admin.scheduler.failed.destroy', $uuid));

    $this->post(route('admin.scheduler.failed.retry', $uuid))
        ->assertSessionHas('notifications', [['type' => 'success', 'message' => 'Znova vo fronte']]);
    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->where('queue', 'default')->count())->toBe(1);

    $this->delete(route('admin.scheduler.failed.destroy', adminAreasFailedJob()))
        ->assertSessionHas('notifications', [['type' => 'success', 'message' => 'Zmazaná']]);
    adminAreasFailedJob();
    adminAreasFailedJob();
    $this->delete(route('admin.scheduler.failed.flush'))
        ->assertSessionHas('notifications', [['type' => 'success', 'message' => 'Všetky zmazané']]);
    expect(DB::table('failed_jobs')->count())->toBe(0);

    adminAreasFailedJob();
    $this->post(route('admin.scheduler.failed.retry-all'))->assertRedirect();
    expect(DB::table('failed_jobs')->count())->toBe(0);
});

it('keeps a failed job whose class is gone instead of stopping on it, also in Retry all', function () {
    $gone = 'App\\Notifications\\MonthlyVisitsReportMail';
    $command = 'O:48:"Illuminate\\Notifications\\SendQueuedNotifications":1:{s:12:"notification";O:'.strlen($gone).':"'.$gone.'":0:{}}';
    $uuid = (string) Str::uuid();
    DB::table('failed_jobs')->insert([
        'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default',
        'payload' => json_encode(['uuid' => $uuid, 'displayName' => $gone, 'data' => ['commandName' => 'Illuminate\\Notifications\\SendQueuedNotifications', 'command' => $command]]),
        'exception' => 'x', 'failed_at' => now(),
    ]);
    adminAreasFailedJob();

    $this->post(route('admin.scheduler.failed.retry', $uuid))
        ->assertSessionHas('notifications', fn (array $notifications) => $notifications[0]['type'] === 'warning');
    $this->post(route('admin.scheduler.failed.retry-all'))
        ->assertSessionHas('notifications', fn (array $notifications) => $notifications[0]['type'] === 'warning');

    expect(DB::table('failed_jobs')->pluck('uuid')->all())->toBe([$uuid])
        ->and(DB::table('jobs')->count())->toBe(1);
});

it('deletes a waiting job, never one that is running', function () {
    app('translator')->addLines(['scheduler.job_deleted' => 'Zmazaná', 'scheduler.job_gone' => 'Už nie je'], 'sk');
    $job = fn (?int $reservedAt) => DB::table('jobs')->insertGetId([
        'queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => $reservedAt,
        'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp(),
    ]);
    $waiting = $job(null);
    $running = $job(now()->getTimestamp());

    $this->delete(route('admin.scheduler.jobs.destroy', $waiting))
        ->assertSessionHas('notifications', [['type' => 'success', 'message' => 'Zmazaná']]);
    $this->delete(route('admin.scheduler.jobs.destroy', $running))
        ->assertSessionHas('notifications', [['type' => 'warning', 'message' => 'Už nie je']]);

    expect(DB::table('jobs')->pluck('id')->all())->toBe([$running]);
});

it('lists the jobs the queue worked lately, and only one record\'s when asked (?zaznam=)', function () {
    file_put_contents($this->state.'/job-history.json', json_encode([
        ['job' => 'SendWelcomeMail', 'queue' => 'default', 'at' => now()->subHour()->toIso8601String(), 'ms' => 420, 'status' => 'done', 'error' => null, 'tags' => ['User:5']],
        ['job' => 'RebuildSitemap', 'queue' => 'default', 'at' => now()->toIso8601String(), 'ms' => 90, 'status' => 'failed', 'error' => 'RuntimeException: Disk full', 'tags' => []],
        ['job' => 'OldJob', 'queue' => 'default', 'at' => now()->subDays(4)->toIso8601String(), 'ms' => 5, 'status' => 'done', 'error' => null],
    ]));

    $this->get(route('admin.scheduler.index'))
        ->assertJsonCount(2, 'props.history')
        ->assertJsonPath('props.history.0.job', 'RebuildSitemap')
        ->assertJsonPath('props.history.0.status', 'failed')
        ->assertJsonPath('props.history.0.at', now()->format('d.m.Y H:i'))
        ->assertJsonPath('props.history.1.ms', 420)
        ->assertJsonCount(2, 'props.historyByJob')
        ->assertJsonPath('props.historyByJob.0.job', 'SendWelcomeMail')
        ->assertJsonPath('props.historyByJob.0.avgMs', 420);

    $this->get(route('admin.scheduler.index', ['zaznam' => 'User:5']))
        ->assertJsonPath('props.tag', 'User:5')
        ->assertJsonCount(1, 'props.history')
        ->assertJsonPath('props.history.0.tags', ['User:5']);

    $this->get(route('admin.scheduler.index', ['zaznam' => "x'; drop"]))
        ->assertJsonPath('props.tag', null)
        ->assertJsonCount(2, 'props.history');
});

// Systém > Údržba (maintenance)

it('adds the maintenance routes inside the site\'s group', function () {
    expect(route('admin.maintenance.index', absolute: false))->toBe('/admin/system/maintenance')
        ->and(route('admin.maintenance.run', 'cache', absolute: false))->toBe('/admin/system/maintenance/cache')
        ->and(route('admin.maintenance.backup', 'db.sql.gz', absolute: false))->toBe('/admin/system/maintenance/backups/db.sql.gz');
});

function adminAreasMaintenanceTexts(): void
{
    $lines = ['maintenance.done' => 'Hotovo: :action', 'maintenance.failed' => 'Zlyhalo: :action - :error'];
    foreach (MaintenanceController::ACTIONS as $key) {
        $lines["maintenance.actions.{$key}"] = ['title' => "Krok {$key}", 'description' => "Čo robí {$key}."];
    }
    app('translator')->addLines($lines, 'sk');
}

it('lists the maintenance steps in the site\'s words and the server state', function () {
    adminAreasMaintenanceTexts();
    config(['filesystems.links' => [public_path('media-'.getmypid()) => storage_path('app/public')]]);

    $response = $this->get(route('admin.maintenance.index'))
        ->assertOk()
        ->assertJsonPath('page', 'admin.maintenance.index')
        ->assertJsonPath('props.steps.0', ['key' => 'cache', 'title' => 'Krok cache', 'description' => 'Čo robí cache.', 'url' => route('admin.maintenance.run', 'cache')])
        ->assertJsonPath('props.state.configCached', false)
        ->assertJsonPath('props.state.storageLinked', false)
        ->assertJsonPath('props.state.facts', [])
        ->assertJsonPath('props.backups', []);
    expect(collect($response->json('props.steps'))->pluck('key')->all())->toBe(MaintenanceController::ACTIONS)
        ->and(MaintenanceController::missingLinks())->toBe(['public/media-'.getmypid()]);

    config(['filesystems.links' => [public_path() => storage_path('app/public')]]);
    expect(MaintenanceController::missingLinks())->toBe([]);
});

it('knows the commands of each shared step', function (string $action, array $commands) {
    expect(MaintenanceController::commands($action))->toBe($commands);
})->with([
    // Not cached here - so no "optimize" afterwards.
    ['cache', ['optimize:clear']],
    ['ui-texts', ['ui-texts:sync', 'ui-images:seed', 'ui-files:seed']],
    ['sitemap', ['sitemap:generate']],
    ['hosting', ['hosting:measure']],
    ['backup', ['backup:database']],
    ['storage-link', ['storage:link']],
]);

it('leaves the sitemap step and its state out without the sitemap module', function () {
    adminAreasMaintenanceTexts();
    $this->get(route('admin.maintenance.index'))->assertJsonPath('props.state.hasSitemap', true);

    config(['y-site-kit.modules' => array_values(array_diff(config('y-site-kit.modules'), ['sitemap']))]);

    $response = $this->get(route('admin.maintenance.index'))
        ->assertOk()
        ->assertJsonPath('props.state.hasSitemap', false)
        ->assertJsonPath('props.state.sitemapAt', null);
    expect(collect($response->json('props.steps'))->pluck('key')->all())->toBe(['cache', 'ui-texts', 'hosting', 'backup', 'storage-link'])
        ->and(MaintenanceController::commands('sitemap'))->toBeNull();
    $this->post(route('admin.maintenance.run', 'sitemap'))->assertNotFound();
});

/** A site's own steps: `about` prints, `broken` fails; `cache` replaces the shared one. */
class AdminAreasSystemSteps implements MaintenanceActions
{
    public function actions(): array
    {
        return [
            'about' => ['title' => 'About', 'description' => 'Shows the app.', 'commands' => ['kit-test:about', 'kit-test:about']],
            'broken' => ['title' => 'Broken', 'description' => 'Fails.', 'commands' => ['kit-test:broken']],
            'cache' => ['title' => 'Cache', 'description' => 'Own cache step.', 'commands' => ['kit-test:about']],
        ];
    }

    public function facts(): array
    {
        return [['label' => 'Migrations run', 'value' => true]];
    }
}

it('lists and runs the site\'s own steps with its facts, flashing their output', function () {
    adminAreasMaintenanceTexts();
    Artisan::command('kit-test:about', fn () => $this->info('Laravel'));
    Artisan::command('kit-test:broken', fn () => throw new RuntimeException('symlink() has been disabled'));
    expect(MaintenanceController::hook())->toBeNull();
    config(['site.maintenance.actions' => AdminAreasSystemSteps::class]);
    expect(MaintenanceController::hook())->toBeInstanceOf(AdminAreasSystemSteps::class);
    config(['site.maintenance.actions' => null, 'y-site-kit.maintenance.actions' => AdminAreasSystemSteps::class]);

    $response = $this->get(route('admin.maintenance.index'))
        ->assertJsonPath('props.state.facts', [['label' => 'Migrations run', 'value' => true]])
        ->assertJsonPath('props.steps.0', ['key' => 'cache', 'title' => 'Cache', 'description' => 'Own cache step.', 'url' => route('admin.maintenance.run', 'cache')]);
    expect(collect($response->json('props.steps'))->pluck('key')->all())->toBe([...MaintenanceController::ACTIONS, 'about', 'broken'])
        ->and(MaintenanceController::commands('cache'))->toBe(['kit-test:about']);

    $this->post(route('admin.maintenance.run', 'about'))
        ->assertRedirect()
        ->assertSessionHas('notifications', [['type' => 'success', 'message' => 'Hotovo: About']])
        ->assertSessionHas('flashed', ['maintenanceOutput' => "$ php artisan kit-test:about\nLaravel\n\n$ php artisan kit-test:about\nLaravel"]);

    $this->post(route('admin.maintenance.run', 'broken'))
        ->assertRedirect()
        ->assertSessionHas('notifications', [['type' => 'error', 'message' => 'Zlyhalo: Broken - symlink() has been disabled']])
        ->assertSessionHas('flashed', ['maintenanceOutput' => 'symlink() has been disabled']);

    $this->post(route('admin.maintenance.run', 'migrate'))->assertNotFound();
});

it('lists the backups and downloads only one of them', function () {
    adminAreasMaintenanceTexts();
    config(['y-site-kit.backups.path' => $this->state]);
    $name = 'db-2027-01-01-030000.sql.gz';
    file_put_contents($this->state.'/'.$name, gzencode('SELECT 1;'));
    expect(DatabaseBackup::all())->toHaveCount(1);

    $this->get(route('admin.maintenance.index'))
        ->assertJsonPath('props.backups.0.name', $name)
        ->assertJsonPath('props.backups.0.downloadUrl', route('admin.maintenance.backup', $name));
    $this->get(route('admin.maintenance.backup', $name))->assertDownload($name);
    $this->get(route('admin.maintenance.backup', 'db-2026-01-01-000000.sql.gz'))->assertNotFound();
    $this->get(route('admin.maintenance.index').'/backups/..%2F..%2F.env')->assertNotFound();
});
