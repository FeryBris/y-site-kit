<?php

namespace YSiteKit\Calendar;

use Carbon\CarbonImmutable;

/**
 * An iCalendar (RFC 5545) feed from CalendarEvents: VCALENDAR with one
 * VEVENT each (UID, DTSTAMP, DTSTART, DTEND, SUMMARY...), CRLF line ends,
 * lines folded at 75 octets (never inside a UTF-8 character), text values
 * escaped. Times are local to `calendar.timezone` (Europe/Bratislava) with
 * its VTIMEZONE (the EU's summer time); another zone gets UTC times ("Z").
 */
final class ICalendar
{
    /** The zones whose VTIMEZONE is written: central Europe's CET / CEST. */
    private const CENTRAL_EUROPE = ['Europe/Bratislava', 'Europe/Prague', 'Europe/Vienna', 'Europe/Budapest', 'Europe/Warsaw', 'Europe/Berlin'];

    /**
     * @param  iterable<CalendarEvent>  $events
     * @param  int|null  $refreshHours  how often calendar apps fetch it again; null: `calendar.refresh_hours`, 0: not written
     */
    public static function render(string $title, iterable $events, ?CarbonImmutable $now = null, ?int $refreshHours = null): string
    {
        $now ??= CarbonImmutable::now();
        $zone = self::timezone();
        $local = in_array($zone, self::CENTRAL_EUROPE, true);

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//y-site-kit//Calendar//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.self::text($title),
        ];
        // How often calendar apps fetch the feed again (RFC 7986, and Outlook's / Google's older name).
        $hours = $refreshHours ?? config('y-site-kit.calendar.refresh_hours');
        if (is_numeric($hours) && (int) $hours > 0) {
            $lines[] = 'REFRESH-INTERVAL;VALUE=DURATION:PT'.(int) $hours.'H';
            $lines[] = 'X-PUBLISHED-TTL:PT'.(int) $hours.'H';
        }
        if ($local) {
            $lines[] = 'X-WR-TIMEZONE:'.$zone;
            array_push($lines, ...self::vtimezone($zone));
        }

        foreach ($events as $event) {
            array_push($lines, ...self::event($event, $now, $local ? $zone : null));
        }
        $lines[] = 'END:VCALENDAR';

        return implode('', array_map(fn (string $line) => self::fold($line)."\r\n", $lines));
    }

    /** @return list<string> */
    private static function event(CalendarEvent $event, CarbonImmutable $now, ?string $zone): array
    {
        $lines = [
            'BEGIN:VEVENT',
            'UID:'.self::text(self::uid($event->uid)),
            'DTSTAMP:'.self::utc($now),
        ];

        if ($event->allDay) {
            $start = $event->start->startOfDay();
            $last = ($event->end ?? $event->start)->startOfDay();
            $lines[] = 'DTSTART;VALUE=DATE:'.$start->format('Ymd');
            // DTEND is exclusive: the day after the last one.
            $lines[] = 'DTEND;VALUE=DATE:'.$last->max($start)->addDay()->format('Ymd');
        } else {
            $lines[] = 'DTSTART'.self::dateTime($event->start, $zone);
            if ($event->end && $event->end->gte($event->start)) {
                $lines[] = 'DTEND'.self::dateTime($event->end, $zone);
            }
        }

        $lines[] = 'SUMMARY:'.self::text($event->title);
        if (filled($event->description)) {
            $lines[] = 'DESCRIPTION:'.self::text($event->description);
        }
        if (filled($event->location)) {
            $lines[] = 'LOCATION:'.self::text($event->location);
        }
        if (filled($event->url)) {
            // A URI value - not text-escaped; a line break would end it.
            $lines[] = 'URL:'.str_replace(["\r", "\n"], '', (string) $event->url);
        }
        if (in_array($event->status, [CalendarEvent::CONFIRMED, CalendarEvent::TENTATIVE, CalendarEvent::CANCELLED], true)) {
            $lines[] = 'STATUS:'.$event->status;
        }
        if ($event->updatedAt) {
            $lines[] = 'LAST-MODIFIED:'.self::utc($event->updatedAt);
        }
        $lines[] = 'END:VEVENT';

        return $lines;
    }

    /** A TEXT value: backslash, semicolon, comma and line breaks escaped. */
    public static function text(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $value);
    }

    /** A content line folded to 75 octets a line, continuation lines starting with a space. */
    public static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }

        $out = [];
        $current = '';
        $limit = 75;
        foreach (mb_str_split($line) as $char) {
            if (strlen($current) + strlen($char) > $limit) {
                $out[] = $current;
                $current = ' ';
                $limit = 75;
            }
            $current .= $char;
        }
        $out[] = $current;

        return implode("\r\n", $out);
    }

    public static function timezone(): string
    {
        return (string) (config('y-site-kit.calendar.timezone') ?: 'Europe/Bratislava');
    }

    private static function uid(string $uid): string
    {
        if (str_contains($uid, '@')) {
            return $uid;
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';

        return "{$uid}@{$host}";
    }

    private static function dateTime(CarbonImmutable $at, ?string $zone): string
    {
        return $zone
            ? ";TZID={$zone}:".$at->setTimezone($zone)->format('Ymd\THis')
            : ':'.self::utc($at);
    }

    private static function utc(CarbonImmutable $at): string
    {
        return $at->utc()->format('Ymd\THis\Z');
    }

    /**
     * Central Europe's zone: CET (+01:00), summer time CEST (+02:00) from the
     * last Sunday of March 02:00 to the last Sunday of October 03:00.
     *
     * @return list<string>
     */
    private static function vtimezone(string $zone): array
    {
        return [
            'BEGIN:VTIMEZONE',
            'TZID:'.$zone,
            'X-LIC-LOCATION:'.$zone,
            'BEGIN:DAYLIGHT',
            'TZOFFSETFROM:+0100',
            'TZOFFSETTO:+0200',
            'TZNAME:CEST',
            'DTSTART:19700329T020000',
            'RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU',
            'END:DAYLIGHT',
            'BEGIN:STANDARD',
            'TZOFFSETFROM:+0200',
            'TZOFFSETTO:+0100',
            'TZNAME:CET',
            'DTSTART:19701025T030000',
            'RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU',
            'END:STANDARD',
            'END:VTIMEZONE',
        ];
    }
}
