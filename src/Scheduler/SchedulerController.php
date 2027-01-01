<?php

namespace YSiteKit\Scheduler;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;
use YSiteKit\Admin\AdminAreas;
use YSiteKit\Admin\SiteTexts;
use YSiteKit\Queue\JobHistory;
use YSiteKit\Queue\QueueJobs;
use YSiteKit\Queue\QueueRunStats;

/**
 * Systém > Plánovač a fronta (the scheduler admin area, AdminAreas) -
 * whether the cron calls /run-schedule, each scheduled task's last and
 * next run with "run now", and the jobs waiting in the queue or failed
 * there (retry, delete). The words are the site's: lang/{locale}/scheduler.php
 * (the tasks' descriptions, a site's own in site.php > scheduler_tasks).
 */
class SchedulerController
{
    public const RESOURCE = 'admin.scheduler';

    public function index(Request $request): mixed
    {
        $heartbeat = SchedulerHeartbeat::lastRun();
        // ?zaznam=Reservation:5 - only that record's jobs (the audit log links here).
        $tag = preg_match('/^[A-Za-z]+:[\w-]+$/', (string) $request->query('zaznam')) ? (string) $request->query('zaznam') : null;

        return AdminAreas::pages()->render(self::RESOURCE, 'index', [
            'cron' => fn () => [
                'lastRun' => $heartbeat?->timezone(config('app.timezone'))->format('d.m.Y H:i'),
                'isStale' => $heartbeat === null || SchedulerHeartbeat::isStale(),
                'timeBudget' => (int) config('y-site-kit.queue.time_budget'),
                'queueConnection' => config('queue.default'),
            ],
            'tasks' => fn () => $this->events()->map(fn (Event $event) => $this->presentTask($event))->values(),
            'queues' => fn () => QueueJobs::counts(),
            'stats' => fn () => $this->stats(),
            'waiting' => fn () => QueueJobs::waiting()->map(fn (array $job) => [
                ...$job,
                'since' => $job['since']->format('d.m.Y H:i'),
                'availableAt' => $job['availableAt']?->format('d.m.Y H:i'),
                'deleteUrl' => $job['isRunning'] ? null : route('admin.scheduler.jobs.destroy', $job['id']),
            ]),
            'failed' => fn () => QueueJobs::failed()->map(fn (array $job) => [
                ...$job,
                'failedAt' => $job['failedAt']->format('d.m.Y H:i'),
                'retryUrl' => route('admin.scheduler.failed.retry', $job['uuid']),
                'deleteUrl' => route('admin.scheduler.failed.destroy', $job['uuid']),
            ]),
            // "Did it run?" - the last jobs the queue worked (JobHistory).
            'history' => fn () => ($tag ? JobHistory::forTag($tag)->take(30) : JobHistory::recent(30))->map(fn (array $job) => [
                ...$job,
                'at' => $job['at']->format('d.m.Y H:i'),
            ]),
            'tag' => $tag,
            // The same per job: which one got slow.
            'historyByJob' => fn () => JobHistory::byJob()->map(fn (array $job) => [
                ...$job,
                'lastAt' => $job['lastAt']->format('d.m.Y H:i'),
            ]),
        ], [
            'retryAll' => route('admin.scheduler.failed.retry-all'),
            'deleteAll' => route('admin.scheduler.failed.flush'),
        ]);
    }

    /**
     * Runs one task now, in this request - under the cron's lock, so it
     * never runs beside a /run-schedule call.
     */
    public function run(string $task): RedirectResponse
    {
        $event = $this->events()->first(fn (Event $event) => $event->description === $task) ?? abort(404);
        $lock = Cache::lock('run-schedule', (int) config('y-site-kit.queue.time_budget') + 60);
        $pages = AdminAreas::pages();

        if (! $lock->get()) {
            $pages->notify('warning', SiteTexts::get('scheduler.busy'));

            return back();
        }

        $started = microtime(true);
        $runs = self::runs();

        try {
            $event->run(app());
            $runs?->record($event, 'ok', microtime(true) - $started);
            $pages->notify('success', SiteTexts::get('scheduler.ran', ['task' => $task, 'seconds' => sprintf('%.1f', microtime(true) - $started)]));
        } catch (Throwable $exception) {
            report($exception);
            $runs?->record($event, 'failed', microtime(true) - $started);
            $pages->notify('error', SiteTexts::get('scheduler.run_failed', ['task' => $task, 'error' => $exception->getMessage()]));
        } finally {
            $lock->release();
        }

        return back();
    }

    public function retry(string $uuid): RedirectResponse
    {
        $job = app('queue.failer')->find($uuid);

        if ($job && ($missing = self::missingClass($job->payload))) {
            return $this->done('warning', 'scheduler.retry_missing_class', ['class' => $missing]);
        }

        Artisan::call('queue:retry', ['id' => [$uuid]]);

        return $this->done('success', 'scheduler.retried');
    }

    /** Every failed job that can still run; one whose code is gone stays, for Zmazať. */
    public function retryAll(): RedirectResponse
    {
        $ids = [];
        $skipped = 0;

        foreach (app('queue.failer')->all() as $job) {
            self::missingClass($job->payload) ? $skipped++ : $ids[] = $job->uuid ?? $job->id;
        }

        if ($ids) {
            Artisan::call('queue:retry', ['id' => $ids]);
        }

        return $skipped
            ? $this->done('warning', 'scheduler.retried_some', ['count' => $skipped])
            : $this->done('success', 'scheduler.retried_all');
    }

    /**
     * A class the failed job's saved command needs but the code no longer has
     * (a removed notification, job or event) - queue:retry would unserialize it
     * into an incomplete object and stop with an Error. Null when all exist.
     */
    public static function missingClass(string $payload): ?string
    {
        $command = json_decode($payload, true)['data']['command'] ?? null;

        if (! is_string($command)) {
            return null;
        }

        preg_match_all('/(?:^|[;{}])O:\d+:"([^"]+)"/', $command, $matches);

        foreach (array_unique($matches[1]) as $class) {
            if (! class_exists($class) && ! interface_exists($class) && ! enum_exists($class)) {
                return $class;
            }
        }

        return null;
    }

    public function destroyFailed(string $uuid): RedirectResponse
    {
        app('queue.failer')->forget($uuid);

        return $this->done('success', 'scheduler.failed_deleted');
    }

    public function flushFailed(): RedirectResponse
    {
        app('queue.failer')->flush();

        return $this->done('success', 'scheduler.failed_flushed');
    }

    /** A waiting job, e.g. one stuck for days - never one running right now. */
    public function destroyJob(int $id): RedirectResponse
    {
        $deleted = DB::table('jobs')->where('id', $id)->whereNull('reserved_at')->delete();

        return $deleted ? $this->done('success', 'scheduler.job_deleted') : $this->done('warning', 'scheduler.job_gone');
    }

    /** @param  array<string, mixed>  $replace */
    private function done(string $type, string $text, array $replace = []): RedirectResponse
    {
        AdminAreas::pages()->notify($type, SiteTexts::get($text, $replace));

        return back();
    }

    /**
     * The stat cards: the queue tables now, plus what QueueRunStats counted
     * today and in the last QueueRunStats::DAYS days.
     *
     * @return array<string, mixed>
     */
    private function stats(): array
    {
        $runs = QueueRunStats::summary();
        $lastRun = $runs['lastRun'];

        return [
            ...QueueJobs::totals(),
            'days' => QueueRunStats::DAYS,
            'today' => $runs['today'],
            'week' => $runs['week'],
            'lastRun' => $lastRun ? [
                'at' => $lastRun['at']->format('d.m.Y H:i'),
                'ms' => $lastRun['ms'],
                'mb' => $lastRun['mb'],
            ] : null,
        ];
    }

    /** @return Collection<int, Event> */
    private function events(): Collection
    {
        return ScheduleCatchUp::events();
    }

    /** @return array<string, mixed> */
    private function presentTask(Event $event): array
    {
        $name = (string) $event->description;
        $expression = ScheduleCatchUp::expression($name) ?? $event->expression;
        $timezone = $event->timezone ?: config('app.timezone');
        // The site's own records (RecordsTaskRuns), else ScheduleCatchUp's.
        $recorded = ($runs = self::runs()) ? $runs->last($event) : null;
        $lastRun = $runs ? $recorded['at'] ?? null : ScheduleCatchUp::lastRun($name);
        $lastDue = Carbon::instance((new CronExpression($expression))->getPreviousRunDate(now($timezone), 0, true));

        return [
            'name' => $name,
            // What it does (lang/{locale}/scheduler.php > descriptions, a site's own in site.php > scheduler_tasks).
            'description' => SiteTexts::list('scheduler.descriptions', 'scheduler_tasks')[$name] ?? null,
            'schedule' => self::describe($expression),
            'lastRun' => $lastRun?->format('d.m.Y H:i'),
            'nextDue' => Carbon::instance((new CronExpression($expression))->getNextRunDate(now($timezone)))->format('d.m.Y H:i'),
            // Its time has passed since the last run - the next cron call runs it.
            'isWaiting' => $runs ? $lastRun === null || $lastRun < $lastDue : ScheduleCatchUp::isDue($name, $expression, $timezone),
            // With the site's own records: the last run failed, and how long it took (seconds).
            'isFailed' => ($recorded['status'] ?? null) === 'failed',
            'runtime' => $recorded['runtime'] ?? null,
            'runUrl' => route('admin.scheduler.run', $name),
        ];
    }

    /** The site's own task runs: `y-site-kit.scheduler.runs`, else config/site.php > scheduler.runs; null - ScheduleCatchUp's. */
    public static function runs(): ?RecordsTaskRuns
    {
        $class = config('y-site-kit.scheduler.runs') ?: config('site.scheduler.runs');

        return $class ? app($class) : null;
    }

    /** The cron expressions of the site's schedule, in words (lang/{locale}/scheduler.php). */
    public static function describe(string $expression): string
    {
        $fields = explode(' ', $expression);

        return match (true) {
            $expression === '* * * * *' => __('scheduler.every_minute'),
            (bool) preg_match('#^\*/(\d+) \* \* \* \*$#', $expression, $every) => __('scheduler.every_minutes', ['minutes' => $every[1]]),
            (bool) preg_match('#^(\d+) \* \* \* \*$#', $expression, $minute) => __('scheduler.hourly').((int) $minute[1] ? ' '.__('scheduler.hourly_minute', ['minute' => $minute[1]]) : ''),
            (bool) preg_match('#^(\d+) (\d+) \* \* \*$#', $expression) => __('scheduler.daily', ['time' => sprintf('%d:%02d', $fields[1], $fields[0])]),
            (bool) preg_match('#^(\d+) (\d+) (\d+) \* \*$#', $expression) => __('scheduler.monthly', ['day' => $fields[2], 'time' => sprintf('%d:%02d', $fields[1], $fields[0])]),
            (bool) preg_match('#^(\d+) (\d+) (\d+) 1-12/3 \*$#', $expression) => __('scheduler.quarterly', ['day' => $fields[2], 'time' => sprintf('%d:%02d', $fields[1], $fields[0])]),
            (bool) preg_match('#^(\d+) (\d+) \* \* ([0-7])$#', $expression) => __('scheduler.weekly', [
                'day' => __('scheduler.weekdays')[(int) $fields[4] % 7],
                'time' => sprintf('%d:%02d', $fields[1], $fields[0]),
            ]),
            default => $expression,
        };
    }
}
