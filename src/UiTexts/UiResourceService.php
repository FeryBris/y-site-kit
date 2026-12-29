<?php

namespace YSiteKit\UiTexts;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The cached UI resources (texts, images, files, icons) and the edit-mode
 * metadata every page needs, keyed by the page's content contexts.
 */
class UiResourceService
{
    /**
     * The page's UI content resolved for the given contexts/language,
     * tagged-cached with cache-stampede protection: a lock so only one
     * process rebuilds a cold entry while concurrent requests wait, with a
     * direct rebuild if that wait itself times out.
     *
     * @return array{files: array, images: array, texts: array, icons: array, textHtml: array}
     */
    public function getCached(array $contexts, string $lang): array
    {
        sort($contexts);
        // v2: named fields (the older entries were a list).
        $cacheKey = "ui:{$lang}:v2:".md5(implode(',', $contexts));

        // Tagged with each context, so a change flushes only the pages that show it.
        $tags = array_map(fn ($context) => "ui:{$lang}:{$context}", $contexts);
        $tags[] = "ui:{$lang}:globals"; // ui.* data is on every page

        $cached = UiCache::get($tags, $cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        try {
            return Cache::lock("ui_rebuild:{$cacheKey}", 30)
                ->block(10, fn () => UiCache::remember($tags, $cacheKey, (int) config('y-site-kit.ui_texts.cache_seconds', 86400), fn () => $this->build($contexts, $lang)));
        } catch (LockTimeoutException) {
            return $this->build($contexts, $lang);
        }
    }

    /** @return array{files: array, images: array, texts: array, icons: array, textHtml: array} */
    protected function build(array $contexts, string $lang): array
    {
        return [
            'files' => UiResources::files($contexts, $lang, true),
            'images' => UiResources::images($contexts, $lang, true),
            'texts' => UiResources::texts($contexts, $lang, true),
            'icons' => UiResources::icons($contexts),
            'textHtml' => UiResources::htmlKeys($contexts, $lang),
        ];
    }

    /**
     * Every language's row for each context/key, so the on-page edit dialog
     * can switch the language it edits without a round trip - including
     * languages that have no row yet (translations[code] is simply absent).
     */
    public function getTextMeta(array $contexts, string $lang): array
    {
        sort($contexts);
        $url = UiTexts::route('texts');
        $historyUrl = UiTexts::route('texts_history');

        return UiTexts::textModel()::query()
            ->where(fn (Builder $query) => $query->whereIn('context', $contexts)->orWhere('context', 'like', 'ui.%'))
            ->get()
            ->groupBy('context')
            ->map(fn (Collection $group) => $group->groupBy('key')->map(fn (Collection $items) => [
                'id' => $items->firstWhere('language', $lang)?->id,
                'type' => $items->firstWhere('language', $lang)->type ?? $items->first()->type ?? 'text',
                'url' => $url,
                'historyUrl' => $historyUrl,
                'language' => $lang,
                'translations' => $items->mapWithKeys(fn (UiText $item) => [
                    $item->language => ['value' => $item->value, 'type' => $item->type ?? 'text'],
                ]),
            ]))
            ->toArray();
    }

    /**
     * Images have no "create" in the admin - they're seeded per
     * context/key - so an image with no row for the language falls back to
     * the default language's row, as the page itself shows it.
     */
    public function getImageMeta(array $contexts, string $lang): array
    {
        $url = UiTexts::route('images');
        $historyUrl = UiTexts::route('images_history');

        return $this->withFallback(UiTexts::imageModel(), $contexts, $lang, fn (UiImage $item) => [
            'id' => $item->id,
            'url' => $url,
            'historyUrl' => $historyUrl,
            'language' => $item->language,
            'mediaFile' => UiTexts::mediaPayload($item->mediaFile),
            'recommendedWidth' => $item->recommended_width,
            'recommendedHeight' => $item->recommended_height,
            'defaultRecommendedWidth' => $item->default_recommended_width,
        ]);
    }

    /** Edit-mode data for downloadable files: the row to update and its current file. Same fallback as images. */
    public function getFileMeta(array $contexts, string $lang): array
    {
        $url = UiTexts::route('files');

        return $this->withFallback(UiTexts::fileModel(), $contexts, $lang, fn (UiFile $item) => [
            'id' => $item->id,
            'url' => $url,
            'language' => $item->language,
            'mediaFile' => UiTexts::mediaPayload($item->mediaFile),
        ]);
    }

    /** @param  class-string<UiImage|UiFile>  $model */
    private function withFallback(string $model, array $contexts, string $lang, \Closure $row): array
    {
        sort($contexts);
        $meta = $this->queryMeta($model, $contexts, $lang, $row);
        $default = UiTexts::defaultLanguage();

        if ($lang !== $default) {
            foreach ($this->queryMeta($model, $contexts, $default, $row) as $context => $keys) {
                $meta[$context] = array_merge($keys, $meta[$context] ?? []);
            }
        }

        return $meta;
    }

    private function queryMeta(string $model, array $contexts, string $lang, \Closure $row): array
    {
        return $model::query()
            ->where('language', $lang)
            ->where(fn (Builder $query) => $query->whereIn('context', $contexts)->orWhere('context', 'like', 'ui.%'))
            ->with('mediaFile')
            ->get()
            ->groupBy('context')
            ->map(fn (Collection $group) => $group->mapWithKeys(fn ($item) => [$item->key => $row($item)]))
            ->toArray();
    }
}
