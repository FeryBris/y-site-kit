<?php

namespace YSiteKit;

use Illuminate\Support\Facades\Route;
use Laravel\Reverb\ReverbServiceProvider;
use YSiteKit\Features\Features;
use YSiteKit\Frontend\FrontendSources;

/**
 * The shared features this project has, as the acronyms the hub knows
 * (fery/hub config/hub.php > features) - in /health/status, so the hub's
 * Projects & rules table stays true. Worked out from the routes and a few
 * files only: no scan of the code. A feature the site has switched off in
 * its config/features.php (the same list its Systém page shows) is left out.
 */
final class SiteFeatures
{
    /** Acronym => a route name or middleware matching it. */
    private const BY_ROUTE = [
        'ART' => '/^admin\.articles\./',
        'EVT' => '/^admin\.events\./',
        'REG' => '/registrations|events\.participants|events\.registered|reservations/',
        'GAL' => '/galler/',
        'MED' => '/media-files|content\.media/',
        'UIT' => '/content\.texts|ui\.strings/',
        'DOC' => '/^admin\.documentation\./',
        'ROL' => '/^admin\.roles\.|users\.roles|^role:/',
        '2FA' => '/two-factor/',
        'IMP' => '/impersonat/',
        'PV' => '/page-views|traffic/',
        'AUD' => '/audit-log/',
        'ERR' => '/^admin\.errors\.|system\.errors/',
        'SCH' => '/scheduler/',
        'BAK' => '/backup/',
        'SCK' => '/site-check/',
        'TPL' => '/test-plan/',
        'THR' => '/threat/',
        'WPW' => '/weak-passwords/',
        'MNT' => '/environment\.down|system\.maintenance/',
        'HLT' => '/^health\.status$/',
        'ML' => '/languages|language\.switch/',
        'RED' => '/^admin\.redirects\./',
        'SRC' => '/^admin\.search/',
        'GDPR' => '/data-erasure/',
        'MLOG' => '/sent-emails/',
        'RSS' => '/feed/',
        'CON' => '/^web\.contact\./',
        'PUSH' => '/^web\.push\./',
    ];

    /** Acronym => its switch in the site's config/features.php. */
    private const BY_SWITCH = [
        '2FA' => 'two_factor',
        'CTE' => 'edit_mode',
        'DOC' => 'help_pages',
        'ERR' => 'error_monitoring',
        'PV' => 'page_views',
    ];

    /** @return list<string> sorted */
    public static function list(): array
    {
        $names = [];
        foreach (Route::getRoutes() as $route) {
            $names[] = (string) $route->getName();
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware)) {
                    $names[] = $middleware;
                }
            }
        }
        $names = array_values(array_unique(array_filter($names)));

        $features = [];
        foreach (self::BY_ROUTE as $key => $pattern) {
            if (preg_grep($pattern, $names)) {
                $features[] = $key;
            }
        }

        $package = (string) @file_get_contents(base_path('package.json'));
        $files = [
            // The site's own folder or the y-ui-kit package's (unless the site excludes it).
            'CTE' => FrontendSources::has('resources/scripts/components/features/UiEditable'),
            'BLK' => class_exists('App\\Support\\ContentBlocks'),
            'QUI' => str_contains($package, '"quill"'),
            'SEO' => file_exists(app_path('Console/Commands/GenerateSitemapCommand.php')),
            'PWA' => file_exists(public_path('manifest.json')),
            'RT' => class_exists(ReverbServiceProvider::class),
        ];
        foreach ($files as $key => $has) {
            if ($has) {
                $features[] = $key;
            }
        }

        // Switched off (config/features.php, or the superadmin's switch): the code is there, the feature isn't on.
        $switches = (array) config('features', []);
        $features = array_values(array_filter(
            $features,
            fn (string $key) => ! isset(self::BY_SWITCH[$key]) || ! array_key_exists(self::BY_SWITCH[$key], $switches) || Features::on(self::BY_SWITCH[$key]),
        ));

        sort($features);

        return $features;
    }
}
