<?php

namespace YSiteKit\WeeklySummary\Sections;

use Illuminate\Database\Eloquent\Model;
use YSiteKit\Modules;
use YSiteKit\SearchStats\SearchStat;
use YSiteKit\WeeklySummary\SummaryPeriod;
use YSiteKit\WeeklySummary\SummaryProvider;
use YSiteKit\WeeklySummary\SummarySection;
use YSiteKit\WeeklySummary\WeeklySummary;

/** The search-stats module's week or month: searches, the top queries, those finding nothing. */
class SearchStatsSection implements SummaryProvider
{
    public const TOP = 3;

    public function section(SummaryPeriod $period, Model $recipient): ?SummarySection
    {
        if (! Modules::enabled(Modules::SEARCH_STATS)) {
            return null;
        }

        $rows = SearchStat::query()->whereBetween('date', [$period->from->toDateString(), $period->to->toDateString()])
            ->selectRaw('query, SUM(searches) as searches, SUM(no_results) as no_results')
            ->groupBy('query')->orderByDesc('searches')->orderBy('query')
            ->toBase()->get();

        $searches = (int) $rows->sum('searches');
        if ($searches === 0) {
            return null;
        }

        $quote = fn ($rows) => $rows->take(self::TOP)->map(fn ($row) => '"'.$row->query.'" ('.(int) $row->searches.')')->implode(', ');
        $empty = $rows->filter(fn ($row) => (int) $row->no_results >= (int) $row->searches);

        return new SummarySection(WeeklySummary::text('search.title'), array_values(array_filter([
            WeeklySummary::text('search.searches', ['count' => $searches]),
            WeeklySummary::text('search.top', ['queries' => $quote($rows)]),
            $empty->isNotEmpty() ? WeeklySummary::text('search.nothing', ['queries' => $quote($empty)]) : null,
        ])), WeeklySummary::link('search-stats'), WeeklySummary::text('open'));
    }
}
