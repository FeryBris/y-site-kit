<?php

namespace YSiteKit\PageViews;

use Closure;
use hisorange\BrowserDetect\Facade as Browser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Jenssegers\Agent\Agent;
use Throwable;
use YSiteKit\Modules;

use function Illuminate\Support\defer;

/**
 * Records a visit - the site calls it when it renders a page:
 *
 *     PageViewRecorder::record($pageKey);
 *
 * Left out: admin pages, the site check's requests (X-Site-Check) and the
 * staff's visits (StaffVisits; with page_views.keep_staff stored flagged
 * is_team instead). The browser is read with the package the site has
 * (page_views.agent: browser-detect = hisorange/browser-detect, agent =
 * jenssegers/agent). Saved after the response - one insert, nothing for the
 * visitor to wait for, and not a queued job, which costs as much as the row.
 */
final class PageViewRecorder
{
    private static ?Closure $suspicious = null;

    /** @param Closure(array $data, string $pageKey): bool $suspicious an attack probe? */
    public static function suspiciousUsing(?Closure $suspicious): void
    {
        self::$suspicious = $suspicious;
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

        $keepStaff = (bool) config('y-site-kit.page_views.keep_staff');

        if ($isStaff && ! $keepStaff) {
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

        if ($keepStaff) {
            $data['is_team'] = $isStaff;
        }

        $data['is_suspicious'] = self::$suspicious ? (bool) (self::$suspicious)($data, $pageKey) : false;

        $model = config('y-site-kit.page_views.model') ?: PageView::class;

        defer(function () use ($model, $data) {
            try {
                $model::create($data);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** @return array{browser: ?string, browser_version: ?string, platform: ?string, platform_version: ?string, device_type: string, robot: ?string} */
    private static function client(Request $request): array
    {
        if (config('y-site-kit.page_views.agent') === 'agent') {
            $agent = new Agent;
            $agent->setUserAgent($request->userAgent());
            $browser = $agent->browser() ?: null;
            $platform = $agent->platform() ?: null;

            return [
                'browser' => $browser,
                'browser_version' => $browser ? ($agent->version($browser) ?: null) : null,
                'platform' => $platform,
                'platform_version' => $platform ? ($agent->version($platform) ?: null) : null,
                'device_type' => $agent->isTablet() ? 'tablet' : ($agent->isMobile() ? 'mobile' : 'desktop'),
                // robot() is false for a person - stored as '0' it would hide every visit.
                'robot' => $agent->robot() ?: null,
            ];
        }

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
