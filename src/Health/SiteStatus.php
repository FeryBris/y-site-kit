<?php

namespace YSiteKit\Health;

use Closure;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use YSiteKit\Backups\BackupVerifier;
use YSiteKit\Backups\DatabaseBackup;
use YSiteKit\DeployedCommit;
use YSiteKit\Errors\ErrorLog;
use YSiteKit\Modules;
use YSiteKit\PageViews\PageView;
use YSiteKit\Queue\QueuedEmails;
use YSiteKit\Queue\QueueJobs;
use YSiteKit\Queue\WorkerHeartbeat;
use YSiteKit\Scheduler\ScheduleCatchUp;
use YSiteKit\Scheduler\SchedulerHeartbeat;

/**
 * The site's state, read in one place for everything that shows it: GET
 * /health/status for the monitoring hub, the admin's system page, the site
 * check. A site extends it as App\Support\SystemStatus: the shared parts come
 * from here (app, deploy, scheduler, queue, errors, database, disk, backup,
 * traffic - each with its module), the site adds its own in more():
 *
 *     protected function more(): void
 *     {
 *         $this->part('content', 'content', fn () => ['brokenLinks' => LinkCheck::broken()->count()]);
 *     }
 *
 * Each part is read on its own: one that fails is null with its check
 * "error", the rest still comes.
 */
abstract class SiteStatus
{
    private ?StatusResponse $response = null;

    /**
     * Adds the checks and parts, in the order the answer lists them: the
     * shared ones (each with its module), then the site's own (more()). A site
     * may override it whole - the hub and dermalas do.
     */
    protected function collect(): void
    {
        foreach (HealthChecks::run() as $key => $passed) {
            // Not an error on a fresh server, but not fine either: without the cron no e-mail goes out.
            $neverRan = $key === 'scheduler' && $passed && SchedulerHeartbeat::lastRun() === null;

            $this->check($key, match (true) {
                ! $passed => 'error',
                $neverRan => 'warning',
                default => 'ok',
            }, $passed ? ($neverRan ? 'the cron has not run yet' : null) : 'failed');
        }

        $this->part('app', 'app', fn () => $this->appPart());
        $this->part('deploy', 'deploy', fn () => $this->deployPart());
        if (Modules::enabled(Modules::SCHEDULER)) {
            $this->part('scheduler', 'scheduler', fn () => $this->schedulerPart());
        }
        $this->part('queue', 'queue', fn () => $this->queuePart());
        if (Processes::needs(Processes::REVERB)) {
            $reverb = Processes::reverb();
            $this->check('reverb', $reverb['status'], $reverb['detail']);
        }
        if (Modules::enabled(Modules::ERRORS)) {
            $this->part('errors', 'errors', fn () => $this->errorsPart());
        }
        $this->part('database', 'migrations', fn () => $this->databasePart());
        $this->part('disk', 'disk', fn () => $this->diskPart());
        if (Modules::enabled(Modules::BACKUPS)) {
            $this->part('backup', 'backup', fn () => $this->backupPart());
        }
        if (Modules::enabled(Modules::PAGE_VIEWS)) {
            $this->part('traffic', 'traffic', fn () => $this->trafficPart());
        }
        $this->more();
    }

    /** The site's own checks and parts, after the shared ones. */
    protected function more(): void {}

    /** More of the site under `app` (e.g. whether search engines may index it). */
    protected function appExtra(): array
    {
        return [];
    }

    protected function appPart(): array
    {
        $debug = (bool) config('app.debug');
        $maintenance = app()->isDownForMaintenance();

        $this->check('debug', $debug && app()->isProduction() ? 'error' : 'ok', $debug ? 'APP_DEBUG is on' : null);
        $this->check('maintenance', $maintenance ? 'warning' : 'ok', $maintenance ? 'down for maintenance' : null);

        return [
            'name' => config('app.name'),
            'url' => config('app.url'),
            'env' => app()->environment(),
            'debug' => $debug,
            'laravel' => app()->version(),
            'php' => PHP_VERSION,
            'timezone' => config('app.timezone'),
            'maintenance' => $maintenance,
            ...$this->appExtra(),
        ];
    }

    protected function deployPart(): ?array
    {
        $commit = DeployedCommit::read();

        return $commit ? [
            'commit' => $commit['hash'],
            'branch' => $commit['branch'],
            'subject' => $commit['subject'],
            'committedAt' => $commit['committedAt']?->toIso8601String(),
            'deployedAt' => $commit['deployedAt']?->toIso8601String(),
        ] : null;
    }

    protected function schedulerPart(): array
    {
        return [
            'lastRunAt' => SchedulerHeartbeat::lastRun()?->toIso8601String(),
            'timeBudget' => (int) config('y-site-kit.queue.time_budget'),
            'tasks' => ScheduleCatchUp::events()->map(fn (Event $event) => [
                'name' => (string) $event->description,
                'cron' => ScheduleCatchUp::expression((string) $event->description) ?? $event->expression,
                'lastRunAt' => ScheduleCatchUp::lastRun((string) $event->description)?->toIso8601String(),
            ])->values(),
        ];
    }

    /**
     * The database queue as /run-schedule works it; a site with a worker daemon reads its own.
     * The `queue` check: whether what works the queue runs (Processes), when the site declares it.
     */
    protected function queuePart(): array
    {
        $failed = DB::table('failed_jobs')->count();
        $this->check('failedJobs', $failed > 0 ? 'warning' : 'ok', $failed > 0 ? "{$failed} failed" : null);

        $declared = Processes::needed()[Processes::QUEUE] ?? null;
        if ($declared) {
            $queue = Processes::queue($declared);
            $this->check('queue', $queue['status'], $queue['detail']);
        }

        if (WorkerHeartbeat::isWorkerMode()) {
            $lastSeen = WorkerHeartbeat::lastSeen();
            if (! $declared) {
                $this->check('queue', WorkerHeartbeat::isStale() ? 'error' : 'ok', WorkerHeartbeat::isStale() ? 'worker last seen '.$lastSeen->toIso8601String() : null);
            }

            return [
                'connection' => config('queue.default'),
                'worker' => WorkerHeartbeat::worker(),
                'workerLastSeenAt' => $lastSeen?->toIso8601String(),
                'waiting' => QueueJobs::counts(),
                'failed' => $failed,
            ];
        }

        $oldest = DB::table('jobs')->min('created_at');
        $oldestAt = $oldest ? Carbon::createFromTimestamp((int) $oldest, config('app.timezone')) : null;

        // Older than two hourly cron calls: the queue isn't being worked off.
        $isStuck = $oldestAt?->lt(now()->subHours(2)) ?? false;
        if (! $declared) {
            $this->check('queue', $isStuck ? 'warning' : 'ok', $isStuck ? 'oldest job waits since '.$oldestAt->toIso8601String() : null);
        }

        return [
            'connection' => config('queue.default'),
            'waiting' => QueueJobs::counts(),
            'oldestWaitingAt' => $oldestAt?->toIso8601String(),
            'failed' => $failed,
            'emailsWaiting' => QueuedEmails::waiting()->count(),
            'emailsFailed' => QueuedEmails::failed()->count(),
        ];
    }

    protected function errorsPart(): array
    {
        $open = ErrorLog::whereNull('resolved_at');
        $latest = (clone $open)->latest('last_seen_at')->first();
        $isRecent = $latest?->last_seen_at?->gt(now()->subDay()) ?? false;

        $this->check('errors', $isRecent ? 'warning' : 'ok', $isRecent ? class_basename($latest->class) : null);

        return [
            'open' => (clone $open)->count(),
            'latest' => $latest ? [
                'class' => $latest->class,
                'message' => str($latest->message)->limit(200)->toString(),
                'lastSeenAt' => $latest->last_seen_at?->toIso8601String(),
            ] : null,
        ];
    }

    protected function databasePart(): array
    {
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]);
        $ran = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];
        $pending = count(array_diff(array_keys($files), $ran));

        $this->check('migrations', $pending > 0 ? 'warning' : 'ok', $pending > 0 ? "{$pending} pending" : null);

        return [
            'driver' => DB::connection()->getDriverName(),
            'pendingMigrations' => $pending,
        ];
    }

    /**
     * The hosting plan's space and database, when the site knows them
     * (bytes; null = the whole server's disk, no database limit).
     *
     * @return array{usedBytes: ?int, limitBytes: ?int, databaseBytes: ?int, databaseLimitBytes: ?int}
     */
    protected function hostingSpace(): array
    {
        return ['usedBytes' => null, 'limitBytes' => null, 'databaseBytes' => null, 'databaseLimitBytes' => null];
    }

    protected function diskPart(): array
    {
        $space = $this->hostingSpace();
        $limit = $space['limitBytes'];
        $used = $limit ? $space['usedBytes'] : null;

        $free = $used === null ? @disk_free_space(base_path()) : max($limit - $used, 0);
        $total = $used === null ? @disk_total_space(base_path()) : $limit;
        $isLow = $free !== false && $total && $free / $total < 0.1;
        $isDatabaseLow = $space['databaseLimitBytes'] && $space['databaseBytes'] > $space['databaseLimitBytes'] * 0.9;

        $this->check('disk', $isLow || $isDatabaseLow ? 'warning' : 'ok', match (true) {
            $isLow => 'under 10 % free',
            $isDatabaseLow => 'database: under 10 % free',
            default => null,
        });

        return [
            'freeBytes' => $free === false ? null : (int) $free,
            'totalBytes' => $total === false ? null : (int) $total,
        ];
    }

    /** The newest database backup - a warning when there's none newer than BACKUP_MAX_AGE_HOURS. */
    protected function backupPart(): array
    {
        $backups = DatabaseBackup::all();
        $latest = $backups->first();
        $isFresh = DatabaseBackup::isFresh();

        $this->check('backup', $isFresh ? 'ok' : 'warning', match (true) {
            $isFresh => null,
            $latest !== null => 'the last database backup is '.(int) $latest['createdAt']->diffInHours(now()).' hours old',
            default => 'no database backup yet',
        });

        // backup:verify's last result (once a quarter) - a warning only when it failed.
        $verified = BackupVerifier::last();
        if (($verified['status'] ?? null) === 'error') {
            $this->check('backupVerify', 'warning', 'the last backup check failed: '.($verified['detail'] ?? ''));
        }

        return [
            'lastAt' => $latest ? $latest['createdAt']->toIso8601String() : null,
            'sizeBytes' => $latest['size'] ?? null,
            'count' => $backups->count(),
            'verifiedAt' => $verified['checkedAt'] ?? null,
            'verifiedStatus' => $verified['status'] ?? null,
            'verifiedRestored' => $verified['restored'] ?? null,
        ];
    }

    /**
     * Visits for the hub's graph - real visits per day, the last 7 days oldest
     * first, today still counting; visitors by PageView::visitorKey() (the visitor key,
     * so short IPs don't merge people). `enabled`
     * false while LOG_PAGE_VIEWS is off. Not a check.
     */
    protected function trafficPart(): array
    {
        if (! config('y-site-kit.page_views.enabled')) {
            return ['enabled' => false, 'days' => []];
        }

        $model = config('y-site-kit.page_views.model') ?: PageView::class;
        $rows = $model::query()->real()
            ->where('created_at', '>=', today()->subDays(6))
            ->selectRaw('DATE(created_at) as day, COUNT(*) as views, COUNT(DISTINCT '.PageView::visitorKey((new $model)->getTable()).') as visitors')
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        return [
            'enabled' => true,
            'days' => collect(range(6, 0))->map(function (int $ago) use ($rows) {
                $date = today()->subDays($ago)->toDateString();

                return [
                    'date' => $date,
                    'visitors' => (int) ($rows[$date]->visitors ?? 0),
                    'views' => (int) ($rows[$date]->views ?? 0),
                ];
            })->all(),
        ];
    }

    /** A fresh reading, as /health/status sends it. */
    public function response(): StatusResponse
    {
        $this->response = $response = new StatusResponse;

        try {
            $this->collect();
        } finally {
            $this->response = null;
        }

        return $response;
    }

    /**
     * A fresh reading for pages of the site's own (the admin's system page).
     *
     * @return array{status: string, checks: list<array{key: string, status: string, detail: ?string}>, parts: array<string, mixed>}
     */
    public function read(): array
    {
        $response = $this->response();

        return ['status' => $response->status(), 'checks' => $response->checks(), 'parts' => $response->parts()];
    }

    /** @param 'ok'|'warning'|'error' $status */
    protected function check(string $key, string $status, ?string $detail = null): void
    {
        $this->reading()->check($key, $status, $detail);
    }

    /** A part of the answer under $name; a failure becomes the $check check, not a 500. */
    protected function part(string $name, string $check, Closure $read): void
    {
        $this->reading()->part($name, $check, $read);
    }

    private function reading(): StatusResponse
    {
        return $this->response ?? throw new LogicException('check() and part() belong in collect().');
    }
}
