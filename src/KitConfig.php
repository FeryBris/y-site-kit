<?php

namespace YSiteKit;

use Illuminate\Contracts\Config\Repository;

/**
 * The kit's config with the site's laid over it at every depth, so a site's
 * `ui_texts` (or `media`, `queue`, `page_views`...) setting a few keys keeps
 * the kit's defaults for the others - Laravel's mergeConfigFrom only merges
 * the top level, the site's `ui_texts` array would replace the kit's whole.
 *
 * Keyed arrays merge key by key; anything else the site sets - a value, null,
 * a list (`modules`, `extensions`, `upload_fields`) or an empty array - is
 * taken as it is, so a list is never mixed with the kit's.
 */
final class KitConfig
{
    public const KEY = 'y-site-kit';

    public static function defaults(): array
    {
        return require __DIR__.'/../config/y-site-kit.php';
    }

    /** Lays the site's config (already loaded) over the kit's defaults. */
    public static function apply(Repository $config): void
    {
        $config->set(self::KEY, self::merge(self::defaults(), (array) $config->get(self::KEY, [])));
    }

    /**
     * @param  array<array-key, mixed>  $defaults
     * @param  array<array-key, mixed>  $site
     * @return array<array-key, mixed>
     */
    public static function merge(array $defaults, array $site): array
    {
        foreach ($site as $key => $value) {
            $default = $defaults[$key] ?? null;

            $defaults[$key] = self::isKeyed($value) && self::isKeyed($default)
                ? self::merge($default, $value)
                : $value;
        }

        return $defaults;
    }

    private static function isKeyed(mixed $value): bool
    {
        return is_array($value) && $value !== [] && ! array_is_list($value);
    }
}
