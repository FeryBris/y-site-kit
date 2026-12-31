<?php

namespace YSiteKit\SearchStats;

use hisorange\BrowserDetect\Facade as Browser;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;
use YSiteKit\Modules;
use YSiteKit\PageViews\StaffVisits;

use function Illuminate\Support\defer;

/**
 * What visitors search and what finds nothing (the search-stats module).
 * The site's search calls, once per search it answers:
 *
 *     SearchStats::record($query, $results->count());
 *
 * The query is normalised (lower case, single spaces, cut to max_length)
 * and counted per day - no user, IP or session. Left out: too short
 * queries, ones that look like personal data (an e-mail, a phone number),
 * robots and the staff (StaffVisits). Saved after the response.
 */
final class SearchStats
{
    public static function record(string $query, int $results, ?Request $request = null): void
    {
        if (! Modules::enabled(Modules::SEARCH_STATS)) {
            return;
        }

        $request ??= request();
        $query = self::normalise($query);
        if ($query === null || StaffVisits::isStaff($request) || Browser::parse((string) $request->userAgent())->isBot()) {
            return;
        }

        $date = now()->toDateString();
        $results = max(0, $results);

        defer(function () use ($query, $results, $date) {
            try {
                self::store($query, $results, $date);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** Counts one search now (record() does it after the response). */
    public static function store(string $query, int $results, ?string $date = null): void
    {
        DB::table((new SearchStat)->getTable())->upsert(
            ['date' => $date ?? now()->toDateString(), 'query' => $query, 'searches' => 1, 'no_results' => $results === 0 ? 1 : 0, 'results' => $results],
            ['date', 'query'],
            [
                'searches' => DB::raw('searches + 1'),
                'no_results' => DB::raw('no_results + '.($results === 0 ? 1 : 0)),
                'results' => $results,
            ],
        );
    }

    /** The query as it's counted, or null when it isn't (too short, personal data). */
    public static function normalise(string $query): ?string
    {
        $query = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $query)));
        $query = mb_substr($query, 0, max(1, (int) config('y-site-kit.search_stats.max_length', 100)));
        $query = rtrim($query);

        if (mb_strlen($query) < max(1, (int) config('y-site-kit.search_stats.min_length', 2))) {
            return null;
        }
        // An e-mail address, or a phone / account number (6 digits or more, with spaces or dashes).
        if (preg_match('/\S+@\S+\.\S+/', $query) || preg_match('/\d(?:[\s\/-]?\d){5,}/', $query)) {
            return null;
        }

        return $query;
    }

    /**
     * The most searched queries of the last $days days.
     *
     * @return Collection<int, array{query: string, searches: int, no_results: int, results: int}>
     */
    public static function top(int $days = 30, int $limit = 20): Collection
    {
        return self::aggregate($days, $limit, false);
    }

    /**
     * The queries that found nothing the last time they were searched, most searched first.
     *
     * @return Collection<int, array{query: string, searches: int, no_results: int, results: int}>
     */
    public static function withoutResults(int $days = 30, int $limit = 20): Collection
    {
        return self::aggregate($days, $limit, true);
    }

    /** @return array{searches: int, no_results: int, queries: int} the period's totals */
    public static function totals(int $days = 30): array
    {
        $row = SearchStat::query()->where('date', '>=', self::from($days))
            ->selectRaw('COALESCE(SUM(searches), 0) as searches, COALESCE(SUM(no_results), 0) as no_results, COUNT(DISTINCT query) as queries')
            ->toBase()->first();

        return ['searches' => (int) $row->searches, 'no_results' => (int) $row->no_results, 'queries' => (int) $row->queries];
    }

    private static function aggregate(int $days, int $limit, bool $empty): Collection
    {
        $rows = SearchStat::query()->where('date', '>=', self::from($days))
            ->orderBy('date')
            ->get(['date', 'query', 'searches', 'no_results', 'results'])
            ->groupBy('query')
            ->map(fn (Collection $perDay, string $query) => [
                'query' => $query,
                'searches' => (int) $perDay->sum('searches'),
                'no_results' => (int) $perDay->sum('no_results'),
                // The latest day's count.
                'results' => (int) $perDay->last()->results,
            ]);

        return $rows
            ->when($empty, fn (Collection $rows) => $rows->filter(fn (array $row) => $row['results'] === 0))
            ->sortBy([['searches', 'desc'], ['query', 'asc']])
            ->take($limit)
            ->values();
    }

    private static function from(int $days): string
    {
        return now()->subDays(max(1, $days) - 1)->toDateString();
    }
}
