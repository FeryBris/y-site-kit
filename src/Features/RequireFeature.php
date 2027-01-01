<?php

namespace YSiteKit\Features;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A route only while its feature is on (Features::on): `feature:bulk_actions`
 * answers 404 otherwise, `feature:web_vitals,quiet` an empty 204 (a
 * collector such as a beacon). Routes stay registered, so a cached route
 * list follows the superadmin's switch at once.
 */
final class RequireFeature
{
    public function handle(Request $request, Closure $next, string $feature, ?string $mode = null): Response
    {
        if (! Features::on($feature)) {
            abort_if($mode !== 'quiet', 404);

            return response()->noContent();
        }

        return $next($request);
    }
}
