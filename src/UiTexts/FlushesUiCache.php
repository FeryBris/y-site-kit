<?php

namespace YSiteKit\UiTexts;

use Illuminate\Database\Eloquent\Model;

/** A UI text, image, file or icon: saving or deleting it refreshes the cached pages of its context. */
trait FlushesUiCache
{
    public static function bootFlushesUiCache(): void
    {
        $flush = fn (Model $model) => UiCache::flushContext($model->getAttribute('context'), $model->uiCacheLanguage());

        static::saved($flush);
        static::deleted($flush);
    }

    /** The language whose pages show it; null = every language. */
    public function uiCacheLanguage(): ?string
    {
        return $this->getAttribute('language') ?? UiTexts::defaultLanguage();
    }
}
