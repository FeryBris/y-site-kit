<?php

namespace YSiteKit\Redirects;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use YSiteKit\Modules;

/**
 * The redirects module: call it from the exception handler's respond() -
 * an address that would be a 404 and has a redirect goes there (301), and
 * the use is counted. A real page always wins.
 */
final class Redirects
{
    public static function respond(Request $request, int $status): ?RedirectResponse
    {
        if (! Modules::enabled(Modules::REDIRECTS) || $status !== 404 || ! $request->isMethod('GET')) {
            return null;
        }

        $redirect = UrlRedirect::lookup($request->path());
        if (! $redirect) {
            return null;
        }

        $redirect->recordHit();

        return redirect($redirect->to_url, 301);
    }
}
