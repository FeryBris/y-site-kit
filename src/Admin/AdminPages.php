<?php

namespace YSiteKit\Admin;

use Illuminate\Http\RedirectResponse;

/**
 * How the kit's admin areas (AdminAreas) show their pages: the site renders
 * them as its own - its page list (config/pages.php), layout, props and
 * notifications - so a kit controller only gives the resource ("admin.x"),
 * the page key ("index") and the props, and its notifications go the
 * site's way too (back(), notify(), flashData()). Bound to
 * `y-site-kit.admin_pages`, else App\Http\Inertia\KitAdminPages.
 */
interface AdminPages
{
    /**
     * The resource's page with its props; `urls` are page URLs beside the
     * resource's own routes.
     *
     * @param  array<string, mixed>  $props
     * @param  array<string, string>  $urls
     */
    public function render(string $resource, string $page, array $props = [], array $urls = []): mixed;

    /** Back to the page before, with the resource's success message for the action ("created"). */
    public function back(string $resource, string $action): RedirectResponse;

    /**
     * A notification for the next page ('success', 'info', 'warning',
     * 'error'), the text already in words - for the areas whose messages
     * are the site's texts rather than the resource's (Plánovač, Údržba).
     */
    public function notify(string $type, string $message): void;

    /** Data for the next page only (Inertia's flash data), e.g. a command's output. */
    public function flashData(string $key, mixed $value): void;
}
