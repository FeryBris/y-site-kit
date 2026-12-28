<?php

namespace YSiteKit\Scheduler;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use YSiteKit\Queue\QueueWaitAlert;

/**
 * Checks the scheduler heartbeat and a stuck queue after the response is
 * sent, so visitors never wait for it. See SchedulerHeartbeat::check() and
 * QueueWaitAlert::check().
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
        QueueWaitAlert::check();
    }
}
