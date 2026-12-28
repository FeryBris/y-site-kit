<?php

namespace YSiteKit\Performance;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * A request slower than `slow.request_ms` (3000 ms; 0 = off): into SlowLog
 * for the Chyby page, and into storage/logs/slow-requests.log (the site's
 * `slow_requests` channel) - where the time went (boot, the request
 * itself, the work after the response) and how much of it was the database
 * and Redis. Written at terminate, which PHP still reaches after the web
 * server has given up on the request (a 504), so a hang leaves a trace.
 */
final class SlowRequests
{
    // Laravel calls terminate() on a fresh instance - the measurements travel
    // on the request.
    private const ATTRIBUTE = 'slow-request-timing';

    public function handle(Request $request, Closure $next): Response
    {
        if ((int) config('y-site-kit.slow.request_ms', 3000) <= 0) {
            return $next($request);
        }

        $timing = (object) [
            'handleStart' => microtime(true),
            'handleEnd' => null,
            'queries' => 0,
            'queryMs' => 0.0,
            'redisCommands' => 0,
            'redisMs' => 0.0,
        ];
        $request->attributes->set(self::ATTRIBUTE, $timing);

        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($timing) {
            $timing->queries++;
            $timing->queryMs += $query->time;
        });

        if (in_array('redis', [config('cache.default'), config('queue.default'), config('session.driver')], true)) {
            try {
                Redis::enableEvents();
                Event::listen(CommandExecuted::class, function (CommandExecuted $command) use ($timing) {
                    $timing->redisCommands++;
                    $timing->redisMs += $command->time;
                });
            } catch (Throwable) {
                // Redis itself may be what's failing - the request goes on.
            }
        }

        $response = $next($request);
        $timing->handleEnd = microtime(true);

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $timing = $request->attributes->get(self::ATTRIBUTE);
        $threshold = (int) config('y-site-kit.slow.request_ms', 3000);
        if (! $timing || $threshold <= 0) {
            return;
        }

        $start = defined('LARAVEL_START') ? LARAVEL_START : $timing->handleStart;
        $end = microtime(true);
        $totalMs = ($end - $start) * 1000;

        if ($totalMs < $threshold) {
            return;
        }

        $handleEnd = $timing->handleEnd ?? $end;
        $route = $request->route();
        $page = $route ? ($route->getName() ?? $route->uri()) : $request->path();
        SlowLog::add(SlowLog::REQUEST, $request->method().' '.$page, (int) round($totalMs), '/'.ltrim($request->path(), '/'));

        if (! config('logging.channels.slow_requests')) {
            return;
        }

        Log::channel('slow_requests')->warning('slow_request', [
            'method' => $request->method(),
            'url' => $request->fullUrlWithoutQuery('key'), // The cron's secret.
            'inertia' => $request->hasHeader('X-Inertia'),
            'status' => $response->getStatusCode(),
            'total_ms' => round($totalMs),
            'boot_ms' => round(($timing->handleStart - $start) * 1000),
            'request_ms' => round(($handleEnd - $timing->handleStart) * 1000),
            'after_response_ms' => round(($end - $handleEnd) * 1000),
            'db_queries' => $timing->queries,
            'db_ms' => round($timing->queryMs),
            'redis_commands' => $timing->redisCommands,
            'redis_ms' => round($timing->redisMs),
            // Close to the hosting's memory limit = the next heavier one may get killed (502).
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            'user' => $request->user()?->getKey(),
        ]);
    }
}
