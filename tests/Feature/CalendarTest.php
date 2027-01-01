<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;
use YSiteKit\Calendar\CalendarEvent;
use YSiteKit\Calendar\CalendarFeedController;
use YSiteKit\Calendar\CalendarFeeds;
use YSiteKit\Calendar\ICalendar;
use YSiteKit\Calendar\PrivateCalendarFeed;
use YSiteKit\Tests\Fixtures\TestCalendarFeed;

beforeEach(function () {
    config([
        'app.url' => 'https://site.test',
        'y-site-kit.modules' => ['calendar'],
        'y-site-kit.calendar.feeds' => ['events' => TestCalendarFeed::class],
    ]);
    TestCalendarFeed::$calls = 0;
    Route::get('/calendar/{feed}.ics', CalendarFeedController::class)->name('calendar.feed');
});

/**
 * The RFC 5545 basics a calendar app relies on; returns the unfolded
 * content lines.
 *
 * @return list<string>
 */
function assertValidIcs(string $ics): array
{
    expect($ics)->toEndWith("\r\n")
        // Every line ends with CRLF, none with a bare LF or CR.
        ->and(preg_match('/(?<!\r)\n|\r(?!\n)/', $ics))->toBe(0);

    $physical = explode("\r\n", substr($ics, 0, -2));
    foreach ($physical as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(75)
            ->and(mb_check_encoding($line, 'UTF-8'))->toBeTrue();
    }

    // Unfolding: a line starting with a space continues the one before.
    $lines = [];
    foreach ($physical as $line) {
        if (str_starts_with($line, ' ')) {
            $lines[count($lines) - 1] .= substr($line, 1);
        } else {
            $lines[] = $line;
        }
    }

    $stack = [];
    $components = [];
    $tzids = [];
    foreach ($lines as $line) {
        // name *(";" param) ":" value
        expect($line)->toMatch('/^[A-Z][A-Z0-9-]*(;[A-Z0-9-]+=("[^"]*"|[^";:,]*))*:/');
        [$head, $value] = explode(':', $line, 2);
        $name = explode(';', $head)[0];

        if ($name === 'BEGIN') {
            $stack[] = ['name' => $value, 'props' => []];

            continue;
        }
        if ($name === 'END') {
            $component = array_pop($stack);
            expect($component['name'])->toBe($value);
            $components[] = $component;

            continue;
        }
        expect($stack)->not->toBeEmpty();
        $stack[count($stack) - 1]['props'][] = [$name, $head, $value];
    }
    expect($stack)->toBe([])
        ->and($lines[0])->toBe('BEGIN:VCALENDAR')
        ->and(end($lines))->toBe('END:VCALENDAR');

    $calendar = collect($components)->firstWhere('name', 'VCALENDAR');
    $names = fn (array $component) => array_column($component['props'], 0);
    expect($names($calendar))->toContain('VERSION', 'PRODID')
        ->and(collect($calendar['props'])->firstWhere(0, 'VERSION')[2])->toBe('2.0');

    foreach (collect($components)->where('name', 'VTIMEZONE') as $zone) {
        $tzids[] = collect($zone['props'])->firstWhere(0, 'TZID')[2];
    }

    $uids = [];
    foreach (collect($components)->where('name', 'VEVENT') as $event) {
        $props = $names($event);
        // Required once each; DTSTART too (no METHOD-less calendar without it).
        foreach (['UID', 'DTSTAMP', 'DTSTART'] as $required) {
            expect(array_count_values($props)[$required] ?? 0)->toBe(1);
        }
        expect(in_array('DTEND', $props) && in_array('DURATION', $props))->toBeFalse();

        foreach ($event['props'] as [$name, $head, $value]) {
            if ($name === 'UID') {
                $uids[] = $value;
            }
            if ($name === 'DTSTAMP' || $name === 'LAST-MODIFIED') {
                expect($value)->toMatch('/^\d{8}T\d{6}Z$/');
            }
            if ($name === 'DTSTART' || $name === 'DTEND') {
                if (str_contains($head, 'VALUE=DATE')) {
                    expect($value)->toMatch('/^\d{8}$/');
                } elseif (preg_match('/TZID=([^;:]+)/', $head, $m)) {
                    expect($tzids)->toContain($m[1])
                        ->and($value)->toMatch('/^\d{8}T\d{6}$/');
                } else {
                    expect($value)->toMatch('/^\d{8}T\d{6}Z$/');
                }
            }
            if (in_array($name, ['SUMMARY', 'DESCRIPTION', 'LOCATION'], true)) {
                // Escaped TEXT: no bare comma / semicolon, a backslash only before \ ; , n N.
                expect(preg_match('/(?<!\\\\)[,;]/', str_replace('\\\\', '', $value)))->toBe(0)
                    ->and(preg_match('/\\\\(?![\\\\;,nN])/', str_replace('\\\\', '', $value)))->toBe(0);
            }
        }
    }
    expect($uids)->toBe(array_unique($uids));

    return $lines;
}

it('serves a registered feed as a valid iCalendar', function () {
    $response = $this->get('/calendar/events.ics');

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/calendar; charset=utf-8');
    $lines = assertValidIcs($response->getContent());

    expect($lines)->toContain(
        'X-WR-CALNAME:Podujatia\, kurzy\; workshopy',
        'X-WR-TIMEZONE:Europe/Bratislava',
        'TZID:Europe/Bratislava',
        'UID:event-1@site.test',
        'UID:stay-7@karavan.test',
        // Summer time, local.
        'DTSTART;TZID=Europe/Bratislava:20270701T180000',
        'DTEND;TZID=Europe/Bratislava:20270701T203000',
        'SUMMARY:Workshop: dýchanie\, pohyb\; ticho',
        'LOCATION:Bratislava\, Hlavná 1',
        'URL:https://example.test/podujatia/workshop',
        'STATUS:CONFIRMED',
        'LAST-MODIFIED:20261220T100000Z',
        // All-day: the end is the day after the last one.
        'DTSTART;VALUE=DATE:20270110',
        'DTEND;VALUE=DATE:20270113',
        'DTSTART;VALUE=DATE:20270201',
        'DTEND;VALUE=DATE:20270202',
        // 17:00 UTC in winter is 18:00 in Bratislava.
        'DTSTART;TZID=Europe/Bratislava:20270115T180000',
    );
    $description = collect($lines)->first(fn ($line) => str_starts_with($line, 'DESCRIPTION:'));
    expect($description)->toStartWith('DESCRIPTION:Prvý riadok\nDruhý riadok s \\\\ lomkou. Dlhý popis')
        // It was long enough to be folded.
        ->and(strlen($description))->toBeGreaterThan(75);
});

it('folds at 75 octets without splitting a character', function () {
    $line = 'SUMMARY:'.str_repeat('ž', 100);
    $folded = ICalendar::fold($line);

    foreach (explode("\r\n", $folded) as $i => $part) {
        expect(strlen($part))->toBeLessThanOrEqual(75)
            ->and(mb_check_encoding($part, 'UTF-8'))->toBeTrue();
        if ($i > 0) {
            expect($part)->toStartWith(' ');
        }
    }
    expect(str_replace("\r\n ", '', $folded))->toBe($line);
});

it('writes UTC times for a zone it has no VTIMEZONE for', function () {
    config(['y-site-kit.calendar.timezone' => 'America/New_York']);
    $ics = ICalendar::render('X', [new CalendarEvent('a', 'A', CarbonImmutable::parse('2027-07-01 18:00', 'Europe/Bratislava'))], CarbonImmutable::parse('2026-12-31 12:00', 'UTC'));

    $lines = assertValidIcs($ics);
    expect($lines)->toContain('DTSTART:20270701T160000Z', 'DTSTAMP:20261231T120000Z')
        ->and($ics)->not->toContain('VTIMEZONE');
});

it('caches a feed and forgets it on request', function () {
    $this->get('/calendar/events.ics')->assertOk();
    $this->get('/calendar/events.ics')->assertOk();
    expect(TestCalendarFeed::$calls)->toBe(1);

    CalendarFeeds::forget('events');
    $this->get('/calendar/events.ics')->assertOk();
    expect(TestCalendarFeed::$calls)->toBe(2)
        ->and(CalendarFeeds::url('events'))->toEndWith('/calendar/events.ics');
});

it('is a 404 for an unknown feed, a class that is no feed, or with the module off', function () {
    config(['y-site-kit.calendar.feeds' => ['events' => TestCalendarFeed::class, 'bad' => stdClass::class]]);
    $this->get('/calendar/nothing.ics')->assertNotFound();
    $this->get('/calendar/bad.ics')->assertNotFound();

    config(['y-site-kit.modules' => []]);
    $this->get('/calendar/events.ics')->assertNotFound();
});

it('tells calendar apps how often to fetch the feed again, or nothing when unset', function () {
    $event = [new CalendarEvent('a', 'A', CarbonImmutable::parse('2027-07-01 18:00', 'Europe/Bratislava'))];

    expect(ICalendar::render('X', $event))
        ->toContain("REFRESH-INTERVAL;VALUE=DURATION:PT6H\r\n")
        ->toContain("X-PUBLISHED-TTL:PT6H\r\n");

    config(['y-site-kit.calendar.refresh_hours' => null]);
    expect(ICalendar::render('X', $event))->not->toContain('REFRESH-INTERVAL')->not->toContain('X-PUBLISHED-TTL');
});

it('fetches a feed again as often as that feed asks, or never says so', function () {
    $event = [new CalendarEvent('a', 'A', CarbonImmutable::parse('2027-07-01 18:00', 'Europe/Bratislava'))];

    expect(ICalendar::render('X', $event, refreshHours: 1))
        ->toContain("REFRESH-INTERVAL;VALUE=DURATION:PT1H\r\n")
        ->toContain("X-PUBLISHED-TTL:PT1H\r\n")
        ->not->toContain('PT6H');

    expect(ICalendar::render('X', $event, refreshHours: 0))->not->toContain('REFRESH-INTERVAL')->not->toContain('X-PUBLISHED-TTL');
});

it('serves a private feed only for its secret token, never cached or indexed', function () {
    $rendered = 0;
    $ics = function () use (&$rendered) {
        $rendered++;

        return ICalendar::render('Rezervácie', [new CalendarEvent('reservation-1', 'Prenájom', CarbonImmutable::parse('2027-07-01'), allDay: true)], refreshHours: 1);
    };
    Route::get('/private/{token}.ics', fn (string $token) => PrivateCalendarFeed::response('s3cret-token', $token, 'rezervacie.ics', $ics));
    Route::get('/unset/{token}.ics', fn (string $token) => PrivateCalendarFeed::response(null, $token, 'rezervacie.ics', $ics));

    $response = $this->get('/private/s3cret-token.ics')->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('text/calendar; charset=utf-8')
        ->and($response->headers->get('Content-Disposition'))->toBe('inline; filename="rezervacie.ics"')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
    assertValidIcs($response->getContent());

    $this->get('/private/wrong.ics')->assertNotFound();
    $this->get('/unset/s3cret-token.ics')->assertNotFound();
    expect($rendered)->toBe(1)
        ->and(PrivateCalendarFeed::allows('', ''))->toBeFalse()
        ->and(PrivateCalendarFeed::allows('abc', 'abc'))->toBeTrue();
});
