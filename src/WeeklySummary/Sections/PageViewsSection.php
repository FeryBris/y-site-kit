<?php

namespace YSiteKit\WeeklySummary\Sections;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use YSiteKit\Modules;
use YSiteKit\PageViews\PageView;
use YSiteKit\PageViews\ShortIp;
use YSiteKit\WeeklySummary\SummaryPeriod;
use YSiteKit\WeeklySummary\SummaryProvider;
use YSiteKit\WeeklySummary\SummarySection;
use YSiteKit\WeeklySummary\WeeklySummary;

/**
 * The page-views module's week or month: visits and visitors against the
 * one before, the top pages, and the other websites people came from
 * (the referrers' hosts - not direct visits or the site's own links).
 */
class PageViewsSection implements SummaryProvider
{
    public const TOP = 5;

    public const TOP_SOURCES = 3;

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

        $sources = $this->sources($week($period));
        if ($sources !== []) {
            $lines[] = WeeklySummary::text('page_views.sources', [
                'sources' => implode(', ', array_map(fn (string $host, int $count) => "{$host} ({$count})", array_keys($sources), $sources)),
            ]);
        }

        return new SummarySection(WeeklySummary::text('page_views.title'), $lines, WeeklySummary::link('page-views'), WeeklySummary::text('open'));
    }

    /**
     * @param  Builder<Model>  $visits
     * @return array<string, int> host => visits, the most first
     */
    private function sources(Builder $visits): array
    {
        $own = preg_replace('/^www\./', '', (string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $visits->whereNotNull('referrer')->where('referrer', '!=', '')
            ->selectRaw('referrer, COUNT(*) as visits')->groupBy('referrer')
            ->toBase()->get()
            ->groupBy(fn ($row) => preg_replace('/^www\./', '', (string) parse_url((string) $row->referrer, PHP_URL_HOST)))
            ->reject(fn ($rows, $host) => $host === '' || $host === $own || str_ends_with((string) $host, '.'.$own))
            ->map(fn ($rows) => (int) $rows->sum('visits'))
            ->sortDesc()
            ->take(self::TOP_SOURCES)
            ->all();
    }
}
