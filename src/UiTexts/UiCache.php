<?php

namespace YSiteKit\UiTexts;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Store-agnostic stand-in for Cache::tags(), which only redis/memcached
 * support (production runs the database store). Each tag carries a version
 * token that is folded into the cache key; flushing a tag just rotates its
 * token, so stale entries are never read again and age out via their TTL.
 *
 * The UI tags: "ui:{language}:{context}" for a page's contexts and
 * "ui:{language}:globals" for the ui.* contexts every page loads.
 */
class UiCache
{
    public static function get(array $tags, string $key): mixed
    {
        return Cache::get(static::key($tags, $key));
    }

    public static function remember(array $tags, string $key, int $ttl, Closure $callback): mixed
    {
        return Cache::remember(static::key($tags, $key), $ttl, $callback);
    }

    public static function flush(string $tag): void
    {
        Cache::forever(static::versionKey($tag), Str::random(12));
    }

    /**
     * After a text, image, file or icon of a context changed: the pages of
     * that language, and of every language when it's the default language's
     * (the others fall back to it) or has none (icons).
     */
    public static function flushContext(?string $context, ?string $language): void
    {
        // The columns' database default - a model created without it has a
        // null attribute until it's reloaded.
        $context ??= 'default';
        $default = UiTexts::defaultLanguage();

        $languages = $language === null || $language === $default
            ? array_values(array_unique([...($language === null ? [] : [$language]), ...UiTexts::activeLanguages()]))
            : [$language];

        foreach ($languages as $code) {
            static::flush("ui:{$code}:{$context}");

            // ui.* contexts are loaded on every page.
            if (str_starts_with($context, 'ui.')) {
                static::flush("ui:{$code}:globals");
            }
        }
    }

    protected static function key(array $tags, string $key): string
    {
        sort($tags);

        $versionKeys = array_map(static::versionKey(...), $tags);
        $versions = Cache::many($versionKeys);

        foreach ($versions as $versionKey => $version) {
            if ($version === null) {
                // Unknown (never set or evicted) - mint a fresh token so an
                // eviction can never resurrect entries cached under an old one.
                $versions[$versionKey] = Str::random(12);
                Cache::forever($versionKey, $versions[$versionKey]);
            }
        }

        return $key.':'.md5(implode('|', $versions));
    }

    protected static function versionKey(string $tag): string
    {
        return "tagver:{$tag}";
    }
}
