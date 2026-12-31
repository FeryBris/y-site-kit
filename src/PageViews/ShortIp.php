<?php

namespace YSiteKit\PageViews;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Shorter addresses in the page views (GDPR): a visit keeps its IP without
 * the last part - IPv4 /24 (81.2.69.0), IPv6 /48 (2001:db8:abcd::) - once
 * the country is looked up from the full one. Unique visitors are still
 * counted exactly: the `visitor` column holds a keyed hash of the full
 * address (HMAC with the app key), made before it's shortened, and the
 * counts read it (PageView::visitorKey()).
 *
 * On with `page_views.short_ips` (the default) when the table has the
 * `visitor` column; without it the full address is kept, as before, so
 * the counts never merge different visitors. Old rows: page-views:shorten-ips.
 */
final class ShortIp
{
    public const COLUMN = 'visitor';

    /** Whether new visits are stored short (the switch on and the column there). */
    public static function isEnabled(?string $table = null, ?string $connection = null): bool
    {
        return (bool) config('y-site-kit.page_views.short_ips', true) && self::hasColumn($table, $connection);
    }

    /** The address without its last part; anything that isn't an IP stays as it is. */
    public static function shorten(?string $ip): ?string
    {
        if ($ip === null || ($packed = @inet_pton($ip)) === false) {
            return $ip;
        }

        // An IPv4 address written as IPv6 (::ffff:81.2.69.160) is an IPv4 one.
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $packed = substr($packed, 12);
        }

        $keep = strlen($packed) === 4 ? 3 : 6;

        return (string) inet_ntop(substr($packed, 0, $keep).str_repeat("\0", strlen($packed) - $keep));
    }

    /** Whether the address is already short (its last part zero). */
    public static function isShort(?string $ip): bool
    {
        return $ip === null || self::shorten($ip) === $ip;
    }

    /**
     * The visitor's hash: the same address, the same hash - for good, or per
     * day with `page_views.visitor_salt` = 'day'. 32 hex characters.
     */
    public static function visitor(string $ip, ?CarbonInterface $at = null): string
    {
        $key = 'y-site-kit:page-views:visitor|'.config('app.key');
        if (config('y-site-kit.page_views.visitor_salt') === 'day') {
            $key .= '|'.($at ?? now())->format('Y-m-d');
        }

        return substr(hash_hmac('sha256', $ip, $key), 0, 32);
    }

    /** The table has the visitor column (asked once in 10 minutes). */
    public static function hasColumn(?string $table = null, ?string $connection = null): bool
    {
        $table ??= (new (self::model()))->getTable();
        $connection ??= (new (self::model()))->getConnectionName();

        return Cache::remember(self::cacheKey($table), 600, function () use ($table, $connection) {
            try {
                return Schema::connection($connection)->hasColumn($table, self::COLUMN);
            } catch (Throwable) {
                return false;
            }
        });
    }

    /** After a migration adds the column - it's then seen at once. */
    public static function forgetColumn(string $table = 'page_views'): void
    {
        Cache::forget(self::cacheKey($table));
    }

    /** @return class-string<PageView> */
    public static function model(): string
    {
        return config('y-site-kit.page_views.model') ?: PageView::class;
    }

    private static function cacheKey(string $table): string
    {
        return "y-site-kit:page-views:visitor-column:{$table}";
    }
}
