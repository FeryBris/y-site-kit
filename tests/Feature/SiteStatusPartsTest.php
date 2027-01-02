<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use YSiteKit\Errors\ErrorLog;
use YSiteKit\Health\SiteStatus;
use YSiteKit\PageViews\PageView;
use YSiteKit\Scheduler\SchedulerHeartbeat;

beforeEach(function () {
    $this->loadLaravelMigrations();
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
});

function siteStatus(): SiteStatus
{
    return new class extends SiteStatus
    {
        protected function appExtra(): array
        {
            return ['searchIndexing' => true];
        }

        protected function hostingSpace(): array
        {
            return ['usedBytes' => 95, 'limitBytes' => 100, 'databaseBytes' => null, 'databaseLimitBytes' => null];
        }

        protected function more(): void
        {
            $this->part('content', 'content', fn () => ['brokenLinks' => 0]);
        }
    };
}

it('reads the shared parts, each with its module, then the site\'s own', function () {
    config(['y-site-kit.modules' => ['errors']]);

    $status = siteStatus()->read();

    expect(array_keys($status['parts']))->toBe(['app', 'deploy', 'queue', 'errors', 'database', 'disk', 'content'])
        ->and($status['parts']['app'])->toMatchArray(['name' => config('app.name'), 'searchIndexing' => true])
        ->and($status['parts']['queue'])->toMatchArray(['waiting' => [], 'failed' => 0, 'emailsWaiting' => 0])
        ->and($status['parts']['errors'])->toBe(['open' => 0, 'latest' => null])
        ->and($status['parts']['disk'])->toBe(['freeBytes' => 5, 'totalBytes' => 100]);

    $checks = collect($status['checks'])->pluck('status', 'key');
    expect($checks['disk'])->toBe('warning')
        ->and($checks['failedJobs'])->toBe('ok');
});

it('adds the scheduler, backup and traffic parts with their modules', function () {
    config(['y-site-kit.modules' => ['scheduler', 'backups', 'page-views'], 'y-site-kit.page_views.enabled' => false]);

    $parts = siteStatus()->read()['parts'];

    expect($parts)->toHaveKeys(['scheduler', 'backup', 'traffic'])
        ->and($parts['traffic'])->toBe(['enabled' => false, 'days' => []])
        ->and($parts['backup']['count'])->toBeInt();
});

it('warns while the cron has never run', function () {
    config(['y-site-kit.modules' => ['scheduler'], 'y-site-kit.scheduler.state_path' => sys_get_temp_dir().'/y-site-kit-never-'.getmypid()]);

    $scheduler = collect(siteStatus()->read()['checks'])->firstWhere('key', 'scheduler');

    expect($scheduler)->toMatchArray(['status' => 'warning', 'detail' => 'the cron has not run yet']);
});

/** @return array<string, array{key: string, status: string, detail: ?string}> */
function statusChecks(): array
{
    return collect(siteStatus()->read()['checks'])->keyBy('key')->all();
}

it('warns about failed jobs and a recent error, with the latest error', function () {
    config(['y-site-kit.modules' => ['errors']]);
    DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
    ErrorLog::create(['fingerprint' => 'h', 'class' => 'RuntimeException', 'message' => 'Boom', 'occurrences' => 1, 'first_seen_at' => now(), 'last_seen_at' => now()]);

    $status = siteStatus()->read();
    $checks = collect($status['checks'])->keyBy('key');

    expect($checks['failedJobs'])->toMatchArray(['status' => 'warning', 'detail' => '1 failed'])
        ->and($checks['errors'])->toMatchArray(['status' => 'warning', 'detail' => 'RuntimeException'])
        ->and($status['parts']['errors']['latest'])->toMatchArray(['class' => 'RuntimeException', 'message' => 'Boom'])
        ->and($status['parts']['queue']['failed'])->toBe(1);
});

it('errors when the cron stopped', function () {
    $dir = sys_get_temp_dir().'/y-site-kit-stale-'.uniqid();
    mkdir($dir);
    config(['y-site-kit.modules' => ['scheduler'], 'y-site-kit.scheduler.state_path' => $dir, 'y-site-kit.scheduler.stale_minutes' => 15]);
    SchedulerHeartbeat::beat();
    touch($dir.'/scheduler-heartbeat', now()->subHour()->getTimestamp());

    try {
        $status = siteStatus()->read();
    } finally {
        array_map('unlink', glob($dir.'/*'));
        rmdir($dir);
    }

    expect($status['status'])->toBe('error')
        ->and(collect($status['checks'])->firstWhere('key', 'scheduler'))->toMatchArray(['status' => 'error', 'detail' => 'failed']);
});

it('warns when the newest database backup is too old, or there is none', function () {
    $dir = sys_get_temp_dir().'/y-site-kit-backups-'.uniqid();
    mkdir($dir);
    config(['y-site-kit.modules' => ['backups'], 'y-site-kit.backups.path' => $dir, 'y-site-kit.backups.max_age_hours' => 48]);
    touch($dir.'/db-2026-11-18-030004.sql.gz', now()->subHours(10)->getTimestamp());

    try {
        expect(statusChecks()['backup'])->toMatchArray(['status' => 'ok', 'detail' => null]);

        touch($dir.'/db-2026-11-18-030004.sql.gz', now()->subHours(50)->getTimestamp());
        $status = siteStatus()->read();
        expect(collect($status['checks'])->firstWhere('key', 'backup'))->toMatchArray(['status' => 'warning', 'detail' => 'the last database backup is 50 hours old'])
            ->and($status['parts']['backup']['count'])->toBe(1);

        unlink($dir.'/db-2026-11-18-030004.sql.gz');
        $status = siteStatus()->read();
        expect(collect($status['checks'])->firstWhere('key', 'backup'))->toMatchArray(['status' => 'warning', 'detail' => 'no database backup yet'])
            ->and($status['parts']['backup']['lastAt'])->toBeNull();
    } finally {
        array_map('unlink', glob($dir.'/*'));
        rmdir($dir);
    }
});

it('counts the last 7 days of real visits, oldest first, without robots', function () {
    Schema::create('page_views', function (Blueprint $table) {
        $table->id();
        foreach (['page_key', 'ip', 'robot'] as $column) {
            $table->string($column)->nullable();
        }
        $table->text('url')->nullable();
        $table->boolean('is_suspicious')->default(false);
        $table->timestamps();
    });
    config(['y-site-kit.modules' => ['page-views'], 'y-site-kit.page_views.enabled' => true]);
    $visit = fn (string $ip, $at, array $attributes = []) => PageView::forceCreate(['page_key' => 'web.home', 'ip' => $ip, 'created_at' => $at, 'updated_at' => $at, ...$attributes]);
    $visit('203.0.113.1', now());
    $visit('203.0.113.1', now());
    $visit('203.0.113.2', now());
    $visit('203.0.113.3', today()->subDays(2)->setTime(10, 0));
    $visit('203.0.113.4', today()->subDays(9));
    $visit('203.0.113.5', now(), ['robot' => 'Googlebot']);

    $traffic = siteStatus()->read()['parts']['traffic'];
    $days = $traffic['days'];

    expect($traffic['enabled'])->toBeTrue()
        ->and($days)->toHaveCount(7)
        ->and($days[0]['date'])->toBe(today()->subDays(6)->toDateString())
        ->and($days[6])->toBe(['date' => today()->toDateString(), 'visitors' => 2, 'views' => 3])
        ->and($days[4])->toBe(['date' => today()->subDays(2)->toDateString(), 'visitors' => 1, 'views' => 1])
        ->and(array_sum(array_column($days, 'views')))->toBe(4);
});

it('says the site is down for maintenance, as a warning', function () {
    app()->maintenanceMode()->activate([]);

    try {
        $status = siteStatus()->read();
    } finally {
        app()->maintenanceMode()->deactivate();
    }

    expect($status['parts']['app']['maintenance'])->toBeTrue()
        ->and(collect($status['checks'])->firstWhere('key', 'maintenance'))->toMatchArray(['status' => 'warning', 'detail' => 'down for maintenance']);
});

it('counts two visitors behind one shortened address as two, by their visitor key', function () {
    Schema::create('page_views', function (Blueprint $table) {
        $table->id();
        foreach (['page_key', 'ip', 'robot'] as $column) {
            $table->string($column)->nullable();
        }
        // As the kit's short-IP migration adds it (its rollback drops the index).
        $table->string('visitor', 32)->nullable()->index();
        $table->text('url')->nullable();
        $table->boolean('is_suspicious')->default(false);
        $table->timestamps();
    });
    config(['y-site-kit.modules' => ['page-views'], 'y-site-kit.page_views.enabled' => true]);
    foreach (['aaa', 'bbb', 'aaa'] as $visitor) {
        PageView::forceCreate(['page_key' => 'web.home', 'ip' => '203.0.113.0', 'visitor' => $visitor, 'created_at' => now(), 'updated_at' => now()]);
    }

    expect(siteStatus()->read()['parts']['traffic']['days'][6])->toBe(['date' => today()->toDateString(), 'visitors' => 2, 'views' => 3]);
});
