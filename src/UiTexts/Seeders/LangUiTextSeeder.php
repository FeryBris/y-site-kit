<?php

namespace YSiteKit\UiTexts\Seeders;

use Illuminate\Database\Seeder;
use YSiteKit\Modules;
use YSiteKit\UiTexts\UiCache;
use YSiteKit\UiTexts\UiTexts;

/**
 * Makes lang/{locale}/{group}.php (`ui_texts.lang_groups`) editable with the
 * page texts: rows under context "lang.{group}" that DbTranslationLoader
 * lays over the files. The rows start out as the files' texts. The
 * languages: every lang folder with the file while the languages module is
 * on, else app.locale alone. A site's LangUiTextSeeder extends it, so
 * ui-texts:sync runs it.
 *
 * Keys with a literal dot (Laravel's 'files.*.mimes' validation messages)
 * stay file-only - dot paths can't tell them from nesting.
 */
class LangUiTextSeeder extends Seeder
{
    public function run(): void
    {
        $model = UiTexts::textModel();

        foreach ($this->groups() as $group) {
            foreach ($this->languages($group) as $language) {
                foreach ($this->flattenSafe(require lang_path("{$language}/{$group}.php")) as $key => $value) {
                    // A query, not the model: no audit entry and no flush per row.
                    $model::query()->updateOrInsert(
                        ['context' => "lang.{$group}", 'key' => $key, 'language' => $language],
                        ['value' => $value, 'type' => 'text'],
                    );
                }

                UiCache::flush("ui:{$language}:lang.{$group}");
            }
        }
    }

    /** @return list<string> */
    protected function groups(): array
    {
        return array_values((array) config('y-site-kit.ui_texts.lang_groups', ['messages', 'validation-messages']));
    }

    /** @return list<string> the site's languages that have lang/{language}/{group}.php */
    protected function languages(string $group): array
    {
        $languages = Modules::enabled(Modules::LANGUAGES)
            ? array_map('basename', glob(lang_path('*'), GLOB_ONLYDIR) ?: [])
            : [(string) config('app.locale')];

        return array_values(array_filter($languages, fn (string $language) => is_file(lang_path("{$language}/{$group}.php"))));
    }

    /**
     * Like Arr::dot(), but a key containing a literal "." is left out.
     *
     * @return array<string, string>
     */
    private function flattenSafe(array $lines, string $prefix = ''): array
    {
        $result = [];

        foreach ($lines as $key => $value) {
            if (str_contains((string) $key, '.')) {
                continue;
            }

            $path = $prefix === '' ? (string) $key : "{$prefix}.{$key}";

            if (is_array($value)) {
                $result += $this->flattenSafe($value, $path);
            } elseif (is_string($value)) {
                $result[$path] = $value;
            }
        }

        return $result;
    }
}
