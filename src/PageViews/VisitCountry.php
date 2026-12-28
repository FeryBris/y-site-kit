<?php

namespace YSiteKit\PageViews;

use Illuminate\Support\Facades\Http;
use MaxMind\Db\Reader;
use RuntimeException;
use Throwable;

/**
 * A visit's country from its IP address - looked up on the server in DB-IP's
 * free "IP to Country Lite" file (CC BY 4.0: the page showing the numbers
 * credits "IP Geolocation by DB-IP"). Nothing is sent to anyone; only the
 * two-letter code is kept with the visit (page_views.country). A VPN or
 * iCloud Private Relay shows the exit's country.
 *
 * On when `page_views.country` is true (the site has the column); the file
 * comes from `page-views:geo-update`, monthly. Without the file, or for a
 * private address, null.
 */
final class VisitCountry
{
    public const SOURCE = 'https://download.db-ip.com/free/dbip-country-lite-%s.mmdb.gz';

    private static ?Reader $reader = null;

    /** The file the reader was opened for. */
    private static ?string $openedPath = null;

    public static function isEnabled(): bool
    {
        return (bool) config('y-site-kit.page_views.country', false);
    }

    /** 'SK', 'CZ'... or null. */
    public static function of(?string $ip): ?string
    {
        if (! $ip || ! self::isEnabled() || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }

        try {
            $record = self::reader()?->get($ip);
        } catch (Throwable) {
            return null;
        }
        $code = is_array($record) ? ($record['country']['iso_code'] ?? null) : null;

        return is_string($code) && strlen($code) === 2 ? strtoupper($code) : null;
    }

    /** Downloads this month's file (else last month's) and swaps it in; returns the month. */
    public static function update(): string
    {
        $path = self::path();
        @mkdir(dirname($path), 0775, true);

        foreach ([now(), now()->subMonthNoOverflow()] as $month) {
            $response = Http::timeout(120)->get(sprintf(self::SOURCE, $month->format('Y-m')));
            if (! $response->successful()) {
                continue;
            }

            $data = @gzdecode($response->body());
            if ($data === false || $data === '') {
                throw new RuntimeException('The DB-IP file did not unpack.');
            }

            file_put_contents($path.'.new', $data);
            // Check it reads before it replaces the old one.
            (new Reader($path.'.new'))->close();
            rename($path.'.new', $path);
            self::$reader = null;
            self::$openedPath = null;

            return $month->format('Y-m');
        }

        throw new RuntimeException('No DB-IP file for this or last month.');
    }

    public static function path(): string
    {
        return (string) (config('y-site-kit.page_views.country_file') ?: storage_path('app/geo/dbip-country-lite.mmdb'));
    }

    private static function reader(): ?Reader
    {
        if (self::$openedPath !== self::path()) {
            self::$openedPath = self::path();
            self::$reader = is_file(self::path()) ? new Reader(self::path()) : null;
        }

        return self::$reader;
    }
}
