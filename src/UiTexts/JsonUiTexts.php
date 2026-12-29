<?php

namespace YSiteKit\UiTexts;

use Illuminate\Support\Collection;

/**
 * The UI texts from JSON files instead of seeders: `ui_texts.json_directory`
 * (default database/seeders/data/ui-texts) holds {language}.json, each
 * {context: {key: value}}. A `ui_texts.source` for a site that keeps its
 * texts that way.
 */
class JsonUiTexts implements UiTextSource
{
    public function isSupported(): bool
    {
        return true;
    }

    public static function directory(): string
    {
        return (string) (config('y-site-kit.ui_texts.json_directory') ?: database_path('seeders/data/ui-texts'));
    }

    /** @return list<string> the languages there's a file for */
    public static function languages(): array
    {
        return collect(glob(self::directory().'/*.json') ?: [])
            ->map(fn (string $file) => basename($file, '.json'))
            ->sort()
            ->values()
            ->all();
    }

    public function load(): Collection
    {
        $rows = [];

        foreach (self::languages() as $language) {
            $contexts = json_decode((string) file_get_contents(self::directory()."/{$language}.json"), true, flags: JSON_THROW_ON_ERROR);

            foreach ($contexts as $context => $texts) {
                foreach ($texts as $key => $value) {
                    $rows[] = (object) ['context' => (string) $context, 'key' => (string) $key, 'language' => $language, 'value' => (string) $value];
                }
            }
        }

        return collect($rows);
    }
}
