<?php

namespace YSiteKit\Health;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /health/status - the site's SiteStatus as JSON, for the monitoring hub,
 * read-only. StatusGate decides who may read it. The site's route:
 *
 *     Route::get('/health/status', HealthStatusController::class)
 *         ->withoutMiddleware('web')
 *         ->middleware('throttle:30,1,health-status')
 *         ->name('health.status');
 *
 * and maintenance mode lets it through (bootstrap/app.php, `except`), so the
 * hub sees a site that's down for maintenance.
 */
final class HealthStatusController
{
    public function __invoke(Request $request, SiteStatus $status): JsonResponse
    {
        StatusGate::authorize($request);

        return $status->response()->toResponse($request);
    }
}
