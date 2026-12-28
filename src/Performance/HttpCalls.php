<?php

namespace YSiteKit\Performance;

use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use YSiteKit\Errors\ErrorReporter;

/**
 * Every outgoing `Http::` call (the client's ResponseReceived /
 * ConnectionFailed events): which service (host), the method and path
 * without the query string, the status, how long - for the Chyby page,
 * which lists them per service. When a service's last `http.alert_failures`
 * calls (5) all failed - no answer or a 5xx - it's reported as an error
 * (e-mailed at most hourly, like any error). Work that calls many outside
 * addresses (the link check) goes through quietly() and isn't listed.
 *
 * A JSON file beside the queue stats (y-site-kit.scheduler.state_path) - no
 * table, the last KEEP_DAYS days and at most MAX calls, written under a
 * file lock. No headers, bodies or query strings (tokens, keys).
 */
final class HttpCalls
{
    public const KEEP_DAYS = 3;

    public const MAX = 1000;

    private const QUIET = 'y-site-kit.http.quiet';

    /**
     * Runs $work without listing its calls.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function quietly(callable $work): mixed
    {
        $was = Context::getHidden(self::QUIET);
        Context::addHidden(self::QUIET, true);

        try {
            return $work();
        } finally {
            $was === null ? Context::forgetHidden(self::QUIET) : Context::addHidden(self::QUIET, $was);
        }
    }

    public static function received(ResponseReceived $event): void
    {
        $seconds = $event->response->transferStats?->getTransferTime();
        self::add($event->request, $event->response->status(), $seconds !== null ? (int) round($seconds * 1000) : null);
    }

    public static function failed(ConnectionFailed $event): void
    {
        self::add($event->request, null, null);
    }

    /**
     * One row per service: calls in the kept days, how many failed, the
     * average time, the last call's status and time, and how many of the
     * last calls failed in a row. Most failing first, then most called.
     *
     * @return Collection<int, array{host: string, calls: int, failed: int, avgMs: ?int, lastStatus: ?int, lastPath: string, lastAt: Carbon, failingInRow: int}>
     */
    public static function byHost(): Collection
    {
        return self::recent()
            ->groupBy('host')
            ->map(function (Collection $calls, string $host) {
                $timed = $calls->pluck('ms')->filter(fn ($ms) => $ms !== null);
                $inRow = 0;
                foreach ($calls as $call) {
                    if (! self::isFailure($call['status'])) {
                        break;
                    }
                    $inRow++;
                }

                return [
                    'host' => $host,
                    'calls' => $calls->count(),
                    'failed' => $calls->filter(fn (array $call) => self::isFailure($call['status']))->count(),
                    'avgMs' => $timed->isEmpty() ? null : (int) round($timed->avg()),
                    'lastStatus' => $calls->first()['status'],
                    'lastPath' => $calls->first()['method'].' '.$calls->first()['path'],
                    'lastAt' => $calls->first()['at'],
                    'failingInRow' => $inRow,
                ];
            })
            ->sortBy([['failingInRow', 'desc'], ['calls', 'desc']])
            ->values();
    }

    /** @return Collection<int, array{host: string, method: string, path: string, status: ?int, ms: ?int, at: Carbon}> Newest first. */
    public static function recent(): Collection
    {
        $from = now()->subDays(self::KEEP_DAYS);

        return collect(self::read())
            ->map(fn (array $entry) => [
                'host' => (string) ($entry['host'] ?? ''),
                'method' => (string) ($entry['method'] ?? ''),
                'path' => (string) ($entry['path'] ?? ''),
                'status' => isset($entry['status']) ? (int) $entry['status'] : null,
                'ms' => isset($entry['ms']) ? (int) $entry['ms'] : null,
                'at' => Carbon::parse($entry['at'] ?? 'now')->timezone(config('app.timezone')),
            ])
            ->filter(fn (array $entry) => $entry['at']->gte($from))
            ->sortByDesc(fn (array $entry) => $entry['at']->getTimestamp())
            ->values();
    }

    private static function isFailure(?int $status): bool
    {
        return $status === null || $status >= 500;
    }

    private static function add(Request $request, ?int $status, ?int $ms): void
    {
        if (Context::getHidden(self::QUIET)) {
            return;
        }

        $url = parse_url($request->url());
        $host = (string) ($url['host'] ?? '');
        if ($host === '') {
            return;
        }

        $entry = [
            'host' => $host,
            'method' => $request->method(),
            'path' => Str::limit($url['path'] ?? '/', 200, ''),
            'status' => $status,
            'ms' => $ms,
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

        if (self::isFailure($status)) {
            self::alertIfFailing($host, $entries);
        }
    }

    /** @param  array<int, array<string, mixed>>  $entries  oldest first, this call last */
    private static function alertIfFailing(string $host, array $entries): void
    {
        $limit = (int) config('y-site-kit.http.alert_failures', 5);
        if ($limit <= 0) {
            return;
        }

        $last = array_slice(array_values(array_filter($entries, fn (array $e) => ($e['host'] ?? '') === $host)), -$limit);
        if (count($last) < $limit || collect($last)->contains(fn (array $e) => ! self::isFailure(isset($e['status']) ? (int) $e['status'] : null))) {
            return;
        }

        $status = end($last)['status'] ?? null;
        ErrorReporter::record(new ServiceKeepsFailing(sprintf(
            '%s: the last %d calls failed (%s)',
            $host,
            $limit,
            $status ? "HTTP {$status}" : 'no answer',
        )));
    }

    /** @return array<int, array<string, mixed>> */
    private static function read(): array
    {
        $entries = is_file(self::path()) ? json_decode((string) @file_get_contents(self::path()), true) : [];

        return is_array($entries) ? array_values(array_filter($entries, 'is_array')) : [];
    }

    private static function path(): string
    {
        return config('y-site-kit.scheduler.state_path').'/http-calls.json';
    }
}
