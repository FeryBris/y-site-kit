<?php

namespace YSiteKit\Admin;

use Illuminate\Http\RedirectResponse;

/**
 * How the kit's admin areas (AdminAreas) show their pages: the site renders
 * them as its own - its page list (config/pages.php), layout, props and
 * notifications - so a kit controller only gives the resource ("admin.x"),
 * the page key ("index") and the props. Bound to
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
}
