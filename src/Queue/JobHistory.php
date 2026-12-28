<?php

namespace YSiteKit\Queue;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Did it run?" - the queue's last jobs: which job, when, how long, done or
 * failed (the kit's JobProcessing / JobProcessed / JobFailed listeners). The
 * scheduler and queue page lists them; a job put back for a retry isn't
 * listed until its last try, a routine job (`queue.quiet_jobs`) only when
 * it fails.
 *
 * A JSON file beside the queue stats (y-site-kit.scheduler.state_path) - no
 * table, the last KEEP_DAYS days and at most MAX jobs, written under a file
 * lock. A failure keeps only the exception's class and the start of its
 * message; the whole exception stays in failed_jobs.
 *
 * Each job is tagged with the records it carries (`Reservation:5`, the
 * models its payload names - a notification's recipient too), so
 * forTag() finds everything the queue did for one record.
 */
final class JobHistory
{
    public const KEEP_DAYS = 3;

    public const MAX = 300;

    /** @var array<string, int> When each job of this worker process started (hrtime). */
    private static array $started = [];

    public static function started(Job $job): void
    {
        self::$started[self::key($job)] = hrtime(true);
    }

    public static function processed(Job $job): void
    {
        if ($job->hasFailed() || $job->isReleased()) {
            unset(self::$started[self::key($job)]);

            return;
        }
        self::add($job, 'done', null);
    }

    public static function failed(Job $job, Throwable $exception): void
    {
        self::add($job, 'failed', class_basename($exception).': '.Str::limit(trim(strtok($exception->getMessage(), "\n") ?: ''), 120));
    }

    /**
     * Per job: how often it ran in the kept days, how many failed, its
     * average and longest run - to see which job got slow. Slowest first.
     *
     * @return Collection<int, array{job: string, runs: int, failed: int, avgMs: ?int, maxMs: ?int, lastAt: Carbon}>
     */
    public static function byJob(): Collection
    {
        return self::recent(self::MAX)
            ->groupBy('job')
            ->map(function (Collection $runs, string $job) {
                $timed = $runs->pluck('ms')->filter(fn ($ms) => $ms !== null);

                return [
                    'job' => $job,
                    'runs' => $runs->count(),
                    'failed' => $runs->where('status', 'failed')->count(),
                    'avgMs' => $timed->isEmpty() ? null : (int) round($timed->avg()),
                    'maxMs' => $timed->isEmpty() ? null : (int) $timed->max(),
                    'lastAt' => $runs->first()['at'],
                ];
            })
            ->sortByDesc(fn (array $job) => $job['avgMs'] ?? -1)
            ->values();
    }

    /**
     * The newest jobs first.
     *
     * @return Collection<int, array{job: string, queue: string, at: Carbon, ms: ?int, status: string, error: ?string, tags: list<string>}>
     */
    public static function recent(int $limit = 50): Collection
    {
        $from = now()->subDays(self::KEEP_DAYS);

        return collect(self::read())
            ->map(fn (array $entry) => [
                'job' => (string) ($entry['job'] ?? ''),
                'queue' => (string) ($entry['queue'] ?? ''),
                'at' => Carbon::parse($entry['at'] ?? 'now')->timezone(config('app.timezone')),
                'ms' => isset($entry['ms']) ? (int) $entry['ms'] : null,
                'status' => ($entry['status'] ?? '') === 'failed' ? 'failed' : 'done',
                'error' => $entry['error'] ?? null,
                'tags' => array_values(array_filter((array) ($entry['tags'] ?? []), 'is_string')),
            ])
            ->filter(fn (array $entry) => $entry['at']->gte($from))
            ->sortByDesc(fn (array $entry) => $entry['at']->getTimestamp())
            ->take($limit)
            ->values();
    }

    /**
     * The kept jobs tagged with this record (`Reservation:5`), newest first.
     *
     * @return Collection<int, array{job: string, queue: string, at: Carbon, ms: ?int, status: string, error: ?string, tags: list<string>}>
     */
    public static function forTag(string $tag): Collection
    {
        return self::recent(self::MAX)->filter(fn (array $entry) => in_array($tag, $entry['tags'], true))->values();
    }

    /**
     * The records a job carries, from its payload without running it: each
     * model it serialized (a ModelIdentifier - class and id), as
     * `Basename:id`, at most 5.
     *
     * @return list<string>
     */
    public static function tags(Job $job): array
    {
        $command = (string) ($job->payload()['data']['command'] ?? '');
        if ($command === '' || ! str_contains($command, 'ModelIdentifier')) {
            return [];
        }

        preg_match_all('/s:5:"class";s:\d+:"([^"]+)";s:2:"id";(?:i:(\d+)|s:\d+:"([^"]*)")/', $command, $matches, PREG_SET_ORDER);

        return collect($matches)
            ->map(fn (array $match) => class_basename($match[1]).':'.(($match[2] ?? '') !== '' ? $match[2] : ($match[3] ?? '')))
            ->filter(fn (string $tag) => ! str_ends_with($tag, ':'))
            ->unique()
            ->take(5)
            ->values()
            ->all();
    }

    private static function add(Job $job, string $status, ?string $error): void
    {
        $key = self::key($job);
        $ms = isset(self::$started[$key]) ? (int) round((hrtime(true) - self::$started[$key]) / 1_000_000) : null;
        unset(self::$started[$key]);

        // Routine jobs (`queue.quiet_jobs`) stay out of the list - unless they fail.
        $name = class_basename($job->resolveName());
        if ($status === 'done' && in_array($name, (array) config('y-site-kit.queue.quiet_jobs', []), true)) {
            return;
        }

        $entry = [
            'job' => $name,
            'queue' => (string) $job->getQueue(),
            'at' => now()->toIso8601String(),
            'ms' => $ms,
            'status' => $status,
            'error' => $error,
            'tags' => self::tags($job),
        ];

        $handle = @fopen(self::path(), 'c+');
        if (! $handle) {
            return;
        }

        try {
            flock($handle, LOCK_EX);
            $entries = json_decode((string) stream_get_contents($handle), true);
            $entries = is_array($entries) ? $entries : [];
            $from = now()->subDays(self::KEEP_DAYS)->toIso8601String();
            $entries = array_values(array_filter($entries, fn ($e) => is_array($e) && ($e['at'] ?? '') >= $from));
            $entries[] = $entry;
            $entries = array_slice($entries, -self::MAX);

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($entries));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return array<int, array<string, mixed>> */
    private static function read(): array
    {
        $entries = is_file(self::path()) ? json_decode((string) @file_get_contents(self::path()), true) : [];

        return is_array($entries) ? array_values(array_filter($entries, 'is_array')) : [];
    }

    private static function key(Job $job): string
    {
        return $job->getConnectionName().':'.($job->uuid() ?? $job->getJobId());
    }

    private static function path(): string
    {
        return config('y-site-kit.scheduler.state_path').'/job-history.json';
    }
}
