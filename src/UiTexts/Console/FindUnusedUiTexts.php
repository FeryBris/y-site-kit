<?php

namespace YSiteKit\UiTexts\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Symfony\Component\Finder\Finder;
use YSiteKit\Frontend\FrontendSources;
use YSiteKit\UiTexts\UiTexts;

/**
 * Lists UI texts in the database that no code reads any more - leftovers of
 * renamed or removed keys - then --delete after checking the list.
 *
 * Where the source code is (dev: resources/scripts exists) it is scanned
 * (`ui_texts.source_paths`). On production only the built assets are
 * deployed, so there a text is unused when the shipped texts
 * (`ui_texts.source`) don't define it - every text the code uses must be
 * seeded, so that comes to the same list.
 *
 * Deliberately generous about what counts as "used", so a live text is
 * never reported: a key is used when it appears as a quoted string
 * anywhere in the code, or matches a template string with placeholders
 * (`step.${name}.label` - one whose literal part could be part of a key and
 * has a word of its own, so `${a} (x)` doesn't match everything). Special contexts:
 *   - lang.{group}     overrides of lang/{default language}/{group}.php - used while that key exists there
 *   - ui.page-titles   used while the site has that page (`ui_texts.pages`)
 *   - ui.seo           "{page}.title" / "{page}.description" - used while that page exists
 * The generated types, seeders and migrations are not scanned - they list
 * every key, used or not.
 */
class FindUnusedUiTexts extends Command
{
    protected $signature = 'ui-texts:unused
        {--delete : Delete the listed rows (asks first)}
        {--from-seeders : Compare with the seeders instead of the source code (automatic when there is no resources/scripts)}';

    protected $description = 'List (and optionally delete) UI texts no code uses any more';

    public function handle(): int
    {
        $hasSource = ! $this->option('from-seeders') && is_dir(resource_path('scripts'));
        $source = UiTexts::source();

        if (! $hasSource && ! $source->isSupported()) {
            $this->error('No source code here and no pdo_sqlite to read the seeders - run it on dev.');

            return self::FAILURE;
        }

        if ($hasSource) {
            $code = $this->sourceCode();
            $quoted = $this->quotedStrings($code);
            $patterns = $this->templatePatterns($code);
            $seeded = null;
        } else {
            $this->line('Comparing with the seeders - texts no seeder defines count as unused.');
            $quoted = $patterns = [];
            $seeded = $source->load()
                ->mapWithKeys(fn ($row) => ["{$row->context}\0{$row->key}" => true])
                ->all();
        }

        $pages = $this->pages();
        $model = UiTexts::textModel();

        $unused = $model::query()
            ->orderBy('context')->orderBy('key')
            ->get(['id', 'context', 'key', 'language'])
            ->groupBy(fn (Model $text) => "{$text->getAttribute('context')}\0{$text->getAttribute('key')}")
            ->map(function (Collection $rows) use ($quoted, $patterns, $pages, $seeded) {
                $first = $rows->first();
                $reason = $this->unusedReason($first->context, $first->key, $quoted, $patterns, $pages, $seeded);

                return $reason ? [
                    'context' => $first->context,
                    'key' => $first->key,
                    'languages' => $rows->pluck('language')->sort()->implode(', '),
                    'reason' => $reason,
                    'ids' => $rows->pluck('id')->all(),
                ] : null;
            })
            ->filter()
            ->values();

        if ($unused->isEmpty()) {
            $this->info('Every UI text in the database is used.');

            return self::SUCCESS;
        }

        $this->table(
            ['Context', 'Key', 'Languages', 'Why'],
            $unused->map(fn (array $row) => Arr::except($row, 'ids'))->all(),
        );
        $this->line("{$unused->count()} unused key(s), ".$unused->sum(fn ($row) => count($row['ids'])).' row(s).');

        if ($this->option('delete') && $this->confirm('Delete these rows?')) {
            // Through the model, so the UI cache of each context is flushed.
            $model::query()->whereIn('id', $unused->pluck('ids')->flatten())->get()->each->delete();
            $this->info('Deleted.');
        }

        return self::SUCCESS;
    }

    /** @return list<string> the site's page keys (`ui_texts.pages`: a callable returning pages keyed by name) */
    private function pages(): array
    {
        $pages = config('y-site-kit.ui_texts.pages');

        return is_callable($pages) ? array_map('strval', array_keys((array) $pages())) : [];
    }

    /**
     * @param  array<string, true>  $quoted
     * @param  string[]  $patterns
     * @param  string[]  $pages
     * @param  array<string, true>|null  $seeded  "context\0key" of every seeded text - when there's no source code
     */
    private function unusedReason(string $context, string $key, array $quoted, array $patterns, array $pages, ?array $seeded): ?string
    {
        if (str_starts_with($context, 'lang.')) {
            $group = substr($context, 5);
            $language = UiTexts::defaultLanguage();
            $file = lang_path("{$language}/{$group}.php");

            return is_file($file) && Arr::has(require $file, $key) ? null : "no such key in lang/{$language}/{$group}.php";
        }

        if ($context === 'ui.page-titles') {
            return in_array($key, $pages, true) ? null : 'no such page in config/pages.php';
        }

        if ($context === 'ui.seo') {
            $page = preg_replace('/\.(title|description)$/', '', $key);

            return $page !== $key && in_array($page, $pages, true) ? null : 'no such page in config/pages.php';
        }

        if ($seeded !== null) {
            return isset($seeded["{$context}\0{$key}"]) ? null : 'no seeder defines it';
        }

        if (! isset($quoted[$context])) {
            return 'context not used';
        }

        if (isset($quoted[$key])) {
            return null;
        }

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $key)) {
                return null;
            }
        }

        return 'key not found in code';
    }

    private function sourceCode(): string
    {
        $paths = config('y-site-kit.ui_texts.source_paths')
            ?: [resource_path('scripts'), resource_path('views'), app_path(), config_path(), base_path('routes')];
        // The shared components are the y-ui-kit package's (node_modules/y-ui-kit):
        // a text only they use is used. Not its files the site doesn't take.
        $paths = array_unique([...(array) $paths, ...array_slice(FrontendSources::scriptDirs(), 1)]);

        $finder = Finder::create()
            ->files()
            ->followLinks()
            ->in(array_values(array_filter($paths, 'is_dir')))
            ->name(['*.vue', '*.ts', '*.php'])
            ->notPath(['lib'])
            ->notName(basename((string) (config('y-site-kit.ui_texts.types_path') ?: 'uiTexts.generated.ts')));

        $source = '';
        foreach ($finder as $file) {
            if (FrontendSources::isShadowed($file->getPathname())) {
                continue;
            }
            $source .= $file->getContents()."\n";
        }

        return $source;
    }

    /** @return array<string, true> every '...', "..." and `...` literal without placeholders */
    private function quotedStrings(string $source): array
    {
        preg_match_all('/([\'"`])([A-Za-z0-9_.\-]+)\1/', $source, $matches);

        return array_fill_keys($matches[2], true);
    }

    /**
     * @return string[] regexes for template strings like `step.${name}.label`
     *
     * Only a template that could build a key counts: its literal parts are key
     * characters (`${a} (x)` or `${n}s cast` can't be a key) and carry a word
     * of their own - a dot-separated segment (`${a}.id`) or three letters or
     * digits (`${name}Label`). A lone `s` or `_` between placeholders would
     * match nearly every key and hide the stale ones.
     */
    private function templatePatterns(string $source): array
    {
        preg_match_all('/`([A-Za-z0-9_.\-]*\$\{[^`]+)`/', $source, $matches);

        return collect($matches[1])
            ->unique()
            ->map(fn (string $template) => $this->templateLiterals($template))
            ->filter(fn (?array $parts) => $parts !== null && $this->isKeyTemplate($parts))
            ->map(fn (array $parts) => '/^'.implode('[A-Za-z0-9_.\-]+', array_map(fn ($part) => preg_quote($part, '/'), $parts)).'$/')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * A template's literal parts around its placeholders (`${...}`, nested
     * braces and strings inside one included); null when a brace is unclosed.
     *
     * @return list<string>|null
     */
    private function templateLiterals(string $template): ?array
    {
        $parts = [];
        $literal = '';
        $length = strlen($template);

        for ($i = 0; $i < $length; $i++) {
            if ($template[$i] !== '$' || ($template[$i + 1] ?? '') !== '{') {
                $literal .= $template[$i];

                continue;
            }

            $depth = 0;
            for ($i++; $i < $length; $i++) {
                $depth += match ($template[$i]) {
                    '{' => 1, '}' => -1, default => 0
                };
                if ($depth === 0) {
                    break;
                }
            }
            if ($depth !== 0) {
                return null;
            }

            $parts[] = $literal;
            $literal = '';
        }
        $parts[] = $literal;

        return $parts;
    }

    /** @param  list<string>  $parts */
    private function isKeyTemplate(array $parts): bool
    {
        $literal = implode('', $parts);

        if (! preg_match('/^[A-Za-z0-9_.\-]*$/', $literal)) {
            return false;
        }

        return (bool) preg_match('/[A-Za-z0-9]{3}|\.[A-Za-z0-9]|[A-Za-z0-9]\./', $literal);
    }
}
