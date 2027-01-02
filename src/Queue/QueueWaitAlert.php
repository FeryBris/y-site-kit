<?php

namespace YSiteKit\Queue;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use YSiteKit\Errors\ErrorReporter;
use YSiteKit\Modules;
use YSiteKit\Scheduler\SchedulerHeartbeat;

/**
 * An e-mail when the queue is stuck: the oldest job ready to run (not
 * delayed, not taken) has waited longer than `queue.alert_minutes`. It goes
 * the error e-mail's way (the errors module) - one entry in Chyby, at most
 * one mail an hour - instead of only the warning on the page. Checked
 * after a response (WatchScheduler), at most every CHECK_EVERY_MINUTES, so
 * it works when the scheduler itself stopped; only the database queue knows
 * when a job came.
 */
final class QueueWaitAlert
{
    public const CHECK_EVERY_MINUTES = 15;

    /** Reports a stuck queue; returns since when the oldest job waits, or null. */
    public static function check(): ?Carbon
    {
        $minutes = (int) config('y-site-kit.queue.alert_minutes', 120);
        if ($minutes <= 0 || ! Modules::enabled(Modules::QUEUE) || ! Modules::enabled(Modules::ERRORS) || ! QueueJobs::isDatabase()
            || ! Cache::add('queue-wait-alert:checked', true, now()->addMinutes(self::CHECK_EVERY_MINUTES))) {
            return null;
        }

        $oldest = DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<=', time())->min('available_at');
        $since = $oldest ? Carbon::createFromTimestamp((int) $oldest, config('app.timezone')) : null;
        if (! $since?->lt(now()->subMinutes($minutes))) {
            return null;
        }

        ErrorReporter::record(new QueueWaitingTooLong(sprintf(
            'The queue is stuck: a job ready to run has waited since %s (over %d minutes) - %s',
            $since->format('d.m.Y H:i'),
            $minutes,
            self::cause() ?? 'check the scheduler / queue worker on Plánovač.',
        )));

        return $since;
    }

    /**
     * The likely cause, when it's clear: the scheduler runs (its heartbeat is
     * fresh) but /run-schedule - the only thing that works the queue without
     * a worker daemon - hasn't run for a while, i.e. the cron calls
     * `schedule:run` instead of the URL (scapt staging on Ploi, 2027-01-02).
     */
    public static function cause(): ?string
    {
        if (WorkerHeartbeat::isWatched()) {
            return null;
        }

        $heartbeat = SchedulerHeartbeat::lastRun();
        $lastRun = QueueRunStats::summary()['lastRun']['at'] ?? null;
        if (! $heartbeat?->gt(now()->subMinutes(10)) || $lastRun?->gt(now()->subMinutes(30))) {
            return null;
        }

        return sprintf(
            'the scheduler runs (last %s), but nothing works the queue (/run-schedule: %s). On a server (Ploi): run a queue worker daemon, `php artisan queue:work --queue=default,media`, and set QUEUE_WORKER=true. On shared hosting: the cron calls /run-schedule, not `php artisan schedule:run`.',
            $heartbeat->format('d.m.Y H:i'),
            $lastRun ? 'last '.$lastRun->format('d.m.Y H:i') : 'never',
        );
    }
}
