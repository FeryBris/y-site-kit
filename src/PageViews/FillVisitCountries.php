<?php

namespace YSiteKit\PageViews;

use Illuminate\Console\Command;

/** The country for visits stored before VisitCountry - once, after the first geo-update. */
class FillVisitCountries extends Command
{
    protected $signature = 'page-views:fill-countries';

    protected $description = 'Fill in the country of older visits from their IP address';

    public function handle(): int
    {
        if (! VisitCountry::isEnabled() || ! is_file(VisitCountry::path())) {
            $this->components->warn('Visit countries are off, or the country file is missing (page-views:geo-update).');

            return self::FAILURE;
        }

        $model = config('y-site-kit.page_views.model') ?: PageView::class;
        $filled = 0;

        $model::query()->whereNull('country')->whereNotNull('ip')
            ->select(['id', 'ip'])
            ->chunkById(1000, function ($views) use (&$filled, $model) {
                foreach ($views->groupBy(fn ($view) => VisitCountry::of($view->ip)) as $country => $group) {
                    if ($country !== '') {
                        $filled += $model::query()->whereKey($group->modelKeys())->update(['country' => $country]);
                    }
                }
            });

        $this->components->info("{$filled} visits got their country.");

        return self::SUCCESS;
    }
}
