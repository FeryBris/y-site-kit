<?php

namespace YSiteKit\Scheduler;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks the scheduler heartbeat after the response is sent, so visitors
 * never wait for it. See SchedulerHeartbeat::check().
 */
final class WatchScheduler
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        SchedulerHeartbeat::check();
    }
}
