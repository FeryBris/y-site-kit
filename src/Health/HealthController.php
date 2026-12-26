<?php

namespace YSiteKit\Health;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * GET /health for an outside uptime monitor (UptimeRobot, Better Stack):
 * "OK" or 503 "ERROR" (HealthChecks) - which check failed only goes to the
 * log, never out. The site's route: withoutMiddleware('web'), name 'health'.
 */
final class HealthController
{
    public function __invoke(): Response
    {
        $failed = HealthChecks::failed();

        if ($failed) {
            Log::warning('health.failed', ['checks' => $failed]);
        }

        return response($failed ? 'ERROR' : 'OK', $failed ? 503 : 200, [
            'Content-Type' => 'text/plain',
            'Cache-Control' => 'no-store',
        ]);
    }
}
