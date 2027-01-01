<?php

namespace YSiteKit\Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use YSiteKit\Admin\AdminPages;

/**
 * The site's pages in the tests: the page as JSON (a resource as Inertia
 * sends it), the message as the `status` flash; notify() and flashData() into
 * the session's `notifications` and `flashed` (as Inertia's flash data).
 */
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

    public function notify(string $type, string $message): void
    {
        session()->flash('notifications', [...$this->flashedNow('notifications'), ['type' => $type, 'message' => $message]]);
    }

    public function flashData(string $key, mixed $value): void
    {
        session()->flash('flashed', [...$this->flashedNow('flashed'), $key => $value]);
    }

    /** What this request flashed under the key - not the request before's. */
    private function flashedNow(string $key): array
    {
        return in_array($key, session('_flash.new', []), true) ? session($key, []) : [];
    }
}
