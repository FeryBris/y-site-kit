<?php

namespace YSiteKit\Pruning;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use YSiteKit\Audit\AuditLog;
use YSiteKit\Errors\ErrorLog;
use YSiteKit\Mail\EmailLog;
use YSiteKit\Modules;
use YSiteKit\PageViews\PageView;
use YSiteKit\Privacy\DataExporter;
use YSiteKit\Queue\FailedJobs;
use YSiteKit\SearchStats\SearchStat;
use YSiteKit\WebVitals\WebVital;

/**
 * One daily task for everything old: each model says what's old (a
 * `prunable()` query, Laravel's Prunable / MassPrunable) - the kit's logs of
 * the modules on (errors, sent e-mails, audit entries, visits, web vitals, searches) and every
 * model in app/Models that has one - plus the old failed jobs.
 */
final class PruneOld extends Command
{
    protected $signature = 'y-site-kit:prune';

    protected $description = 'Delete what each prunable model calls old, and old failed jobs';

    public function handle(): int
    {
        foreach (self::models() as $class) {
            $deleted = (new $class)->pruneAll();
            $this->line(class_basename($class).": {$deleted}");
        }

        if (Modules::enabled(Modules::DATA_EXPORT)) {
            $this->line('Data exports: '.DataExporter::pruneOld());
        }

        if (Modules::enabled(Modules::QUEUE) || config('queue.failed.driver')) {
            $this->line('Failed jobs: '.FailedJobs::pruneOld());
        }

        return self::SUCCESS;
    }

    /** @return list<class-string<Model>> */
    public static function models(): array
    {
        $models = array_filter([
            Modules::enabled(Modules::ERRORS) ? ErrorLog::class : null,
            Modules::enabled(Modules::MAIL_LOG) ? EmailLog::class : null,
            Modules::enabled(Modules::AUDIT) ? AuditLog::class : null,
            Modules::enabled(Modules::PAGE_VIEWS) ? (config('y-site-kit.page_views.model') ?: PageView::class) : null,
            Modules::enabled(Modules::WEB_VITALS) ? WebVital::class : null,
            Modules::enabled(Modules::SEARCH_STATS) ? SearchStat::class : null,
        ]);

        foreach (self::appModels() as $class) {
            $models[] = $class;
        }

        $models = array_values(array_unique(array_filter($models, fn ($class) => is_string($class) && class_exists($class) && self::isPrunable($class))));

        // A site's model that extends a kit one (its PageView) replaces it.
        return array_values(array_filter($models, fn (string $class) => ! collect($models)->contains(fn (string $other) => $other !== $class && is_subclass_of($other, $class))));
    }

    /** @return list<class-string<Model>> */
    private static function appModels(): array
    {
        $path = app_path('Models');
        if (! is_dir($path)) {
            return [];
        }

        $models = [];
        foreach ((new Finder)->in($path)->files()->name('*.php') as $file) {
            $class = app()->getNamespace().'Models\\'.str_replace(['/', '.php'], ['\\', ''], Str::after($file->getRealPath(), realpath($path).DIRECTORY_SEPARATOR));
            if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new \ReflectionClass($class))->isAbstract() && self::isPrunable($class)) {
                $models[] = $class;
            }
        }

        return $models;
    }

    private static function isPrunable(string $class): bool
    {
        $traits = class_uses_recursive($class);

        return in_array(Prunable::class, $traits, true) || in_array(MassPrunable::class, $traits, true);
    }
}
