<?php

namespace YSiteKit\Queue;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Every job in the database queue tables - waiting for /run-schedule
 * (`jobs`) or given up after its retries (`failed_jobs`), for the site's
 * scheduler and queue page. Named from the payload's displayName; the job's data
 * (recipients etc.) stays serialized and isn't shown.
 */
final class QueueJobs
{
    private const LIMIT = 200;

    private static ?Closure $label = null;

    /** @return Collection<int, array{id: int, name: string, queue: string, attempts: int, since: Carbon, availableAt: ?Carbon, isRunning: bool}> */
    public static function waiting(): Collection
    {
        if (! self::isDatabase()) {
            return collect();
        }

        return DB::table('jobs')->orderBy('id')->limit(self::LIMIT)->get()
            ->map(fn (object $job) => [
                'id' => (int) $job->id,
                'name' => self::name($job->payload),
                'queue' => $job->queue,
                'attempts' => (int) $job->attempts,
                'since' => self::time($job->created_at),
                // Later than created: a delayed job, or a retry after a failed attempt.
                'availableAt' => $job->available_at > $job->created_at ? self::time($job->available_at) : null,
                'isRunning' => $job->reserved_at !== null,
            ]);
    }

    /** @return Collection<int, array{uuid: string, name: string, queue: string, failedAt: Carbon, error: string}> */
    public static function failed(): Collection
    {
        return DB::table('failed_jobs')->latest('failed_at')->limit(self::LIMIT)->get()
            ->map(fn (object $job) => [
                'uuid' => $job->uuid,
                'name' => self::name($job->payload),
                'queue' => $job->queue,
                'failedAt' => Carbon::parse($job->failed_at),
                'error' => (string) strtok((string) $job->exception, "\n"),
            ]);
    }

    /** @return array<string, int> queue => waiting jobs */
    public static function counts(): array
    {
        // Another store (Redis): its sizes - the jobs themselves aren't listed.
        if (! self::isDatabase()) {
            return collect(config('y-site-kit.queue.queues', ['default']))
                ->mapWithKeys(fn (string $queue) => [$queue => Queue::size($queue)])->filter()->all();
        }

        return DB::table('jobs')->selectRaw('queue, COUNT(*) as total')->groupBy('queue')
            ->pluck('total', 'queue')->map(fn ($total) => (int) $total)->all();
    }

    /**
     * The queue tables in numbers: waiting (of them running now / delayed
     * to later), failed in all and in the last 24 hours.
     *
     * @return array{waiting: int, running: int, delayed: int, failed: int, failedDay: int}
     */
    public static function totals(): array
    {
        if (! self::isDatabase()) {
            return [
                'waiting' => array_sum(self::counts()),
                'running' => 0,
                'delayed' => 0,
                'failed' => DB::table('failed_jobs')->count(),
                'failedDay' => DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count(),
            ];
        }

        $jobs = DB::table('jobs')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN reserved_at IS NULL THEN 0 ELSE 1 END) as running')
            ->selectRaw('SUM(CASE WHEN reserved_at IS NULL AND available_at > ? THEN 1 ELSE 0 END) as later', [time()])
            ->first();

        return [
            'waiting' => (int) ($jobs->total ?? 0),
            'running' => (int) ($jobs->running ?? 0),
            'delayed' => (int) ($jobs->later ?? 0),
            'failed' => DB::table('failed_jobs')->count(),
            'failedDay' => DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count(),
        ];
    }

    /** How a job is named on the site's pages, e.g. a notification by its e-mail's label; null = the class's short name. */
    public static function labelUsing(?Closure $label): void
    {
        self::$label = $label;
    }

    /** The jobs table holds the queue - all but a worker daemon's other store (Redis). */
    public static function isDatabase(): bool
    {
        return ! WorkerHeartbeat::isWorkerMode()
            || config('queue.connections.'.config('queue.default').'.driver') === 'database';
    }

    private static function name(string $payload): string
    {
        $class = (string) (json_decode($payload, true)['displayName'] ?? '');

        return (self::$label ? (self::$label)($class) : null) ?? class_basename($class);
    }

    private static function time(int|string $timestamp): Carbon
    {
        return Carbon::createFromTimestamp((int) $timestamp, config('app.timezone'));
    }
}
