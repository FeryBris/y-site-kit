<?php

namespace YSiteKit\PageViews;

use Illuminate\Console\Command;

/** The stored visits marked again by today's robot rules - once, after updating the kit. */
class MarkBots extends Command
{
    protected $signature = 'page-views:mark-bots';

    protected $description = 'Mark stored visits without a browser language, and crawlers (many pages in a minute), as robots';

    public function handle(): int
    {
        $model = config('y-site-kit.page_views.model') ?: PageView::class;

        $noLanguage = $model::query()->whereNull('robot')
            ->where(fn ($q) => $q->whereNull('accept_language')->orWhere('accept_language', ''))
            ->update(['robot' => PageViewRecorder::NO_LANGUAGE]);
        $crawlers = Crawlers::markStored($model);

        $this->components->info("Marked as robots: {$noLanguage} without a browser language, {$crawlers} from crawlers.");

        return self::SUCCESS;
    }
}
