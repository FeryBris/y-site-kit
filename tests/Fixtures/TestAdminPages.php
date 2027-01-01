<?php

namespace YSiteKit\Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use YSiteKit\Admin\AdminPages;

/** The site's pages in the tests: the page as JSON (a resource as Inertia sends it), the message as the `status` flash. */
class TestAdminPages implements AdminPages
{
    public function render(string $resource, string $page, array $props = [], array $urls = []): JsonResponse
    {
        return response()->json([
            'page' => "{$resource}.{$page}",
            'props' => array_map(function ($prop) {
                $prop = $prop instanceof Closure ? $prop() : $prop;

                return $prop instanceof Responsable ? $prop->toResponse(request())->getData(true) : $prop;
            }, $props),
            'urls' => $urls,
        ]);
    }

    public function back(string $resource, string $action): RedirectResponse
    {
        return back()->with('status', "{$resource}.{$action}");
    }
}
