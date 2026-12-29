<?php

namespace YSiteKit\Search;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Case- and accent-insensitive word matching for the searches ("dieta" finds
 * "dieťa"): every word of the query must appear somewhere in the texts.
 */
final class TextMatch
{
    public const MIN_LENGTH = 2;

    /** A LIKE pattern for the query as typed (its \, % and _ taken literally). */
    public static function like(string $query): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($query)).'%';
    }

    /** @return list<string> the query's words, or none when it's shorter than $minLength */
    public static function terms(string $query, ?int $minLength = null): array
    {
        $normalized = self::normalize($query);

        if ($normalized === '' || mb_strlen($normalized) < ($minLength ?? self::MIN_LENGTH)) {
            return [];
        }

        return array_values(array_filter(explode(' ', $normalized), fn (string $term) => $term !== ''));
    }

    /**
     * @param  list<string>  $terms
     * @param  mixed  ...$texts  strings, or arrays of them (a translation stored as a list)
     */
    public static function matches(array $terms, mixed ...$texts): bool
    {
        if ($terms === []) {
            return false;
        }

        $haystack = self::normalize(implode(' ', Arr::flatten(
            array_map(fn ($text) => is_array($text) ? $text : [(string) $text], $texts)
        )));

        foreach ($terms as $term) {
            if (! str_contains($haystack, $term)) {
                return false;
            }
        }

        return true;
    }

    public static function normalize(?string $text): string
    {
        return Str::of(strip_tags((string) $text))->ascii()->lower()->squish()->toString();
    }
}
