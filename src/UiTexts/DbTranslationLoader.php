<?php

namespace YSiteKit\UiTexts;

use Illuminate\Contracts\Translation\Loader;
use Illuminate\Support\Arr;

/**
 * Decorates Laravel's file-based translation loader: lang/{locale}/{group}.php
 * stays the source and the fallback, but a UI text under context
 * "lang.{group}" overrides the matching dot-path key for that locale -
 * editable in the admin with the page texts, no deploy needed. Only the
 * app's own files (no package namespace), and only with the ui-texts module
 * (`ui_texts.translation_overrides`). LangUiTextSeeder seeds the rows.
 */
class DbTranslationLoader implements Loader
{
    public function __construct(private readonly Loader $files) {}

    public function load($locale, $group, $namespace = null)
    {
        $lines = $this->files->load($locale, $group, $namespace);

        if (($namespace !== null && $namespace !== '*') || $group === '*' || ! UiTexts::overridesTranslations()) {
            return $lines;
        }

        foreach ($this->overrides($locale, $group) as $key => $value) {
            if ($value !== null && $value !== '') {
                Arr::set($lines, $key, $value);
            }
        }

        return $lines;
    }

    /** @return array<string, string|null> key => the text */
    private function overrides(string $locale, string $group): array
    {
        $context = "lang.{$group}";

        // The tag a UI text of this context flushes when it's saved or deleted.
        return UiCache::remember(["ui:{$locale}:{$context}"], "lang-overrides:{$locale}:{$group}", 86400, fn () => UiTexts::textModel()::query()
            ->where('context', $context)
            ->where('language', $locale)
            ->pluck('value', 'key')
            ->all());
    }

    public function addNamespace($namespace, $hint)
    {
        $this->files->addNamespace($namespace, $hint);
    }

    public function addJsonPath($path)
    {
        $this->files->addJsonPath($path);
    }

    public function namespaces()
    {
        return $this->files->namespaces();
    }
}
