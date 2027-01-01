<?php

namespace YSiteKit\Features;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;
use YSiteKit\Audit\AuditLog;
use YSiteKit\Modules;

/**
 * The site's features as they are right now - the one place to ask.
 *
 * A feature is config `features.{key}` (the site's config/features.php, in
 * git). The keys listed in `y-site-kit.feature_switches.optional` the
 * superadmin may also turn on or off on the site (the feature-switches
 * module, Systém): the choice is a row in feature_switches, the config value
 * the default while there's none. Read through on() - PHP, the routes
 * (the `feature:` middleware), the Inertia props and so the frontend - and
 * a module tied to a feature (`y-site-kit.module_features`) follows it too
 * (Modules::enabled()). A change applies at the next request: the rows are
 * cached for good and the cache is cleared on every change.
 */
final class Features
{
    public const CACHE_KEY = 'y-site-kit:feature-switches';

    /** Whether the feature is on: the superadmin's switch, else the site's config. */
    public static function on(string $key): bool
    {
        if (self::isOptional($key)) {
            $stored = self::stored();
            if (array_key_exists($key, $stored)) {
                return $stored[$key];
            }
        }

        return self::default($key);
    }

    /** The site's config/features.php value (the default of a switch). */
    public static function default(string $key): bool
    {
        return (bool) config("features.{$key}");
    }

    /** @return list<string> the features the superadmin may switch, in the config's order */
    public static function optional(): array
    {
        if (! in_array(Modules::FEATURE_SWITCHES, (array) config('y-site-kit.modules', []), true)) {
            return [];
        }

        return array_values(array_filter((array) config('y-site-kit.feature_switches.optional', []), 'is_string'));
    }

    public static function isOptional(string $key): bool
    {
        return in_array($key, self::optional(), true);
    }

    /**
     * Each switchable feature: on now, its default, and whether the
     * superadmin changed it.
     *
     * @return list<array{key: string, isOn: bool, default: bool, isChanged: bool}>
     */
    public static function switches(): array
    {
        $stored = self::stored();

        return array_map(fn (string $key) => [
            'key' => $key,
            'isOn' => self::on($key),
            'default' => self::default($key),
            'isChanged' => array_key_exists($key, $stored) && $stored[$key] !== self::default($key),
        ], self::optional());
    }

    /**
     * The superadmin's switch. Back to the default removes the row, so a later
     * change of config/features.php applies again. Recorded in the audit log
     * (FeatureSwitch, `enabled` old / new) under $label.
     */
    public static function set(string $key, bool $on, ?string $label = null): void
    {
        if (! self::isOptional($key)) {
            throw new InvalidArgumentException("The feature [{$key}] can't be switched on the site.");
        }

        $before = self::on($key);
        $switch = FeatureSwitch::query()->firstOrNew(['key' => $key]);

        if ($on === self::default($key)) {
            if ($switch->exists) {
                $switch->delete();
            }
        } else {
            $switch->enabled = $on;
            $switch->save();
        }

        self::forget();

        if ($before !== $on) {
            self::audit($switch, $label ?? $key, $before, $on);
        }
    }

    /** Reads the switches again (after a change, in tests). */
    public static function forget(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            // No cache store to clear (a broken Redis): the rows are read again anyway.
        }

        app(FeatureStore::class)->rows = null;
    }

    /** @return array<string, bool> key => the superadmin's choice */
    public static function stored(): array
    {
        $store = app(FeatureStore::class);

        // A query while loading (a listener asking a module) sees no switches yet.
        if ($store->loading) {
            return [];
        }

        if ($store->rows === null) {
            $store->loading = true;
            try {
                $store->rows = self::load();
            } finally {
                $store->loading = false;
            }
        }

        return $store->rows;
    }

    /** @return array<string, bool> nothing without the module, the table (not migrated yet) or a database */
    private static function load(): array
    {
        if (self::optional() === []) {
            return [];
        }

        try {
            return Cache::rememberForever(self::CACHE_KEY, fn () => FeatureSwitch::query()->pluck('enabled', 'key')
                ->map(fn ($enabled) => (bool) $enabled)
                ->all());
        } catch (Throwable) {
            return [];
        }
    }

    private static function audit(Model $switch, string $label, bool $before, bool $on): void
    {
        AuditLog::record('updated', $switch, $label, ['enabled' => ['old' => $before, 'new' => $on]]);
    }
}
