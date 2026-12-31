<?php

namespace YSiteKit\WebVitals;

use hisorange\BrowserDetect\Facade as Browser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Throwable;
use YSiteKit\Modules;

/**
 * Core Web Vitals from real visits (the web-vitals module): the browser
 * measures LCP, CLS and INP (resources/js/web-vitals.js), a sample of the
 * page views sends them to WebVitalsController, and they're counted per
 * page, device and day into histogram buckets (WebVital) - p75 comes from
 * WebVitalsReport. No IP, no user, no address beyond the page's key.
 */
final class WebVitals
{
    /** Counts one page view's values; returns how many were taken. */
    public static function record(string $page, array $metrics, string $device, ?string $date = null): int
    {
        $date ??= now()->toDateString();
        $taken = 0;

        foreach ($metrics as $metric => $value) {
            if (! Metric::isValid((string) $metric, $value)) {
                continue;
            }

            DB::table((new WebVital)->getTable())->upsert(
                ['date' => $date, 'page' => $page, 'device' => $device, 'metric' => $metric, 'bucket' => Metric::bucket($metric, (float) $value), 'hits' => 1],
                ['date', 'page', 'device', 'metric', 'bucket'],
                ['hits' => DB::raw('hits + 1')],
            );
            $taken++;
        }

        return $taken;
    }

    /** A page key the site has: its `web_vitals.pages` list when it gives one, else any key-like text. */
    public static function isPage(string $page): bool
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,149}$/', $page)) {
            return false;
        }

        $pages = config('y-site-kit.web_vitals.pages');
        if (is_string($pages) && is_callable($pages)) {
            try {
                return array_key_exists($page, (array) $pages());
            } catch (Throwable) {
                return false;
            }
        }

        return true;
    }

    public static function device(?string $userAgent): string
    {
        $browser = Browser::parse((string) $userAgent);

        return $browser->isMobile() || $browser->isTablet() ? 'mobile' : 'desktop';
    }

    /**
     * The inline script for the page's <head> or the end of <body> (the
     * y-site-kit::web-vitals partial prints it); '' with the module off.
     */
    public static function script(?string $page = null, ?string $nonce = null): string
    {
        $route = (string) config('y-site-kit.web_vitals.route', 'web-vitals');
        if (! Modules::enabled(Modules::WEB_VITALS) || ! Route::has($route)) {
            return '';
        }

        $page ??= request()->route()?->getName();
        if (! $page) {
            return '';
        }

        $options = json_encode([
            'endpoint' => route($route, [], false),
            'page' => $page,
            'sample' => self::sample(),
        ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $nonce ??= Vite::cspNonce();
        $source = (string) file_get_contents(__DIR__.'/../../resources/js/web-vitals.js');

        return '<script type="module"'.($nonce ? ' nonce="'.e($nonce).'"' : '').">\n{$source}\nreportWebVitals({$options});\n</script>";
    }

    /** The share of page views that send their values (0-1). */
    public static function sample(): float
    {
        return max(0.0, min(1.0, (float) config('y-site-kit.web_vitals.sample', 0.5)));
    }
}
