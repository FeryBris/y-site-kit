<?php

namespace YSiteKit\Sitemap;

use Illuminate\Support\Facades\Storage;

/**
 * Writes a site's sitemaps: one sitemap per kind of page and an index of
 * them, in the public disk's `sitemaps/` folder. The site decides the URLs
 * (its sitemap:generate command); this only writes them.
 *
 * A URL is ['loc' => full URL, 'lastmod' => ?string, 'priority' => ?string,
 * 'image' => ?string (full URL or a path on the site)].
 */
final class Sitemap
{
    /**
     * One set: `sitemap-{name}{$suffix}.xml` for each kind that has URLs (an
     * empty or null one is removed) and `sitemap-index{$suffix}.xml` listing
     * them. Returns the index's URL. $suffix tells sets apart, e.g. one per
     * language domain ("-cs").
     *
     * @param  array<string, list<array<string, mixed>>|null>  $sitemaps
     */
    public static function write(string $baseUrl, array $sitemaps, string $suffix = ''): string
    {
        $baseUrl = rtrim($baseUrl, '/');
        $folder = self::folder();
        $disk = Storage::disk(self::disk());
        $disk->makeDirectory($folder);

        $files = [];
        foreach ($sitemaps as $name => $urls) {
            $file = "sitemap-{$name}{$suffix}.xml";

            if (empty($urls)) {
                $disk->delete("{$folder}/{$file}");

                continue;
            }

            $disk->put("{$folder}/{$file}", self::urlset($urls, $baseUrl));
            $files[] = "{$baseUrl}/{$folder}/{$file}";
        }

        $index = "sitemap-index{$suffix}.xml";
        $disk->put("{$folder}/{$index}", self::index($files));

        return "{$baseUrl}/{$folder}/{$index}";
    }

    /**
     * The files write() makes for a set: `sitemap-{name}{$suffix}.xml` for each
     * kind and the index - for prune().
     *
     * @param  array<string, mixed>  $sitemaps
     * @return list<string>
     */
    public static function files(array $sitemaps, string $suffix = ''): array
    {
        return array_map(fn ($name) => "sitemap-{$name}{$suffix}.xml", [...array_keys($sitemaps), 'index']);
    }

    /**
     * Deletes every `sitemap-*.xml` in the folder that isn't in $keep - a
     * section the site no longer has, a language domain gone - so search
     * engines and the index don't keep finding it. Call it once, after
     * writing all the sets.
     *
     * @param  list<string>  $keep  file names, from files()
     */
    public static function prune(array $keep): void
    {
        $disk = Storage::disk(self::disk());

        foreach ($disk->files(self::folder()) as $path) {
            $file = basename($path);

            if (preg_match('/^sitemap-.+\.xml$/', $file) && ! in_array($file, $keep, true)) {
                $disk->delete($path);
            }
        }
    }

    /** Where a set's index is - for robots.txt and /sitemap.xml. */
    public static function indexUrl(string $baseUrl, string $suffix = ''): string
    {
        return rtrim($baseUrl, '/').'/'.self::folder()."/sitemap-index{$suffix}.xml";
    }

    /** @param  list<array<string, mixed>>  $urls */
    public static function urlset(array $urls, string $baseUrl = ''): string
    {
        $images = collect($urls)->contains(fn (array $url) => ! empty($url['image']));

        $xml = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';
        $xml .= $images ? ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' : '>';

        foreach ($urls as $url) {
            $xml .= '<url><loc>'.self::escape($url['loc']).'</loc>';

            if (! empty($url['lastmod'])) {
                $xml .= '<lastmod>'.self::escape($url['lastmod']).'</lastmod>';
            }

            if (! empty($url['priority'])) {
                $xml .= '<priority>'.self::escape($url['priority']).'</priority>';
            }

            if (! empty($url['image'])) {
                $xml .= '<image:image><image:loc>'.self::escape(self::absolute($url['image'], $baseUrl)).'</image:loc></image:image>';
            }

            $xml .= '</url>';
        }

        return $xml.'</urlset>';
    }

    /** @param  list<string>  $files */
    public static function index(array $files): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        $today = now()->toDateString();

        foreach ($files as $file) {
            $xml .= '<sitemap><loc>'.self::escape($file)."</loc><lastmod>{$today}</lastmod></sitemap>";
        }

        return $xml.'</sitemapindex>';
    }

    private static function absolute(string $url, string $baseUrl): string
    {
        return preg_match('#^https?://#i', $url) ? $url : rtrim($baseUrl, '/').'/'.ltrim($url, '/');
    }

    private static function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function disk(): string
    {
        return (string) config('y-site-kit.sitemap.disk', 'public');
    }

    private static function folder(): string
    {
        return trim((string) config('y-site-kit.sitemap.folder', 'sitemaps'), '/');
    }
}
