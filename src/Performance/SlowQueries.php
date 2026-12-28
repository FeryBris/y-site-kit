<?php

namespace YSiteKit\Performance;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/**
 * A query slower than `slow.query_ms` (1500 ms; 0 = off): into the
 * `slow_queries` log channel when the site has one, and into SlowLog for
 * the Chyby page. The SQL only, without the values: session ids, visitors'
 * addresses, the cron's key.
 */
final class SlowQueries
{
    public static function queried(QueryExecuted $query): void
    {
        $threshold = (int) config('y-site-kit.slow.query_ms', 1500);
        if ($threshold <= 0 || $query->time <= $threshold) {
            return;
        }

        $route = Route::current();
        $page = $route ? ($route->getName() ?? $route->uri()) : (app()->runningInConsole() ? 'console' : null);

        if (config('logging.channels.slow_queries')) {
            Log::channel('slow_queries')->warning('slow_query', [
                'sql' => $query->sql,
                'time_ms' => round($query->time),
                'route' => $route?->getName(),
                'controller' => $route?->getActionName(),
            ]);
        }

        SlowLog::add(SlowLog::QUERY, $query->sql, (int) round($query->time), $page);
    }
}
