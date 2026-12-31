<?php

namespace YSiteKit\Calendar;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;

/**
 * One event in a calendar feed. `uid` must stay the same for the event for
 * good (e.g. "event-12"; the site's host is added when it has no "@"), so a
 * calendar app updates it instead of adding a copy.
 *
 * A timed event: start and (optionally) end, in any timezone - written in
 * the feed's (Europe/Bratislava). An all-day one (allDay: true): the dates
 * of start and end count, `end` being the LAST day (inclusive); none = one day.
 */
final class CalendarEvent
{
    public const CONFIRMED = 'CONFIRMED';

    public const TENTATIVE = 'TENTATIVE';

    public const CANCELLED = 'CANCELLED';

    public readonly CarbonImmutable $start;

    public readonly ?CarbonImmutable $end;

    public readonly ?CarbonImmutable $updatedAt;

    public function __construct(
        public readonly string $uid,
        public readonly string $title,
        DateTimeInterface $start,
        ?DateTimeInterface $end = null,
        public readonly bool $allDay = false,
        public readonly ?string $description = null,
        public readonly ?string $location = null,
        public readonly ?string $url = null,
        ?DateTimeInterface $updatedAt = null,
        public readonly ?string $status = null,
    ) {
        $this->start = self::immutable($start);
        $this->end = $end ? self::immutable($end) : null;
        $this->updatedAt = $updatedAt ? self::immutable($updatedAt) : null;
    }

    private static function immutable(DateTimeInterface $at): CarbonImmutable
    {
        return $at instanceof CarbonInterface ? $at->toImmutable() : CarbonImmutable::instance($at);
    }
}
