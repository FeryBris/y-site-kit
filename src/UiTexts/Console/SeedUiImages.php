<?php

namespace YSiteKit\UiTexts\Console;

use Illuminate\Console\Command;
use YSiteKit\UiTexts\UiTexts;

/**
 * Creates the UiImage rows (without an image) for every image key the
 * frontend uses, from `ui_texts.images_file` (database/data/ui_images.json,
 * written by the site's extract script). Images have no "create" in the
 * admin, so a row must exist before an editor can pick one. Existing rows
 * keep their image and what the admin set; only the recommended width from
 * the code (default_recommended_width) is refreshed. A "*" in an entry's
 * context or key stands for what is set at runtime: such an entry only
 * gives its width to the rows it matches, and an exact entry wins over it.
 */
class SeedUiImages extends Command
{
    protected $signature = 'ui-images:seed';

    protected $description = 'Create the UI image rows the frontend uses (database/data/ui_images.json)';

    public function handle(): int
    {
        $entries = SeedUiFiles::entries($this, (string) (config('y-site-kit.ui_texts.images_file') ?: database_path('data/ui_images.json')));

        if ($entries === null) {
            return self::FAILURE;
        }

        $model = UiTexts::imageModel();
        $isPattern = fn (array $entry) => str_contains($entry['context'].$entry['key'], '*');
        // Patterns first, so an exact entry wins.
        usort($entries, fn (array $a, array $b) => $isPattern($b) <=> $isPattern($a));

        foreach ($entries as $entry) {
            $width = $entry['recommended_width'] ?? null;

            if ($isPattern($entry)) {
                $like = fn (string $value) => str_replace('*', '%', addcslashes($value, '%_'));
                $model::query()->where('context', 'like', $like($entry['context']))
                    ->where('key', 'like', $like($entry['key']))
                    ->update(['default_recommended_width' => $width]);

                continue;
            }

            $model::query()->firstOrCreate([
                'context' => $entry['context'],
                'key' => $entry['key'],
                'language' => $entry['language'],
            ]);

            // Every language of it - a query, so the audit log doesn't record each deploy.
            $model::query()->where('context', $entry['context'])->where('key', $entry['key'])
                ->update(['default_recommended_width' => $width]);
        }

        $this->info('UI images seeded.');

        return self::SUCCESS;
    }
}
