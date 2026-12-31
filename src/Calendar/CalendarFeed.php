<?php

namespace YSiteKit\Calendar;

/**
 * One calendar feed (the calendar module): the site's class, named in
 * `y-site-kit.calendar.feeds` (name => class), served at
 * /calendar/{name}.ics (CalendarFeedController). Made by the container, so
 * it may take what it needs in its constructor.
 */
interface CalendarFeed
{
    /** The calendar's name in the subscriber's app (X-WR-CALNAME): "Podujatia", "Zápasy"... */
    public function title(): string;

    /**
     * The events - upcoming and recent ones, as many as a calendar app should keep.
     *
     * @return iterable<CalendarEvent>
     */
    public function events(): iterable;
}
