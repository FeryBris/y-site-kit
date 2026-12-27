<?php

namespace YSiteKit\Health;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;
use YSiteKit\Queue\QueueJobs;
use YSiteKit\Queue\QueueRunStats;
use YSiteKit\Queue\WorkerHeartbeat;
use YSiteKit\Scheduler\SchedulerHeartbeat;

/**
 * What must run on the server beside the web requests - the site declares it
 * in `y-site-kit.processes` (the scheduler, the queue worked by /run-schedule
 * or by a worker daemon, Reverb) - and whether each one runs. One reading for
 * the status (SiteStatus: the `queue` and `reverb` checks), Kontrola webu
 * (ServerChecks) and the site's Systém page, each saying it in its own words
 * from the `reason`.
 *
 * A result: key, mode (the queue's 'run-schedule' / 'worker'), status (ok /
 * warning / error), reason (null when ok, else one of the constants below),
 * since (when it was last seen running; for WAITING since when the oldest job
 * waits), detail (short, English - the status's).
 */
final class Processes
{
    public const SCHEDULER = 'scheduler';

    public const QUEUE = 'queue';

    public const REVERB = 'reverb';

    /** The queue's modes. */
    public const RUN_SCHEDULE = 'run-schedule';

    public const WORKER = 'worker';

    /** Hasn't run yet (a fresh server, or nothing set up). */
    public const NEVER = 'never';

    /** Ran, then stopped. */
    public const STALE = 'stale';

    /** The scheduler runs, but nothing calls /run-schedule - so nothing works the queue. */
    public const NOT_CALLED = 'not-called';

    /** A job ready to run has waited longer than `queue.wait_minutes`. */
    public const WAITING = 'waiting';

    /** Broadcasting isn't on Reverb (BROADCAST_CONNECTION). */
    public const OFF = 'off';

    /** The Reverb server doesn't answer. */
    public const DOWN = 'down';

    /** How long a Reverb answer (or its silence) is kept - the check stays cheap. */
    private const REVERB_CACHE_SECONDS = 60;

    /**
     * What the site declares, as `processes` lists it.
     *
     * @return array{scheduler?: true, queue?: 'run-schedule'|'worker', reverb?: true}
     */
    public static function needed(): array
    {
        $declared = (array) config('y-site-kit.processes', []);
        $queue = $declared[self::QUEUE] ?? null;

        return array_filter([
            self::SCHEDULER => empty($declared[self::SCHEDULER]) ? null : true,
            self::QUEUE => in_array($queue, [self::RUN_SCHEDULE, self::WORKER], true) ? $queue : null,
            self::REVERB => empty($declared[self::REVERB]) ? null : true,
        ]);
    }

    public static function needs(string $process): bool
    {
        return isset(self::needed()[$process]);
    }

    /**
     * Each declared process, in the order scheduler, queue, Reverb.
     *
     * @return list<array{key: string, mode: ?string, status: string, reason: ?string, since: ?Carbon, detail: ?string}>
     */
    public static function check(): array
    {
        $needed = self::needed();

        return array_values(array_filter([
            isset($needed[self::SCHEDULER]) ? self::scheduler() : null,
            isset($needed[self::QUEUE]) ? self::queue($needed[self::QUEUE]) : null,
            isset($needed[self::REVERB]) ? self::reverb() : null,
        ]));
    }

    /** @return list<array{key: string, mode: ?string, status: string, reason: ?string, since: ?Carbon, detail: ?string}> those that aren't ok */
    public static function notRunning(): array
    {
        return array_values(array_filter(self::check(), fn (array $result) => $result['status'] !== 'ok'));
    }

    /** @return array{key: string, mode: ?string, status: string, reason: ?string, since: ?Carbon, detail: ?string} */
    public static function scheduler(): array
    {
        $lastRun = SchedulerHeartbeat::lastRun();

        return match (true) {
            $lastRun === null => self::result(self::SCHEDULER, null, 'warning', self::NEVER, null, 'the cron has not run yet'),
            SchedulerHeartbeat::isStale() => self::result(self::SCHEDULER, null, 'error', self::STALE, $lastRun, 'last ran '.$lastRun->toIso8601String()),
            default => self::result(self::SCHEDULER, null, 'ok', null, $lastRun),
        };
    }

    /** @return array{key: string, mode: ?string, status: string, reason: ?string, since: ?Carbon, detail: ?string} */
    public static function queue(string $mode): array
    {
        return $mode === self::WORKER ? self::worker() : self::runSchedule();
    }

    /** @return array{key: string, mode: ?string, status: string, reason: ?string, since: ?Carbon, detail: ?string} */
    public static function reverb(): array
    {
        if (config('broadcasting.default') !== 'reverb') {
            // Locally the pages often go without it; on production it's what the site said it needs.
            return self::result(self::REVERB, null, app()->isProduction() ? 'warning' : 'ok', self::OFF, null,
                'BROADCAST_CONNECTION is '.(config('broadcasting.default') ?: 'not set').', not reverb');
        }

        $isUp = Cache::remember('y-site-kit:reverb-answers', self::REVERB_CACHE_SECONDS, fn () => self::reverbAnswers() ? 'yes' : 'no') === 'yes';

        return $isUp
            ? self::result(self::REVERB, null, 'ok', null)
            : self::result(self::REVERB, null, 'error', self::DOWN, null, 'the Reverb server does not answer at '.self::reverbUrl());
    }

    /** The Reverb server's own health page (/up) where it listens - not through nginx, which answers by itself. */
    public static function reverbUrl(): string
    {
        $host = (string) config('reverb.servers.reverb.host', '127.0.0.1');
        $host = in_array($host, ['', '0.0.0.0', '::', '[::]'], true) ? '127.0.0.1' : $host;
        $port = (int) config('reverb.servers.reverb.port', 8080);

        return "http://{$host}:{$port}/up";
    }

    /** Forgets the cached Reverb answer, so the next check asks again. */
    public static function forgetReverb(): void
    {
        Cache::forget('y-site-kit:reverb-answers');
    }

    private static function reverbAnswers(): bool
    {
        try {
            return Http::connectTimeout(1)->timeout(2)->get(self::reverbUrl())->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /** A queue:work daemon: its heartbeat, then a job waiting too long. */
    private static function worker(): array
    {
        $lastSeen = WorkerHeartbeat::lastSeen();
        // Watched (production by default): a worker that never looped is worth a look.
        $isWatched = (int) config('y-site-kit.queue.worker_stale_minutes', app()->isProduction() ? 5 : 0) > 0;

        return match (true) {
            $lastSeen === null && $isWatched => self::result(self::QUEUE, self::WORKER, 'warning', self::NEVER, null, 'the queue worker has not run yet'),
            WorkerHeartbeat::isStale() => self::result(self::QUEUE, self::WORKER, 'error', self::STALE, $lastSeen, 'worker last seen '.$lastSeen->toIso8601String()),
            default => self::waiting(self::WORKER, $lastSeen),
        };
    }

    /**
     * Worked by /run-schedule: it must be called - a scheduler started some
     * other way (Ploi's Scheduler, a cron's schedule:run) beats too, but never
     * works the queue.
     */
    private static function runSchedule(): array
    {
        $lastCall = QueueRunStats::summary()['lastRun']['at'] ?? null;
        $staleMinutes = (int) config('y-site-kit.scheduler.stale_minutes');
        $heartbeat = SchedulerHeartbeat::lastRun();

        return match (true) {
            $heartbeat !== null && SchedulerHeartbeat::isStale() => self::result(self::QUEUE, self::RUN_SCHEDULE, 'error', self::STALE, $lastCall,
                'the scheduler stopped - nothing works the queue'),
            // Maintenance: /run-schedule only beats, so its calls aren't counted.
            $staleMinutes > 0 && $heartbeat !== null && ! app()->isDownForMaintenance()
                && ($lastCall === null || $lastCall->lt(now()->subMinutes($staleMinutes))) => self::result(self::QUEUE, self::RUN_SCHEDULE, 'error', self::NOT_CALLED, $lastCall,
                    ($lastCall ? '/run-schedule last called '.$lastCall->toIso8601String() : '/run-schedule never called').' - the scheduler runs, but nothing works the queue'),
            default => self::waiting(self::RUN_SCHEDULE, $lastCall),
        };
    }

    /** The oldest job ready to run (not delayed, not taken) - only the jobs table knows when it came. */
    private static function waiting(string $mode, ?Carbon $since): array
    {
        $minutes = (int) config('y-site-kit.queue.wait_minutes', 120);
        $oldest = $minutes > 0 && QueueJobs::isDatabase()
            ? DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<=', time())->min('available_at')
            : null;
        $oldestAt = $oldest ? Carbon::createFromTimestamp((int) $oldest, config('app.timezone')) : null;

        return $oldestAt?->lt(now()->subMinutes($minutes))
            ? self::result(self::QUEUE, $mode, 'warning', self::WAITING, $oldestAt, 'oldest job waits since '.$oldestAt->toIso8601String())
            : self::result(self::QUEUE, $mode, 'ok', null, $since);
    }

    /** @return array{key: string, mode: ?string, status: string, reason: ?string, since: ?Carbon, detail: ?string} */
    private static function result(string $key, ?string $mode, string $status, ?string $reason, ?Carbon $since = null, ?string $detail = null): array
    {
        return ['key' => $key, 'mode' => $mode, 'status' => $status, 'reason' => $reason, 'since' => $since, 'detail' => $detail];
    }
}
