<?php

namespace YSiteKit\PageViews;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;

/**
 * The visits of the people running the site, left out of the page views:
 * a staff user's (the site says who - staffUsing() in its AppServiceProvider),
 * and any from a device a staff user has used - the staff_device cookie, for
 * good and on every subdomain, so it stays left out after logging out.
 *
 * Optional (page_views.network): also for a day any visit from a network a
 * staff user was on - the site tried signed out, a phone on the same Wi-Fi.
 * Only a day: home addresses change hands, a mobile operator's is shared.
 */
final class StaffVisits
{
    public const COOKIE = 'staff_device';

    private static ?Closure $isStaff = null;

    /** @param Closure(Authenticatable): bool $isStaff */
    public static function staffUsing(?Closure $isStaff): void
    {
        self::$isStaff = $isStaff;
    }

    public static function isStaffUser(?Authenticatable $user): bool
    {
        return $user !== null && self::$isStaff !== null && (bool) (self::$isStaff)($user);
    }

    /** Is this request one of the staff's? A staff user's marks the device (and the network). */
    public static function isStaff(Request $request): bool
    {
        $network = config('y-site-kit.page_views.network') ? self::network($request) : null;

        if (self::isStaffUser($request->user())) {
            self::markDevice($request);

            if ($network !== null) {
                Cache::put(self::cacheKey($network), true, now()->addDay());
            }

            return true;
        }

        return (bool) $request->cookie(self::COOKIE)
            || ($network !== null && Cache::has(self::cacheKey($network)));
    }

    /** Marks the device as the staff's, for every subdomain. */
    public static function markDevice(?Request $request = null): void
    {
        if (! ($request ?? request())->cookie(self::COOKIE)) {
            Cookie::queue(Cookie::forever(self::COOKIE, '1', '/', config('session.domain')));
        }
    }

    /**
     * An IPv4 address; of an IPv6 one the first half, which a household's
     * devices share. Null for a private or this server's own address: that's
     * a proxy in front of the site, the same for every visitor - one staff
     * user would hide them all.
     */
    public static function network(Request $request): ?string
    {
        $ip = $request->ip();
        $isVisitors = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE)
            && ! str_starts_with($ip, '127.') && $ip !== '::1'
            && $ip !== $request->server('SERVER_ADDR');
        $binary = $isVisitors ? inet_pton($ip) : false;

        return match (true) {
            $binary === false => null,
            strlen($binary) === 16 => bin2hex(substr($binary, 0, 8)),
            default => $ip,
        };
    }

    private static function cacheKey(string $network): string
    {
        return 'team-network:'.$network;
    }
}
