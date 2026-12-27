<?php

namespace YSiteKit\Languages;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * The request's language (web middleware). With one domain per language
 * the domain decides, and ?lang= for another goes to that one's domain.
 * Else: ?lang= (each language's own indexable address), the visitor's
 * choice (the cookie), the browser's (Accept-Language; `browser_aliases`
 * map a close one - sk to a cs site), the default. Kept in the cookie and
 * on the signed-in user (`users.locale`, for e-mails sent later). It never
 * fails a request.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        if (LocaleDomains::enabled() && ($hostCode = LocaleDomains::languageForHost($request->getHost()))) {
            $queryCode = $request->query('lang');
            if (is_string($queryCode) && $queryCode !== $hostCode && ($target = LocaleDomains::urlFor($queryCode, $request))) {
                return redirect()->away($target, 301);
            }

            $this->apply($request, $hostCode);

            return $next($request);
        }

        try {
            $model = Languages::model();
            $active = $model::activeCodes();
            $cookieName = (string) config('y-site-kit.languages.cookie', 'active_language');
            $cookieCode = $request->cookie($cookieName);
            $queryCode = $request->query('lang');

            $locale = match (true) {
                is_string($queryCode) && in_array($queryCode, $active, true) => $queryCode,
                is_string($cookieCode) && in_array($cookieCode, $active, true) => $cookieCode,
                default => $this->fromBrowser($request, $active),
            } ?? $model::defaultCode();

            $this->apply($request, $locale);

            if ($cookieCode !== $locale) {
                Cookie::queue($cookieName, $locale, 60 * 24 * 365);
            }
        } catch (\Throwable) {
            App::setLocale((string) config('app.fallback_locale'));
        }

        return $next($request);
    }

    /** @param  list<string>  $active */
    private function fromBrowser(Request $request, array $active): ?string
    {
        $header = $request->header('Accept-Language');
        $code = $header ? strtolower(substr($header, 0, 2)) : null;
        $code = config('y-site-kit.languages.browser_aliases')[$code] ?? $code;

        return $code && in_array($code, $active, true) ? $code : null;
    }

    private function apply(Request $request, string $locale): void
    {
        App::setLocale($locale);
        Carbon::setLocale(Language::carbonLocale($locale));

        $user = $request->user();
        if ($user && array_key_exists('locale', $user->getAttributes()) && $user->locale !== $locale) {
            $user->forceFill(['locale' => $locale])->saveQuietly();
        }
    }
}
