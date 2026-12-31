<?php

namespace YSiteKit\Calendar;

use Illuminate\Support\Facades\Cache;

/**
 * The site's calendar feeds (`y-site-kit.calendar.feeds`: name => a
 * CalendarFeed class) and their cached .ics. A site calls forget($name)
 * when its events change, if it doesn't want to wait for `cache_minutes`.
 */
final class CalendarFeeds
{
    /** @return array<string, class-string<CalendarFeed>> */
    public static function all(): array
    {
        return array_filter((array) config('y-site-kit.calendar.feeds', []), fn ($class) => is_string($class) && is_subclass_of($class, CalendarFeed::class));
    }

    public static function has(string $name): bool
    {
        return isset(self::all()[$name]);
    }

    /** The feed's .ics, cached; null for a name the site hasn't registered. */
    public static function ics(string $name): ?string
    {
        $class = self::all()[$name] ?? null;
        if ($class === null) {
            return null;
        }

        $render = function () use ($class) {
            $feed = app($class);

            return ICalendar::render($feed->title(), $feed->events());
        };
        $minutes = (int) config('y-site-kit.calendar.cache_minutes', 15);

        return $minutes > 0 ? Cache::remember(self::key($name), now()->addMinutes($minutes), $render) : $render();
    }

    public static function forget(string $name): void
    {
        Cache::forget(self::key($name));
    }

    /** The feed's address - for a "subscribe" link (webcal:// in front opens the calendar app). */
    public static function url(string $name): string
    {
        $route = (string) config('y-site-kit.calendar.route', 'calendar.feed');

        return route($route, ['feed' => $name]);
    }

    private static function key(string $name): string
    {
        return "y-site-kit:calendar:{$name}";
    }
}
