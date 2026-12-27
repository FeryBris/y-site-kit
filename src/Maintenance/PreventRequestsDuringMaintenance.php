<?php

namespace YSiteKit\Maintenance;

use Closure;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance as Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel's maintenance mode (bound in its place with the maintenance
 * module), plus:
 * - /health/status and /run-schedule keep answering;
 * - a bypass link carrying a page: /{secret}/akce/archiv sets the bypass
 *   cookie on this domain and opens /akce/archiv (a cookie of one domain
 *   doesn't reach another; public/index.php lets these past the
 *   pre-rendered maintenance page).
 */
class PreventRequestsDuringMaintenance extends Middleware
{
    protected $except = ['health/status', 'run-schedule'];

    public function handle($request, Closure $next): Response
    {
        $secret = Maintenance::secret();

        if ($secret && str_starts_with($request->path(), $secret.'/')) {
            return $this->bypassTo($request, $secret, substr($request->path(), strlen($secret)));
        }

        return parent::handle($request, $next);
    }

    private function bypassTo(Request $request, string $secret, string $path): Response
    {
        $query = $request->getQueryString();

        return redirect()->away($request->getSchemeAndHttpHost().$path.($query ? "?{$query}" : ''))
            ->withCookie(Maintenance::bypassCookie($secret));
    }
}
