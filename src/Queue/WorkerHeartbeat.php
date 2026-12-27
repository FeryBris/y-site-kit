<?php

namespace YSiteKit\Queue;

use Illuminate\Support\Carbon;

/**
 * A site with a queue worker daemon (`y-site-kit.queue.worker`): the worker
 * touches a file on every loop, so the status can tell a stopped worker.
 * The file holds what it serves ("redis: default,media").
 */
final class WorkerHeartbeat
{
    public static function beat(string $connection, string $queue): void
    {
        if ($connection !== config('queue.default')) {
            return;
        }

        $worker = "{$connection}: {$queue}";
        // Every loop (a few seconds): only written when what it serves changed.
        if (! is_file(self::path()) || @file_get_contents(self::path()) !== $worker) {
            @file_put_contents(self::path(), $worker);
        } else {
            @touch(self::path());
        }
    }

    /** The connection and queues of the worker that beat last ("redis: default,media"). */
    public static function worker(): ?string
    {
        return is_file(self::path()) ? (trim((string) @file_get_contents(self::path())) ?: null) : null;
    }

    public static function lastSeen(): ?Carbon
    {
        clearstatcache(true, self::path());

        return is_file(self::path())
            ? Carbon::createFromTimestamp(filemtime(self::path()), config('app.timezone'))
            : null;
    }

    /** Seen once, then not for `worker_stale_minutes` (0 = never stale). */
    public static function isStale(): bool
    {
        // A site's own `queue` settings without it: the kit's default.
        $minutes = (int) config('y-site-kit.queue.worker_stale_minutes', app()->isProduction() ? 5 : 0);
        $lastSeen = self::lastSeen();

        return $minutes > 0 && $lastSeen !== null && $lastSeen->lt(now()->subMinutes($minutes));
    }

    public static function isWorkerMode(): bool
    {
        return (bool) config('y-site-kit.queue.worker');
    }

    /**
     * The heartbeat is kept: worker mode, or a site whose database queue a
     * worker daemon works while the status reads the jobs table
     * (`processes.queue` = 'worker').
     */
    public static function isWatched(): bool
    {
        return self::isWorkerMode() || config('y-site-kit.processes.queue') === 'worker';
    }

    private static function path(): string
    {
        return rtrim((string) config('y-site-kit.scheduler.state_path', storage_path('framework')), '/').'/queue-worker-heartbeat';
    }
}
