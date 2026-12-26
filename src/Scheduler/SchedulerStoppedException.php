<?php

namespace YSiteKit\Scheduler;

use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Reported (never thrown) by SchedulerHeartbeat when the scheduler hasn't
 * run for a while - the host's cron job has most likely stopped.
 */
final class SchedulerStoppedException extends RuntimeException
{
    public static function since(Carbon $lastRun): self
    {
        return new self(
            "Scheduled tasks and the queue haven't run since {$lastRun->timezone(config('app.timezone'))->format('Y-m-d H:i')} "
            .'- check the cron job in the hosting administration (it calls /run-schedule every minute).'
        );
    }
}
