<?php

namespace YSiteKit\WebVitals;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use YSiteKit\Modules;

/**
 * POST /web-vitals - one page view's values from resources/js/web-vitals.js
 * (sendBeacon): {"page": "web.home.index", "metrics": {"LCP": 1840, "CLS": 0.02, "INP": 96}}.
 * Always 204 (a beacon reads no answer), 429 past `web_vitals.per_minute`
 * from one address (its hash only in the cache, never stored).
 *
 * A site routes it outside the CSRF check (a beacon sends no token):
 * Route::post('/web-vitals', WebVitalsController::class)
 *     ->withoutMiddleware(ValidateCsrfToken::class)->name('web-vitals').
 */
final class WebVitalsController
{
    public function __invoke(Request $request): Response
    {
        if (! Modules::enabled(Modules::WEB_VITALS)) {
            return response()->noContent(404);
        }

        $key = 'web-vitals:'.sha1((string) $request->ip());
        if (! RateLimiter::attempt($key, max(1, (int) config('y-site-kit.web_vitals.per_minute', 30)), fn () => true, 60)) {
            return response()->noContent(429);
        }

        // sendBeacon may post the JSON as text/plain.
        $data = $request->isJson() ? $request->json()->all() : json_decode((string) $request->getContent(), true);
        $page = is_array($data) && is_string($data['page'] ?? null) ? $data['page'] : '';
        $metrics = is_array($data) && is_array($data['metrics'] ?? null) ? $data['metrics'] : [];

        if ($page !== '' && WebVitals::isPage($page) && $metrics !== []) {
            WebVitals::record($page, array_slice($metrics, 0, 3, true), WebVitals::device($request->userAgent()));
        }

        return response()->noContent();
    }
}
