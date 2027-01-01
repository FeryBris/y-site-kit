<?php

namespace YSiteKit\Calendar;

use Closure;
use Illuminate\Http\Response;

/**
 * A feed behind a secret address (/calendar/{token}.ics) - personal data
 * (e.g. karavan's reservations), so the token is the only key: none set or
 * a wrong one is a 404, the right one an .ics that's never cached and
 * never indexed. The site keeps the token (rotatable) and the route; the
 * feed renders through ICalendar.
 *
 *     return PrivateCalendarFeed::response($settings->calendar_token, $token, 'rezervacie.ics',
 *         fn () => ICalendar::render($title, $events, refreshHours: 1));
 */
final class PrivateCalendarFeed
{
    /** @param  Closure(): string  $ics  the feed, rendered only for the right token */
    public static function response(?string $secret, string $token, string $filename, Closure $ics): Response
    {
        abort_unless(self::allows($secret, $token), 404);

        return response($ics(), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="'.str_replace(['"', "\r", "\n"], '', $filename).'"',
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /** The token given is the secret - compared in constant time; no secret set lets none in. */
    public static function allows(?string $secret, string $token): bool
    {
        return (string) $secret !== '' && hash_equals((string) $secret, $token);
    }
}
