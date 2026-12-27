<?php

namespace YSiteKit\Languages;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * One domain per language (`LOCALE_DOMAINS="sk=https://example.sk,
 * cs=https://example.cz"`, `y-site-kit.languages.domains`): the same app,
 * database and admin behind each; the domain decides the language, the
 * admin lives on the default language's one.
 */
final class LocaleDomains
{
    /** @return array<string, string> language code => root URL, no trailing slash */
    public static function all(): array
    {
        $domains = [];

        foreach (array_filter(array_map('trim', explode(',', (string) config('y-site-kit.languages.domains')))) as $pair) {
            [$code, $root] = array_map('trim', explode('=', $pair, 2)) + [1 => ''];
            if ($code !== '' && $root !== '') {
                $domains[$code] = rtrim($root, '/');
            }
        }

        return $domains;
    }

    public static function enabled(): bool
    {
        return count(self::all()) > 1;
    }

    public static function rootFor(string $code): ?string
    {
        return self::all()[$code] ?? null;
    }

    /** The language whose domain this is ("www." ignored), or null. */
    public static function languageForHost(string $host): ?string
    {
        $host = self::bareHost($host);

        foreach (self::all() as $code => $root) {
            if (self::bareHost((string) parse_url($root, PHP_URL_HOST)) === $host) {
                return $code;
            }
        }

        return null;
    }

    /** The admin's home - the default language's domain. */
    public static function adminRoot(): ?string
    {
        return self::rootFor(Languages::model()::defaultCode());
    }

    /** The same page on the given language's domain (without ?lang=). */
    public static function urlFor(string $code, Request $request): ?string
    {
        $root = self::rootFor($code);
        if (! $root) {
            return null;
        }

        $query = $request->query();
        unset($query['lang']);

        return $root.self::pathFor($code, self::routePath($request)).($query ? '?'.http_build_query($query) : '');
    }

    /** The route's path of a request, also of one to a domain with its own words. */
    public static function routePath(Request $request): string
    {
        $path = '/'.ltrim($request->path(), '/');
        $from = self::languageForHost($request->getHost());

        return LocalizedPaths::appliesTo($from) ? LocalizedPaths::toRoute($path, $from) : $path;
    }

    /** The route's path in that language's words. */
    public static function pathFor(string $code, string $path): string
    {
        $path = '/'.ltrim($path, '/');

        return LocalizedPaths::appliesTo($code) ? LocalizedPaths::toLanguage($path, $code) : $path;
    }

    /**
     * Links built from now on point to this language's domain - e-mails in
     * a recipient's language (also from the queue) link to it. The kit calls
     * it on every locale change.
     */
    public static function useRootFor(string $code): void
    {
        if (self::enabled() && ($root = self::rootFor($code))) {
            URL::forceRootUrl($root);
            URL::forceScheme((string) parse_url($root, PHP_URL_SCHEME) ?: 'https');

            if (config('filesystems.disks.public.url') !== $root) {
                config(['filesystems.disks.public.url' => $root]);
                Storage::forgetDisk('public');
            }
        }
    }

    private static function bareHost(string $host): string
    {
        return (string) preg_replace('/^www\./', '', strtolower($host));
    }
}
