<?php

namespace YSiteKit\UiTexts;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * A page's UI texts, images, files and icons by context, uncached - with
 * every "ui.*" context when $includeGlobals, and the default language's row
 * wherever the language has none of its own. UiResourceService caches them.
 */
final class UiResources
{
    /** @return array<string, array<string, string|null>> [context][key] => text */
    public static function texts(array $contexts, ?string $language = null, bool $includeGlobals = false): array
    {
        return self::grouped(UiTexts::textModel(), $contexts, $language ?? UiTexts::defaultLanguage(), $includeGlobals);
    }

    /** @return array<string, array<string, array|null>> [context][key] => the image's srcset (MediaFile::responsiveImage()) */
    public static function images(array $contexts, ?string $language = null, bool $includeGlobals = false): array
    {
        return self::grouped(
            UiTexts::imageModel(),
            $contexts,
            $language ?? UiTexts::defaultLanguage(),
            $includeGlobals,
            withQuery: fn (Builder $query) => $query->with('mediaFile'),
            // Variants as a srcset - a page image is often a large photo.
            mapper: fn (Collection $group) => $group->mapWithKeys(fn (UiImage $image) => [
                $image->key => $image->mediaFile?->responsiveImage(),
            ]),
        );
    }

    /** @return array<string, array<string, string|null>> [context][key] => the file's address */
    public static function files(array $contexts, ?string $language = null, bool $includeGlobals = false): array
    {
        return self::grouped(
            UiTexts::fileModel(),
            $contexts,
            $language ?? UiTexts::defaultLanguage(),
            $includeGlobals,
            withQuery: fn (Builder $query) => $query->with('mediaFile'),
            mapper: fn (Collection $group) => $group->pluck('mediaFile.fullPath', 'key'),
        );
    }

    /**
     * Admin-chosen icons of the given contexts (plus every "ui.*" one), as
     * [context][key] => the icon (UiTexts::iconPayload()). Same in every language.
     */
    public static function icons(array $contexts): array
    {
        return UiTexts::iconModel()::query()
            ->where(fn (Builder $query) => $query->whereIn('context', $contexts)->orWhere('context', 'like', 'ui.%'))
            ->get()
            ->groupBy('context')
            ->map(fn (Collection $group) => $group
                ->mapWithKeys(fn (UiIcon $icon) => [$icon->key => UiTexts::iconPayload($icon->only('name', 'weight'))])
                ->filter())
            ->filter(fn (Collection $group) => $group->isNotEmpty())
            ->toArray();
    }

    /**
     * Which of these texts are HTML - [context][key] => true. Visitors get
     * no edit-mode meta, so this is how the page knows to render a text as
     * markup rather than show its tags. Includes the default language's
     * rows, which other languages fall back to.
     *
     * @return array<string, array<string, true>>
     */
    public static function htmlKeys(array $contexts, ?string $language = null): array
    {
        $default = UiTexts::defaultLanguage();

        return UiTexts::textModel()::query()
            ->where('type', 'html')
            ->whereIn('language', array_unique([$language ?? $default, $default]))
            ->where(fn (Builder $query) => $query->whereIn('context', $contexts)->orWhere('context', 'like', 'ui.%'))
            ->get(['context', 'key'])
            ->groupBy('context')
            ->map(fn (Collection $rows) => $rows->mapWithKeys(fn (UiText $text) => [$text->key => true]))
            ->toArray();
    }

    /**
     * Rows of $model grouped by context for the given contexts/language,
     * the default language filling any context/key the language lacks.
     *
     * @param  class-string<Model>  $model
     * @param  Closure(Builder): mixed|null  $withQuery  Extra constraints (eager loading).
     * @param  Closure(Collection): Collection|null  $mapper  A group of rows to [key => value] (default: the `value` column).
     */
    public static function grouped(string $model, array $contexts, string $language, bool $includeGlobals = false, ?Closure $withQuery = null, ?Closure $mapper = null): array
    {
        $data = self::query($model, $contexts, $language, $includeGlobals, $withQuery, $mapper);
        $default = UiTexts::defaultLanguage();

        if ($language !== $default) {
            foreach (self::query($model, $contexts, $default, $includeGlobals, $withQuery, $mapper) as $context => $keys) {
                $data[$context] = array_merge($keys, $data[$context] ?? []);
            }
        }

        return $data;
    }

    private static function query(string $model, array $contexts, string $language, bool $includeGlobals, ?Closure $withQuery, ?Closure $mapper): array
    {
        $query = $model::query()
            ->where('language', $language)
            ->where(function (Builder $query) use ($contexts, $includeGlobals) {
                if ($contexts !== []) {
                    $query->whereIn('context', $contexts);
                }

                if ($includeGlobals) {
                    $query->orWhere('context', 'like', 'ui.%');
                }
            });

        if ($withQuery) {
            $withQuery($query);
        }

        $mapper ??= fn (Collection $group) => $group->pluck('value', 'key');

        return $query->get()
            ->groupBy('context')
            ->map($mapper)
            ->toArray();
    }
}
