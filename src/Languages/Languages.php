<?php

namespace YSiteKit\Languages;

/** The site's language model: App\Models\Language when it exists, or `languages.model`. */
final class Languages
{
    /** @return class-string<Language> */
    public static function model(): string
    {
        return config('y-site-kit.languages.model') ?: (class_exists('App\\Models\\Language') ? 'App\\Models\\Language' : Language::class);
    }
}
