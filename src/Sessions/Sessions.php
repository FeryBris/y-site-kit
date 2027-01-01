<?php

namespace YSiteKit\Sessions;

use hisorange\BrowserDetect\Facade as Browser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;
use YSiteKit\Audit\AuditLog;
use YSiteKit\Modules;
use YSiteKit\PageViews\VisitCountry;

/**
 * Profil's signed-in devices (the sessions module): the user's sessions in
 * the database (SESSION_DRIVER=database) with the browser, the system, the
 * country (the page views' lookup, when `page_views.country` is on) and the
 * last activity, the current one marked - and "sign out everywhere else",
 * the framework's way: the current password confirmed, then
 * Auth::logoutOtherDevices() (the password rehashed, which AuthenticateSession
 * and the recaller cookies check), a new remember token (a "remember me"
 * cookie on another device stops working; this device's is sent again), the
 * other session rows deleted, and an audit entry.
 *
 * A session's id never leaves the server - each row is shown by a hash of it.
 */
final class Sessions
{
    /** Whether the sessions are in the database (others can't be listed). */
    public static function available(): bool
    {
        return config('session.driver') === 'database';
    }

    /**
     * The user's sessions, the current one first, then by the last activity.
     *
     * @return list<array{key: string, browser: ?string, platform: ?string, device_type: string, ip: ?string, country: ?string, last_active_at: string, is_current: bool}>
     */
    public static function forUser(Authenticatable $user, ?string $currentId = null): array
    {
        if (! self::available()) {
            return [];
        }

        return self::table()
            ->where('user_id', $user->getAuthIdentifier())
            ->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn (object $row) => self::describe($row, $currentId))
            ->sortByDesc('is_current')
            ->values()
            ->all();
    }

    /** forUser() for the request's user and session - Profil's `sessions` prop. */
    public static function forRequest(Request $request): array
    {
        if (! Modules::enabled(Modules::SESSIONS)) {
            return [];
        }

        $user = $request->user();

        return $user ? self::forUser($user, $request->hasSession() ? $request->session()->getId() : null) : [];
    }

    /**
     * Signs the request's user out everywhere but here; returns how many
     * other sessions were ended. A wrong password: a ValidationException
     * on `password`.
     */
    public static function logoutOtherDevices(Request $request, string $password): int
    {
        $user = $request->user();

        if (! $user || ! Hash::check($password, (string) $user->getAuthPassword())) {
            throw ValidationException::withMessages(['password' => __('y-site-kit::sessions.wrong_password')]);
        }

        // The new remember token is saved with the rehashed password, and
        // logoutOtherDevices() sends this device's cookie again with both.
        if ($user->getRememberTokenName() !== '') {
            $user->setRememberToken(Str::random(60));
        }

        Auth::guard()->logoutOtherDevices($password);

        $ended = self::available()
            ? self::table()
                ->where('user_id', $user->getAuthIdentifier())
                ->where('id', '!=', $request->hasSession() ? $request->session()->getId() : '')
                ->delete()
            : 0;

        if ($user instanceof Model) {
            AuditLog::record('logged-out-other-devices', $user, AuditLog::nameOf($user), ['sessions' => ['new' => $ended]]);
        }

        return $ended;
    }

    /** The key a row is shown by - not the session id itself. */
    public static function keyOf(string $sessionId): string
    {
        return substr(hash_hmac('sha256', $sessionId, (string) config('app.key')), 0, 16);
    }

    private static function describe(object $row, ?string $currentId): array
    {
        $client = self::client((string) $row->user_agent);

        return [
            'key' => self::keyOf((string) $row->id),
            ...$client,
            'ip' => $row->ip_address,
            'country' => VisitCountry::of($row->ip_address),
            'last_active_at' => Carbon::createFromTimestamp((int) $row->last_activity)->toIso8601String(),
            'is_current' => $currentId !== null && hash_equals((string) $row->id, $currentId),
        ];
    }

    /** @return array{browser: ?string, platform: ?string, device_type: string} */
    private static function client(string $userAgent): array
    {
        if ($userAgent === '') {
            return ['browser' => null, 'platform' => null, 'device_type' => 'desktop'];
        }

        try {
            $browser = Browser::parse($userAgent);
        } catch (Throwable) {
            return ['browser' => null, 'platform' => null, 'device_type' => 'desktop'];
        }

        // "Firefox 121", "Windows 10" - the family and its major version.
        $name = fn (string $family, int $major) => $family !== '' && $family !== 'Unknown'
            ? trim($family.' '.($major ?: ''))
            : null;

        return [
            'browser' => $name($browser->browserFamily(), $browser->browserVersionMajor()),
            'platform' => $name($browser->platformFamily(), $browser->platformVersionMajor()),
            'device_type' => $browser->isMobile() ? 'mobile' : ($browser->isTablet() ? 'tablet' : 'desktop'),
        ];
    }

    private static function table(): Builder
    {
        return DB::connection(config('session.connection'))->table((string) config('session.table', 'sessions'));
    }
}
