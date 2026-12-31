<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use YSiteKit\SearchStats\SearchStat;
use YSiteKit\SearchStats\SearchStats;

const SEARCH_BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    $this->withoutDefer();
    config(['y-site-kit.modules' => ['search-stats']]);
    Route::middleware('web')->get('/hladat', function () {
        $query = (string) request('q');
        SearchStats::record($query, (int) request('n'));

        return 'ok';
    });
});

function search(string $query, int $results, array $headers = ['User-Agent' => SEARCH_BROWSER])
{
    return test()->withHeaders($headers)->get('/hladat?'.http_build_query(['q' => $query, 'n' => $results]));
}

it('counts a normalised query per day with its results, nothing about the visitor', function () {
    search('  Detská   TERAPIA ', 4);
    search('detská terapia', 3);
    search('kurz', 0);

    expect(SearchStat::count())->toBe(2)
        ->and(SearchStat::where('query', 'detská terapia')->first()->only(['searches', 'no_results', 'results']))->toBe(['searches' => 2, 'no_results' => 0, 'results' => 3])
        ->and(SearchStat::where('query', 'kurz')->first()->only(['searches', 'no_results', 'results']))->toBe(['searches' => 1, 'no_results' => 1, 'results' => 0])
        ->and(array_keys(SearchStat::first()->getAttributes()))->toBe(['id', 'date', 'query', 'searches', 'no_results', 'results']);
});

it('leaves out short queries, personal data, robots, the staff and everything with the module off', function () {
    search('a', 0);
    search('jan.novak@example.sk', 0);
    search('0905 123 456', 0);
    search('kurz', 1, ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']);
    config(['y-site-kit.modules' => []]);
    search('kurz', 1);
    config(['y-site-kit.modules' => ['search-stats']]);
    test()->withCookie('staff_device', '1');
    search('kurz', 1);

    expect(SearchStat::count())->toBe(0)
        ->and(SearchStats::normalise('rok 2027'))->toBe('rok 2027')
        ->and(SearchStats::normalise(str_repeat('x', 150)))->toHaveLength(100);
});

it('lists the top queries and those that find nothing now', function () {
    $this->travelTo('2026-12-30 12:00');
    SearchStats::store('terapia', 5, '2026-12-29');
    SearchStats::store('terapia', 5);
    SearchStats::store('terapia', 5);
    SearchStats::store('kurz', 0, '2026-12-29');
    SearchStats::store('kurz', 2);
    SearchStats::store('letný tábor', 0);
    SearchStats::store('letný tábor', 0);
    SearchStats::store('staré', 0, '2026-10-01');

    expect(SearchStats::top()->pluck('searches', 'query')->all())->toBe(['terapia' => 3, 'kurz' => 2, 'letný tábor' => 2])
        ->and(SearchStats::top(limit: 1)->pluck('query')->all())->toBe(['terapia'])
        // kurz found nothing once, but finds something now.
        ->and(SearchStats::withoutResults()->all())->toBe([['query' => 'letný tábor', 'searches' => 2, 'no_results' => 2, 'results' => 0]])
        ->and(SearchStats::totals())->toBe(['searches' => 7, 'no_results' => 3, 'queries' => 3]);
});

it('prunes days older than keep_days', function () {
    config(['queue.failed.driver' => null]);
    $this->travelTo('2026-12-30 12:00');
    SearchStats::store('staré', 0, '2025-12-01');
    SearchStats::store('nové', 1);

    Artisan::call('y-site-kit:prune');

    expect(SearchStat::pluck('query')->all())->toBe(['nové']);
});
