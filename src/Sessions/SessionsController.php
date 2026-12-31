<?php

namespace YSiteKit\Sessions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use YSiteKit\Modules;

/**
 * Profil's signed-in devices, for routes the site adds in its signed-in
 * group:
 *
 *     Route::get('/zariadenia', [SessionsController::class, 'index'])->name('profile.sessions.index');
 *     Route::delete('/zariadenia', [SessionsController::class, 'destroyOthers'])->name('profile.sessions.destroy-others');
 *
 * index() is JSON (an Inertia page takes Sessions::forRequest() as a prop
 * instead); destroyOthers() takes `password`, at most 5 tries a minute per
 * user, and goes back with the `status` flash (JSON when asked for).
 */
class SessionsController
{
    public const ATTEMPTS = 5;

    public function index(Request $request): JsonResponse
    {
        abort_unless(Modules::enabled(Modules::SESSIONS), 404);

        return response()->json(['available' => Sessions::available(), 'sessions' => Sessions::forRequest($request)]);
    }

    public function destroyOthers(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless(Modules::enabled(Modules::SESSIONS), 404);

        $request->validate(['password' => ['required', 'string']]);

        $key = 'logout-other-devices:'.$request->user()->getAuthIdentifier();

        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            throw ValidationException::withMessages(['password' => __('y-site-kit::sessions.too_many', ['seconds' => RateLimiter::availableIn($key)])]);
        }

        RateLimiter::hit($key, 60);

        $ended = Sessions::logoutOtherDevices($request, (string) $request->input('password'));

        RateLimiter::clear($key);

        $message = __('y-site-kit::sessions.signed_out', ['count' => $ended]);

        return $request->expectsJson()
            ? response()->json(['message' => $message, 'ended' => $ended, 'sessions' => Sessions::forRequest($request)])
            : back()->with('status', $message);
    }
}
