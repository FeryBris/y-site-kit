<?php

namespace YSiteKit\Tests\Fixtures;

use Carbon\CarbonImmutable;
use YSiteKit\Calendar\CalendarEvent;
use YSiteKit\Calendar\CalendarFeed;

class TestCalendarFeed implements CalendarFeed
{
    public static int $calls = 0;

    public function title(): string
    {
        return 'Podujatia, kurzy; workshopy';
    }

    public function events(): iterable
    {
        self::$calls++;

        yield new CalendarEvent(
            uid: 'event-1',
            title: 'Workshop: dýchanie, pohyb; ticho',
            start: CarbonImmutable::parse('2027-07-01 18:00', 'Europe/Bratislava'),
            end: CarbonImmutable::parse('2027-07-01 20:30', 'Europe/Bratislava'),
            description: "Prvý riadok\nDruhý riadok s \\ lomkou. ".str_repeat('Dlhý popis s diakritikou ľščťžýáíé. ', 6),
            location: 'Bratislava, Hlavná 1',
            url: 'https://example.test/podujatia/workshop',
            updatedAt: CarbonImmutable::parse('2026-12-20 10:00', 'UTC'),
            status: CalendarEvent::CONFIRMED,
        );
        yield new CalendarEvent(
            uid: 'stay-7@karavan.test',
            title: 'Obsadené',
            start: CarbonImmutable::parse('2027-01-10'),
            end: CarbonImmutable::parse('2027-01-12'),
            allDay: true,
        );
        yield new CalendarEvent(uid: 'day-1', title: 'Jeden deň', start: CarbonImmutable::parse('2027-02-01 15:00'), allDay: true);
        // A winter time, given in UTC.
        yield new CalendarEvent(uid: 'match-3', title: 'Zápas', start: CarbonImmutable::parse('2027-01-15 17:00', 'UTC'));
    }
}
