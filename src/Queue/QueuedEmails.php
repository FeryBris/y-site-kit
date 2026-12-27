<?php

namespace YSiteKit\Queue;

use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * E-mails (queued notifications and Mailables) still in the queue tables - waiting for
 * /run-schedule (`jobs`) or given up after retries (`failed_jobs`). Read
 * from the job payload's displayName; recipients sit in serialized data,
 * so they aren't exposed. For the site's sent e-mails page.
 */
final class QueuedEmails
{
    /** @return Collection<int, array{class: string, since: Carbon, error: ?string}> */
    public static function waiting(): Collection
    {
        return self::read('jobs', 'created_at');
    }

    /** @return Collection<int, array{class: string, since: Carbon, error: ?string}> */
    public static function failed(): Collection
    {
        return self::read('failed_jobs', 'failed_at');
    }

    private static function read(string $table, string $timeColumn): Collection
    {
        return DB::table($table)->orderBy($timeColumn)->limit(500)->get()
            ->map(function (object $job) use ($timeColumn) {
                $class = json_decode($job->payload, true)['displayName'] ?? '';
                $time = $job->{$timeColumn};

                return is_subclass_of($class, Notification::class) || is_subclass_of($class, Mailable::class) ? [
                    'class' => $class,
                    // jobs.created_at is a Unix timestamp, failed_jobs.failed_at a date.
                    'since' => is_numeric($time)
                        ? Carbon::createFromTimestamp((int) $time, config('app.timezone'))
                        : Carbon::parse($time),
                    'error' => isset($job->exception) ? strtok((string) $job->exception, "\n") : null,
                ] : null;
            })
            ->filter()
            ->values();
    }
}
