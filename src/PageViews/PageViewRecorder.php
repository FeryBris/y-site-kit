<?php

namespace YSiteKit\PageViews;

use hisorange\BrowserDetect\Facade as Browser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;
use YSiteKit\Modules;
use YSiteKit\Threats\SuspiciousPattern;

use function Illuminate\Support\defer;

/**
 * Records a visit - the site calls it when it renders a page:
 *
 *     PageViewRecorder::record($pageKey);
 *
 * Left out: admin pages, the site check's requests (X-Site-Check) and the
 * staff's visits (StaffVisits). The browser is read with
 * hisorange/browser-detect. Saved after the response - one insert, nothing
 * for the visitor to wait for, and not a queued job, which costs as much as
 * the row.
 */
final class PageViewRecorder
{
    /** An attack probe? The threats module's patterns, as PageView runs it on every visit it stores. */
    /** A visit without a browser language (robot column). */
    public const NO_LANGUAGE = 'No language';

    /**
     * Pages not counted as visits (`page_views.skip_pages`, default the
     * sign-in, registration and password pages - `auth.*`).
     */
    public static function isSkipped(?string $pageKey): bool
    {
        return $pageKey !== null && Str::is((array) config('y-site-kit.page_views.skip_pages', ['auth.*']), $pageKey);
    }

    public static function isSuspicious(array $view): bool
    {
        return Modules::enabled(Modules::THREATS) && SuspiciousPattern::isProbe($view);
    }

    public static function record(string $pageKey, ?Request $request = null): void
    {
        if (! Modules::enabled(Modules::PAGE_VIEWS) || ! config('y-site-kit.page_views.enabled')) {
            return;
        }

        $request ??= request();

        // Before the admin pages are left out: they mark the staff's device.
        $isStaff = StaffVisits::isStaff($request);

        if (str_starts_with($request->route()?->getName() ?? '', 'admin.') || $request->hasHeader('X-Site-Check')) {
            return;
        }

        if ($isStaff || self::isSkipped($pageKey)) {
            return;
        }

        $data = [
            'user_id' => Auth::id(),
            'session_id' => $request->hasSession() ? $request->session()->getId() : null,
            'page_key' => $pageKey,
            'url' => $request->fullUrl(),
            'method' => $request->method(),
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'referrer' => $request->headers->get('referer'),
            // Cut to the column's length - a browser with many languages sends more.
            'accept_language' => mb_substr((string) $request->header('Accept-Language'), 0, 150) ?: null,
            'attempted_url' => $request->query->get('attemptedUrl'),
            ...self::client($request),
        ];
        // Every browser sends its languages; a script often doesn't.
        if (! $data['robot'] && ! $data['accept_language']) {
            $data['robot'] = self::NO_LANGUAGE;
        }
        // An address that crawled lately is still a crawler.
        if (! $data['robot'] && Crawlers::isKnown($data['ip'])) {
            $data['robot'] = Crawlers::ROBOT;
        }

        $model = config('y-site-kit.page_views.model') ?: PageView::class;

        defer(function () use ($model, $data) {
            try {
                // The country lookup after the response too - the visitor doesn't wait.
                if (VisitCountry::isEnabled()) {
                    $data['country'] = VisitCountry::of($data['ip']);
                }
                // ...then the address without its last part, the visitor kept as a hash (ShortIp).
                $ip = $data['ip'];
                $view = new $model;
                if ($ip !== null && ShortIp::isEnabled($view->getTable(), $view->getConnectionName())) {
                    $data[ShortIp::COLUMN] = ShortIp::visitor($ip);
                    $data['ip'] = ShortIp::shorten($ip);
                }
                Crawlers::check($model::create($data), $ip);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** @return array{browser: ?string, browser_version: ?string, platform: ?string, platform_version: ?string, device_type: string, robot: ?string} */
    private static function client(Request $request): array
    {
        $browser = Browser::parse((string) $request->userAgent());

        return [
            'browser' => $browser->browserFamily(),
            'browser_version' => $browser->browserVersion(),
            'platform' => $browser->platformFamily(),
            'platform_version' => $browser->platformVersion(),
            'device_type' => $browser->isMobile() ? 'mobile' : ($browser->isTablet() ? 'tablet' : 'desktop'),
            'robot' => $browser->isBot() ? 'Bot' : null,
        ];
    }
}
