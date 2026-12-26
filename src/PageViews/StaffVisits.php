<?php

namespace YSiteKit\PageViews;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * The visits left out of the page views: a superadmin's (users.is_superadmin),
 * and any from a device a superadmin has used - the staff_device cookie, for
 * good and on every subdomain, so it stays left out after logging out. The
 * same on every site (owner, 2026-12-27).
 */
final class StaffVisits
{
    public const COOKIE = 'staff_device';

    /** A user without the column (or loaded without it) is a visitor - never an error. */
    public static function isStaffUser(?Authenticatable $user): bool
    {
        try {
            return (bool) $user?->is_superadmin;
        } catch (MissingAttributeException) {
            // Eloquent's strict mode (preventAccessingMissingAttributes).
            return false;
        }
    }

    /** Is this request one of the staff's? A superadmin's marks the device. */
    public static function isStaff(Request $request): bool
    {
        if (self::isStaffUser($request->user())) {
            self::markDevice($request);

            return true;
        }

        return (bool) $request->cookie(self::COOKIE);
    }

    /** Marks the device as the staff's, for every subdomain. */
    public static function markDevice(?Request $request = null): void
    {
        if (! ($request ?? request())->cookie(self::COOKIE)) {
            Cookie::queue(Cookie::forever(self::COOKIE, '1', '/', config('session.domain')));
        }
    }
}
