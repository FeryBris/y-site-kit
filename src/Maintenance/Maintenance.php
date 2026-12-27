<?php

namespace YSiteKit\Maintenance;

use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The maintenance switch for the admin: down with a secret (visitors see
 * the 503 page; whoever has the bypass cookie or link sees the site), up.
 */
final class Maintenance
{
    public static function isOn(): bool
    {
        return app()->maintenanceMode()->active();
    }

    /** The bypass secret while the site is down. */
    public static function secret(): ?string
    {
        if (! self::isOn()) {
            return null;
        }

        $secret = app()->maintenanceMode()->data()['secret'] ?? null;

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /** The link that lets anyone who opens it see the site. */
    public static function bypassUrl(): ?string
    {
        $secret = self::secret();

        return $secret ? url($secret) : null;
    }

    /** @return array{isOn: bool, bypassUrl: string|null} for the admin page */
    public static function state(): array
    {
        return ['isOn' => self::isOn(), 'bypassUrl' => self::bypassUrl()];
    }

    /**
     * Down with a new secret; returns it. Give the admin
     * bypassCookie($secret) so they keep seeing the site.
     *
     * @throws RuntimeException when `artisan down` fails
     */
    public static function down(): string
    {
        $secret = Str::lower(Str::random(24));

        if (Artisan::call('down', ['--secret' => $secret, '--render' => 'errors::503', '--retry' => 60]) !== 0) {
            throw new RuntimeException(trim(Artisan::output()) ?: 'artisan down failed');
        }

        return $secret;
    }

    public static function up(): void
    {
        Artisan::call('up');
    }

    public static function bypassCookie(string $secret): Cookie
    {
        return MaintenanceModeBypassCookie::create($secret);
    }
}
