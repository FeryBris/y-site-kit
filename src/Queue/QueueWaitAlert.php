<?php

namespace YSiteKit\Queue;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use YSiteKit\Errors\ErrorReporter;
use YSiteKit\Modules;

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
            'The queue is stuck: a job ready to run has waited since %s (over %d minutes) - check the scheduler / queue worker on Plánovač.',
            $since->format('d.m.Y H:i'),
            $minutes,
        )));

        return $since;
    }
}
