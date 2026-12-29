<?php

namespace YSiteKit\UiTexts\Seeders;

use Illuminate\Database\Seeder;
use YSiteKit\UiTexts\UiTexts;

/**
 * One context's UI texts with their real values. A site's *UiTextSeeder
 * extends it; ui-texts:sync (on deploy) inserts the ones a database lacks
 * and never changes existing rows, so a text an admin edited stays.
 * Running a seeder directly overwrites its context with these values.
 */
abstract class UiTextSeeder extends Seeder
{
    abstract protected function context(): string;

    /**
     * The texts per language: ['sk' => [key => value], 'cs' => [...]] - or
     * just [key => value], the default language's.
     *
     * @return array<string, string|array<string, string>>
     */
    abstract protected function texts(): array;

    /** @return list<string> the keys that are HTML (the rich text editor, `type` html) */
    protected function htmlKeys(): array
    {
        return [];
    }

    public function run(): void
    {
        $texts = $this->texts();
        $perLanguage = $texts !== [] && is_array(reset($texts)) ? $texts : [UiTexts::defaultLanguage() => $texts];
        $model = UiTexts::textModel();

        foreach ($perLanguage as $language => $values) {
            foreach ($values as $key => $value) {
                $model::query()->updateOrCreate(
                    ['context' => $this->context(), 'key' => (string) $key, 'language' => (string) $language],
                    ['value' => $value, 'type' => in_array($key, $this->htmlKeys(), true) ? 'html' : 'text'],
                );
            }
        }
    }
}
