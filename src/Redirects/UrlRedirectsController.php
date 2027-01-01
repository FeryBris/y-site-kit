<?php

namespace YSiteKit\Redirects;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use YSiteKit\Admin\AdminAreas;

/**
 * Systém > Presmerovania (the redirects admin area, AdminAreas) - old
 * addresses (the previous web) leading to their new page, with how often
 * each is still used. Tried only for an address that would be a 404
 * (Redirects). The texts are the site's (redirects.php, admin.php >
 * redirects).
 */
class UrlRedirectsController
{
    public const RESOURCE = 'admin.redirects';

    public function index(Request $request): mixed
    {
        // Prevádzka's "Presmerovať" (?z=/old/address): the new redirect's form filled in.
        $from = trim((string) $request->query('z', ''));

        $props = [
            'prefill' => $from !== '' ? ['fromPath' => mb_substr($from, 0, 255), 'note' => __('redirects.from_traffic')] : null,
            'items' => fn () => UrlRedirect::query()->orderBy('from_path')->get()
                ->map(fn (UrlRedirect $redirect) => [
                    'id' => $redirect->id,
                    'fromPath' => $redirect->from_path,
                    'toUrl' => $redirect->to_url,
                    'note' => $redirect->note,
                    'hits' => $redirect->hits,
                    'lastHitLabel' => $redirect->last_hit_at?->format('j. n. Y'),
                    'updateUrl' => route('admin.redirects.update', $redirect),
                    'destroyUrl' => route('admin.redirects.destroy', $redirect),
                ]),
        ];

        // The site's missing pages (admin.traffic.index), when it lists them.
        $urls = Route::has('admin.traffic.index') ? ['traffic' => route('admin.traffic.index', ['type' => 'errors'])] : [];

        return AdminAreas::pages()->render(self::RESOURCE, 'index', $props, $urls);
    }

    public function store(UrlRedirectRequest $request): RedirectResponse
    {
        UrlRedirect::create($request->validated());

        return AdminAreas::pages()->back(self::RESOURCE, 'created');
    }

    public function update(UrlRedirectRequest $request, UrlRedirect $urlRedirect): RedirectResponse
    {
        $urlRedirect->update($request->validated());

        return AdminAreas::pages()->back(self::RESOURCE, 'updated');
    }

    public function destroy(UrlRedirect $urlRedirect): RedirectResponse
    {
        $urlRedirect->delete();

        return AdminAreas::pages()->back(self::RESOURCE, 'deleted');
    }
}
