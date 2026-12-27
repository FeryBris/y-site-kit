<?php

namespace YSiteKit\Languages;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/**
 * Page addresses in the language's own words on its domain (/galerie for
 * /galeria). The routes stay in the default language; the words that
 * differ are the site's `y-site-kit.languages.paths`:
 * ['cs' => ['galeria' => 'galerie', ...]]. Only with LocaleDomains.
 */
final class LocalizedPaths
{
    /** @var list<list<string|null>>|null the web routes' segments, null = a parameter */
    private static ?array $shapes = null;

    /** Whether this language has its own addresses, here and now. */
    public static function appliesTo(?string $language): bool
    {
        return $language !== null && self::words($language) !== [] && LocaleDomains::enabled() && LocaleDomains::rootFor($language);
    }

    /** "/galeria/x?y=1" -> "/galerie/x?y=1" (unchanged when no route has this shape). */
    public static function toLanguage(string $path, string $language): string
    {
        return self::translate($path, $language, toLanguage: true);
    }

    /** "/galerie/x" -> "/galeria/x" - the route's own address. */
    public static function toRoute(string $path, string $language): string
    {
        return self::translate($path, $language, toLanguage: false);
    }

    public static function flush(): void
    {
        self::$shapes = null;
    }

    /** @return array<string, string> */
    private static function words(string $language): array
    {
        return (array) (config('y-site-kit.languages.paths')[$language] ?? []);
    }

    private static function translate(string $path, string $language, bool $toLanguage): string
    {
        $words = self::words($language);
        if (! $words) {
            return $path;
        }

        $suffix = '';
        if (preg_match('/[?#]/', $path, $match, PREG_OFFSET_CAPTURE)) {
            $suffix = substr($path, $match[0][1]);
            $path = substr($path, 0, $match[0][1]);
        }

        $segments = explode('/', trim($path, '/'));

        $best = null;
        $bestStatic = -1;
        foreach (self::shapes() as $shape) {
            if (count($shape) !== count($segments)) {
                continue;
            }

            $static = 0;
            foreach ($shape as $index => $word) {
                if ($word === null) {
                    continue;
                }
                $expected = $toLanguage ? $word : ($words[$word] ?? $word);
                if ($segments[$index] !== $expected) {
                    continue 2;
                }
                $static++;
            }

            if ($static > $bestStatic) {
                [$best, $bestStatic] = [$shape, $static];
            }
        }

        if ($best === null) {
            return $path.$suffix;
        }

        $translated = array_map(
            fn (?string $word, string $segment) => $word === null ? $segment : ($toLanguage ? ($words[$word] ?? $word) : $word),
            $best,
            $segments,
        );

        return '/'.ltrim(implode('/', $translated), '/').$suffix;
    }

    /** @return list<list<string|null>> */
    private static function shapes(): array
    {
        return self::$shapes ??= collect(Route::getRoutes()->getRoutes())
            ->map(fn (RoutingRoute $route) => $route->uri())
            ->reject(fn (string $uri) => str_starts_with($uri, 'admin') || str_starts_with($uri, '_'))
            ->unique()
            ->map(fn (string $uri) => array_map(
                fn (string $segment) => str_starts_with($segment, '{') ? null : $segment,
                explode('/', trim($uri, '/')),
            ))
            ->values()
            ->all();
    }
}
