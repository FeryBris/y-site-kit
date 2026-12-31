<?php

namespace YSiteKit\Calendar;

use Illuminate\Http\Response;
use YSiteKit\Modules;

/**
 * GET /calendar/{feed}.ics - a site routes it (the calendar module):
 * Route::get('/calendar/{feed}.ics', CalendarFeedController::class)->name('calendar.feed').
 */
final class CalendarFeedController
{
    public function __invoke(string $feed): Response
    {
        abort_unless(Modules::enabled(Modules::CALENDAR), 404);
        $ics = CalendarFeeds::ics($feed);
        abort_if($ics === null, 404);

        return response($ics, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="'.$feed.'.ics"',
            'Cache-Control' => 'public, max-age='.max(0, (int) config('y-site-kit.calendar.cache_minutes', 15) * 60),
        ]);
    }
}
