<?php

use YSiteKit\Health\SiteStatus;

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
