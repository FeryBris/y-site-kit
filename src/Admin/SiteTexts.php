<?php

namespace YSiteKit\Admin;

use Illuminate\Support\Facades\Lang;

/**
 * The kit's admin areas speak in the site's texts: a key of the site's
 * lang files (`scheduler.busy`), or the site's own wording of it under
 * `site.` (lang/{locale}/site.php > scheduler.busy) - as the skeleton's
 * App\Support\SiteTexts, so a site rewords a shared text in one place.
 */
final class SiteTexts
{
    /** @param  array<string, mixed>  $replace */
    public static function get(string $key, array $replace = []): string
    {
        return (string) __(Lang::has("site.{$key}") ? "site.{$key}" : $key, $replace);
    }

    /**
     * A shared list (`$shared`, e.g. 'audit.types') with the site's own
     * entries after it (site.php > `$site`).
     *
     * @return array<string, string>
     */
    public static function list(string $shared, string $site): array
    {
        $own = Lang::has("site.{$site}") ? __("site.{$site}") : [];

        return [...(array) __($shared), ...(is_array($own) ? $own : [])];
    }
}
