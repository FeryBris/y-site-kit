<?php

namespace YSiteKit\WeeklySummary\Sections;

use Illuminate\Database\Eloquent\Model;
use YSiteKit\Modules;
use YSiteKit\PageViews\PageView;
use YSiteKit\PageViews\ShortIp;
use YSiteKit\WeeklySummary\SummaryPeriod;
use YSiteKit\WeeklySummary\SummaryProvider;
use YSiteKit\WeeklySummary\SummarySection;
use YSiteKit\WeeklySummary\WeeklySummary;

/** The page-views module's week or month: visits and visitors against the one before, the top pages. */
class PageViewsSection implements SummaryProvider
{
    public const TOP = 5;

    public function section(SummaryPeriod $period, Model $recipient): ?SummarySection
    {
        if (! Modules::enabled(Modules::PAGE_VIEWS)) {
            return null;
        }

        $model = ShortIp::model();
        $week = fn (SummaryPeriod $period) => $model::query()->real()->whereBetween('created_at', [$period->from, $period->to]);

        $visits = $week($period)->count();
        if ($visits === 0) {
            return null;
        }

        $before = $week($period->previous())->count();
        $lines = [
            WeeklySummary::text('page_views.visits', ['count' => $visits, 'change' => WeeklySummary::change($visits, $before, $period)]),
            WeeklySummary::text('page_views.visitors', ['count' => PageView::countVisitors($week($period))]),
        ];

        $top = $week($period)->whereNotNull('url')
            ->selectRaw('url, COUNT(*) as visits')->groupBy('url')
            ->orderByDesc('visits')->orderBy('url')->limit(self::TOP)
            ->toBase()->get();

        foreach ($top as $row) {
            $path = parse_url((string) $row->url, PHP_URL_PATH) ?: '/';
            $lines[] = WeeklySummary::text('page_views.page', ['path' => $path, 'count' => (int) $row->visits]);
        }

        return new SummarySection(WeeklySummary::text('page_views.title'), $lines, WeeklySummary::link('page-views'), WeeklySummary::text('open'));
    }
}
