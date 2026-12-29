<?php

namespace YSiteKit\Search;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The quick search's answer (?q=...) as JSON, for a site to route inside its
 * admin group (its middleware lets admins only): Route::get('/search',
 * AdminSearchController::class)->name('search').
 */
final class AdminSearchController
{
    public function __invoke(Request $request, AdminSearch $search): JsonResponse
    {
        $query = $request->query('q');

        return response()->json($search->search(is_string($query) ? $query : '', $request->user()));
    }
}
