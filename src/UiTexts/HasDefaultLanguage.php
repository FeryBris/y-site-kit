<?php

namespace YSiteKit\UiTexts;

use Illuminate\Database\Eloquent\Model;

/**
 * A UI text, image or file created without a language gets the site's
 * default one (UiTexts::defaultLanguage(): the site's Locales, else the
 * languages module's default, else app.locale) - not a hard-coded 'sk'.
 * A site's own `$attributes['language']` still wins.
 */
trait HasDefaultLanguage
{
    public static function bootHasDefaultLanguage(): void
    {
        static::creating(function (Model $model) {
            if (blank($model->getAttribute('language'))) {
                $model->setAttribute('language', UiTexts::defaultLanguage());
            }
        });
    }
}
