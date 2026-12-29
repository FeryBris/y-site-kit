<?php

namespace YSiteKit\UiTexts\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use YSiteKit\UiTexts\UiTexts;

/**
 * Creates the UiFile rows (without a file) for every file key the frontend
 * uses, from `ui_texts.files_file` (database/data/ui_files.json, written by
 * the site's extract script). Existing rows are never touched.
 */
class SeedUiFiles extends Command
{
    protected $signature = 'ui-files:seed';

    protected $description = 'Create the UI file rows the frontend uses (database/data/ui_files.json)';

    public function handle(): int
    {
        $entries = self::entries($this, (string) (config('y-site-kit.ui_texts.files_file') ?: database_path('data/ui_files.json')));

        if ($entries === null) {
            return self::FAILURE;
        }

        foreach ($entries as $entry) {
            UiTexts::fileModel()::query()->firstOrCreate([
                'context' => $entry['context'],
                'key' => $entry['key'],
                'language' => $entry['language'],
            ]);
        }

        $this->info('UI files seeded.');

        return self::SUCCESS;
    }

    /** @return list<array{context: string, key: string, language: string, recommended_width?: int|null}>|null the file's entries, null (reported) when it's missing or not a list */
    public static function entries(Command $command, string $path): ?array
    {
        if (! File::exists($path)) {
            $command->error("{$path} does not exist - run the extract script (pnpm run extract).");

            return null;
        }

        $entries = json_decode(File::get($path), true);

        if (! is_array($entries)) {
            $command->error("{$path} is not a JSON array.");

            return null;
        }

        return array_values($entries);
    }
}
