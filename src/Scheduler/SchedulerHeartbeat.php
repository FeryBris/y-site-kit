<?php

namespace YSiteKit\Scheduler;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use YSiteKit\Errors\ErrorReporter;
use YSiteKit\Modules;

/**
 * Notices when the host's cron stops calling the scheduler - scheduled tasks
 * and the queue (the same request works it) would silently stop. A scheduled
 * task beats every minute (a file, so a cache:clear on deploy doesn't lose
 * it). Stale after y-site-kit.scheduler.stale_minutes (0 = not watched):
 * GET /health fails, and with the errors module WatchScheduler reports it
 * (web requests check at most every 10 minutes).
 */
final class SchedulerHeartbeat
{
    private const CHECK_EVERY_MINUTES = 10;

    public static function beat(): void
    {
        touch(self::path());
    }

    public static function lastRun(): ?Carbon
    {
        clearstatcache(true, self::path());

        return is_file(self::path()) ? Carbon::createFromTimestamp(filemtime(self::path()), config('app.timezone')) : null;
    }

    /** Has the scheduler missed its time? Never when not watched or it never ran. */
    public static function isStale(): bool
    {
        $staleMinutes = self::staleMinutes();
        $lastRun = self::lastRun();

        return $staleMinutes > 0 && $lastRun !== null && $lastRun->lt(now()->subMinutes($staleMinutes));
    }

    /** Reports a stopped cron to error monitoring - at most every 10 minutes, only with the errors module. */
    public static function check(): void
    {
        $staleMinutes = self::staleMinutes();

        if ($staleMinutes <= 0 || ! Modules::enabled(Modules::ERRORS)
            || ! Cache::add('scheduler-heartbeat:checked', true, now()->addMinutes(self::CHECK_EVERY_MINUTES))) {
            return;
        }

        $lastRun = self::lastRun();

        // Never ran (fresh install, or the file was deleted): start the
        // clock now, so a cron that isn't set up is reported too.
        if (! $lastRun) {
            self::beat();

            return;
        }

        if ($lastRun->lt(now()->subMinutes($staleMinutes))) {
            ErrorReporter::record(SchedulerStoppedException::since($lastRun));
        }
    }

    private static function staleMinutes(): int
    {
        return (int) config('y-site-kit.scheduler.stale_minutes');
    }

    private static function path(): string
    {
        return config('y-site-kit.scheduler.state_path').'/scheduler-heartbeat';
    }
}
