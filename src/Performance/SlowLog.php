<?php

namespace YSiteKit\Performance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Slow requests and slow queries, for the Chyby page: what was slow, how
 * long, on which page (SlowRequests, SlowQueries). No values from the
 * request or the query - the SQL has `?` where they were.
 *
 * A JSON file beside the queue stats (y-site-kit.scheduler.state_path) - no
 * table, the last KEEP_DAYS days and at most MAX entries, written under a
 * file lock; slow ones are rare, so a write is too.
 */
final class SlowLog
{
    public const KEEP_DAYS = 7;

    public const MAX = 500;

    public const REQUEST = 'request';

    public const QUERY = 'query';

    /** @param  self::REQUEST|self::QUERY  $type */
    public static function add(string $type, string $key, int $ms, ?string $page): void
    {
        $entry = [
            'type' => $type,
            'key' => Str::limit($key, 500, ''),
            'ms' => $ms,
            'page' => $page !== null ? Str::limit($page, 255, '') : null,
            'at' => now()->toIso8601String(),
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

    /**
     * One row per slow request (method and route) or query (its SQL): how
     * often in the kept days, average and longest, the last page. Longest
     * first.
     *
     * @param  self::REQUEST|self::QUERY  $type
     * @return Collection<int, array{key: string, count: int, avgMs: int, maxMs: int, page: ?string, lastAt: Carbon}>
     */
    public static function byKey(string $type): Collection
    {
        $from = now()->subDays(self::KEEP_DAYS);

        return collect(self::read())
            ->filter(fn (array $entry) => ($entry['type'] ?? '') === $type)
            ->map(fn (array $entry) => [
                'key' => (string) ($entry['key'] ?? ''),
                'ms' => (int) ($entry['ms'] ?? 0),
                'page' => $entry['page'] ?? null,
                'at' => Carbon::parse($entry['at'] ?? 'now')->timezone(config('app.timezone')),
            ])
            ->filter(fn (array $entry) => $entry['at']->gte($from))
            ->sortByDesc(fn (array $entry) => $entry['at']->getTimestamp())
            ->groupBy('key')
            ->map(fn (Collection $rows, string $key) => [
                'key' => $key,
                'count' => $rows->count(),
                'avgMs' => (int) round($rows->avg('ms')),
                'maxMs' => (int) $rows->max('ms'),
                'page' => $rows->first()['page'],
                'lastAt' => $rows->first()['at'],
            ])
            ->sortByDesc('maxMs')
            ->values();
    }

    /** @return array<int, array<string, mixed>> */
    private static function read(): array
    {
        $entries = is_file(self::path()) ? json_decode((string) @file_get_contents(self::path()), true) : [];

        return is_array($entries) ? array_values(array_filter($entries, 'is_array')) : [];
    }

    private static function path(): string
    {
        return config('y-site-kit.scheduler.state_path').'/slow-log.json';
    }
}
