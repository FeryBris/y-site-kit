<?php

namespace YSiteKit\Features;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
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

    /** Whether a route's features are on - for the links a page offers (a route left out while its feature is off). */
    public static function allows(Route $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'feature:')
                && ! Features::on(explode(',', substr($middleware, strlen('feature:')))[0])) {
                return false;
            }
        }

        return true;
    }
}
