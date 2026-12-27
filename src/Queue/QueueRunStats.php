<?php

namespace YSiteKit\Queue;

use Illuminate\Support\Carbon;

/**
 * Numbers for the scheduler and queue page that the queue tables don't keep:
 * jobs done and failed per day (the kit's JobProcessed / JobFailed
 * listeners), and the /run-schedule calls - how many, how many found the
 * previous one still busy, how long and how heavy (RunQueueController).
 *
 * A JSON file beside the scheduler heartbeat (y-site-kit.scheduler.state_path), so a
 * cache:clear on deploy doesn't lose it; the last DAYS days, written under
 * a file lock (a job and a page could write at once).
 */
final class QueueRunStats
{
    public const DAYS = 7;

    private const EMPTY_DAY = ['runs' => 0, 'busy' => 0, 'processed' => 0, 'failed' => 0, 'maxMs' => 0];

    public static function jobProcessed(): void
    {
        self::update(fn (array &$day) => $day['processed']++);
    }

    public static function jobFailed(): void
    {
        self::update(fn (array &$day) => $day['failed']++);
    }

    /** A /run-schedule call that found the previous one still running. */
    public static function runSkipped(): void
    {
        self::update(fn (array &$day) => $day['busy']++);
    }

    /** A /run-schedule call that finished: how long, its peak memory and jobs worked. */
    public static function runFinished(int $durationMs, float $peakMemoryMb): void
    {
        self::update(function (array &$day, array &$stats) use ($durationMs, $peakMemoryMb) {
            $day['runs']++;
            $day['maxMs'] = max($day['maxMs'], $durationMs);
            $stats['lastRun'] = ['at' => now()->toIso8601String(), 'ms' => $durationMs, 'mb' => $peakMemoryMb];
        });
    }

    /**
     * Today, the last DAYS days summed, and the last finished run.
     *
     * @return array{today: array{runs: int, busy: int, processed: int, failed: int, maxMs: int}, week: array{runs: int, busy: int, processed: int, failed: int, maxMs: int}, lastRun: ?array{at: Carbon, ms: int, mb: float}}
     */
    public static function summary(): array
    {
        $stats = self::read();
        $days = $stats['days'];
        $week = self::EMPTY_DAY;

        foreach ($days as $day) {
            foreach (['runs', 'busy', 'processed', 'failed'] as $key) {
                $week[$key] += (int) ($day[$key] ?? 0);
            }
            $week['maxMs'] = max($week['maxMs'], (int) ($day['maxMs'] ?? 0));
        }

        $lastRun = $stats['lastRun'] ?? null;

        return [
            'today' => ($days[self::today()] ?? []) + self::EMPTY_DAY,
            'week' => $week,
            'lastRun' => $lastRun ? [
                'at' => Carbon::parse($lastRun['at'])->timezone(config('app.timezone')),
                'ms' => (int) $lastRun['ms'],
                'mb' => (float) $lastRun['mb'],
            ] : null,
        ];
    }

    /** @param callable(array<string, int>&, array<string, mixed>&): void $change */
    private static function update(callable $change): void
    {
        $handle = @fopen(self::path(), 'c+');
        if (! $handle) {
            return;
        }

        try {
            flock($handle, LOCK_EX);
            $stats = self::decode((string) stream_get_contents($handle));

            $today = self::today();
            $day = ($stats['days'][$today] ?? []) + self::EMPTY_DAY;
            $change($day, $stats);
            $stats['days'][$today] = $day;

            // Only the last DAYS days.
            ksort($stats['days']);
            $stats['days'] = array_slice($stats['days'], -self::DAYS, preserve_keys: true);

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($stats));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return array{days: array<string, array<string, int>>, lastRun?: array{at: string, ms: int, mb: float}} */
    private static function read(): array
    {
        $stats = self::decode(is_file(self::path()) ? (string) @file_get_contents(self::path()) : '');
        $from = now(config('app.timezone'))->subDays(self::DAYS - 1)->toDateString();
        $stats['days'] = array_filter($stats['days'], fn (string $date) => $date >= $from, ARRAY_FILTER_USE_KEY);

        return $stats;
    }

    private static function decode(string $json): array
    {
        $stats = json_decode($json, true);
        $stats = is_array($stats) ? $stats : [];
        $stats['days'] = is_array($stats['days'] ?? null) ? $stats['days'] : [];

        return $stats;
    }

    private static function today(): string
    {
        return now(config('app.timezone'))->toDateString();
    }

    private static function path(): string
    {
        return config('y-site-kit.scheduler.state_path').'/queue-stats.json';
    }
}
