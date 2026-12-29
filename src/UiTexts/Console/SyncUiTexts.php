<?php

namespace YSiteKit\UiTexts\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use YSiteKit\UiTexts\UiTexts;

/**
 * Inserts the UI texts the code ships with (`ui_texts.source`: the seeders
 * by default) that this database doesn't have yet - existing rows, edited in
 * the admin or not, are never changed. Runs on deploy, so a new text only
 * needs its seeder entry, no insert-only migration.
 *
 * One exception: placeholders nobody wrote, which visitors would see -
 * "context | key" or just the key. They get the seeded value, or are
 * deleted when nothing defines that text.
 */
class SyncUiTexts extends Command
{
    protected $signature = 'ui-texts:sync {--dry-run : Only list what would change}';

    protected $description = 'Insert UI texts the seeders define and the database lacks';

    public function handle(): int
    {
        $source = UiTexts::source();

        if (! $source->isSupported()) {
            $this->warn('ui-texts:sync skipped - needs the pdo_sqlite PHP extension.');

            return self::SUCCESS;
        }

        $model = UiTexts::textModel();
        $id = fn ($row) => "{$row->context}\0{$row->key}\0{$row->language}";
        $isPlaceholder = fn ($row, ?string $value) => in_array(trim((string) $value), ["{$row->context} | {$row->key}", $row->key], true);

        $existing = $model::query()->get(['id', 'context', 'key', 'language', 'value'])->keyBy($id);
        $seeded = $source->load();
        $seededIds = $seeded->mapWithKeys(fn ($row) => [$id($row) => true]);

        $missing = $seeded->reject(fn ($row) => $existing->has($id($row)))->values();
        $placeholders = $seeded->filter(fn ($row) => $existing->has($id($row))
            && $isPlaceholder($row, $existing->get($id($row))->value))->values();
        $orphans = $existing->filter(fn (Model $text, string $key) => ! $seededIds->has($key)
            && $isPlaceholder($text, $text->getAttribute('value')))->values();

        if ($missing->isEmpty() && $placeholders->isEmpty() && $orphans->isEmpty()) {
            $this->info('UI texts are in sync.');

            return self::SUCCESS;
        }

        $rows = fn ($items) => $items->map(fn ($row) => [$row->context, $row->key, $row->language])->all();
        if ($missing->isNotEmpty()) {
            $this->line('To insert:');
            $this->table(['Context', 'Key', 'Language'], $rows($missing));
        }
        if ($placeholders->isNotEmpty()) {
            $this->line('Placeholders to replace with the seeded text:');
            $this->table(['Context', 'Key', 'Language'], $rows($placeholders));
        }
        if ($orphans->isNotEmpty()) {
            $this->line('Placeholders no seeder defines - to delete:');
            $this->table(['Context', 'Key', 'Language'], $rows($orphans));
        }

        if ($this->option('dry-run')) {
            $this->line("{$missing->count()} text(s) would be inserted, {$placeholders->count()} placeholder(s) replaced, {$orphans->count()} deleted.");

            return self::SUCCESS;
        }

        // Through the model, so the UI cache of each context is flushed.
        foreach ($missing as $row) {
            $model::query()->create((array) $row);
        }
        foreach ($placeholders as $row) {
            $existing->get($id($row))->update(array_intersect_key((array) $row, ['value' => true, 'type' => true]));
        }
        $orphans->each->delete();

        $this->info("Inserted {$missing->count()} text(s), replaced {$placeholders->count()} placeholder(s), deleted {$orphans->count()}.");

        return self::SUCCESS;
    }
}
