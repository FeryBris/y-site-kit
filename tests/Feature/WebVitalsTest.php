<?php

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use YSiteKit\WebVitals\Metric;
use YSiteKit\WebVitals\WebVital;
use YSiteKit\WebVitals\WebVitals;
use YSiteKit\WebVitals\WebVitalsController;
use YSiteKit\WebVitals\WebVitalsReport;

const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    config(['y-site-kit.modules' => ['web-vitals']]);
    Route::middleware('web')->group(function () {
        Route::post('/web-vitals', WebVitalsController::class)->withoutMiddleware(ValidateCsrfToken::class)->name('web-vitals');
        Route::get('/home', fn () => Blade::render("@include('y-site-kit::web-vitals')"))->name('web.home.index');
    });
});

function beacon(array $metrics, string $page = 'web.home.index', array $headers = [])
{
    return test()->call('POST', '/web-vitals', [], [], [], ['CONTENT_TYPE' => 'text/plain', ...$headers], json_encode(['page' => $page, 'metrics' => $metrics]));
}

it('counts a beacon into the day\'s buckets, nothing about the visitor', function () {
    beacon(['LCP' => 1840, 'CLS' => 0.02, 'INP' => 96])->assertNoContent();
    beacon(['LCP' => 1900], headers: ['HTTP_USER_AGENT' => PHONE])->assertNoContent();
    beacon(['LCP' => 1950])->assertNoContent();

    expect(WebVital::count())->toBe(4)
        ->and(WebVital::where('metric', 'LCP')->where('device', 'desktop')->value('hits'))->toBe(2)
        ->and(WebVital::where('metric', 'LCP')->where('device', 'mobile')->value('hits'))->toBe(1)
        ->and(array_keys(WebVital::first()->getAttributes()))->toBe(['id', 'date', 'page', 'device', 'metric', 'bucket', 'hits']);
});

it('drops unknown metrics, broken values, odd pages and other pages than the site\'s', function () {
    beacon(['LCP' => -1, 'CLS' => 500, 'FID' => 10, 'INP' => 'x'])->assertNoContent();
    beacon(['LCP' => 1000], '<script>')->assertNoContent();
    $this->call('POST', '/web-vitals', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'not json')->assertNoContent();
    expect(WebVital::count())->toBe(0);

    config(['y-site-kit.web_vitals.pages' => fn () => []]);
    expect(WebVitals::isPage('web.home.index'))->toBeTrue();
    config(['y-site-kit.web_vitals.pages' => 'WebVitalsTestPages::all']);
    beacon(['LCP' => 1000], 'web.unknown');
    beacon(['LCP' => 1000], 'web.home.index');
    expect(WebVital::pluck('page')->all())->toBe(['web.home.index']);
});

class WebVitalsTestPages
{
    public static function all(): array
    {
        return ['web.home.index' => []];
    }
}

it('throttles one address', function () {
    config(['y-site-kit.web_vitals.per_minute' => 2]);
    beacon(['LCP' => 1000])->assertNoContent();
    beacon(['LCP' => 1000])->assertNoContent();
    beacon(['LCP' => 1000])->assertStatus(429);

    expect(WebVital::sum('hits'))->toEqual(2);
});

it('works out p75 from the buckets', function () {
    // 100 values 0..99 ms in INP's 25 ms buckets: p75 is 75.
    $buckets = [];
    foreach (range(0, 99) as $value) {
        $buckets[Metric::bucket(Metric::INP, $value)] = ($buckets[Metric::bucket(Metric::INP, $value)] ?? 0) + 1;
    }

    expect(Metric::percentile(Metric::INP, $buckets))->toBe(75.0)
        ->and(Metric::percentile(Metric::INP, []))->toBeNull()
        ->and(Metric::bucket(Metric::LCP, 2500))->toBe(10)
        ->and(Metric::bucket(Metric::CLS, 0.1))->toBe(6)
        ->and(Metric::rating(Metric::LCP, 2500.0))->toBe('good')
        ->and(Metric::rating(Metric::LCP, 3000.0))->toBe('needs-improvement')
        ->and(Metric::rating(Metric::CLS, 0.3))->toBe('poor')
        // The open last bucket: its lower edge.
        ->and(Metric::percentile(Metric::LCP, [21 => 3]))->toBe(30000.0);
});

it('reports p75 per page, for the site, per day and per device', function () {
    $this->travelTo('2026-12-30 12:00');
    foreach ([1000, 1100, 1200, 4500] as $lcp) {
        WebVitals::record('web.home.index', ['LCP' => $lcp, 'CLS' => 0.01], 'desktop');
    }
    WebVitals::record('web.contact.index', ['LCP' => 5200], 'mobile');
    WebVitals::record('web.home.index', ['LCP' => 900], 'desktop', '2026-12-29');
    // Outside the period.
    WebVitals::record('web.home.index', ['LCP' => 9000], 'desktop', '2026-10-01');

    $report = WebVitalsReport::lastDays(28);
    $pages = $report->pages();

    expect($pages->pluck('page')->all())->toBe(['web.home.index', 'web.contact.index'])
        ->and($pages[0]['samples'])->toBe(5)
        ->and($pages[0]['metrics']['LCP']['samples'])->toBe(5)
        ->and($pages[0]['metrics']['LCP']['rating'])->toBe('good')
        ->and($pages[0]['metrics']['INP'])->toBe(['p75' => null, 'samples' => 0, 'rating' => null])
        ->and($pages[1]['metrics']['LCP']['rating'])->toBe('poor')
        ->and($report->site()['LCP']['samples'])->toBe(6)
        ->and($report->page('web.contact.index')['LCP']['samples'])->toBe(1)
        ->and(array_column($report->daily('LCP', 'web.home.index'), 'samples', 'date'))->toBe(['2026-12-29' => 1, '2026-12-30' => 4])
        ->and((new WebVitalsReport(now()->subDays(27), now(), 'mobile'))->pages()->pluck('page')->all())->toBe(['web.contact.index']);
});

it('prunes counts older than keep_days', function () {
    config(['queue.failed.driver' => null]);
    $this->travelTo('2026-12-30 12:00');
    WebVitals::record('web.home.index', ['LCP' => 1000], 'desktop', '2026-09-01');
    WebVitals::record('web.home.index', ['LCP' => 1000], 'desktop');

    Artisan::call('y-site-kit:prune');

    expect(WebVital::pluck('date')->map(fn ($date) => substr($date, 0, 10))->all())->toBe(['2026-12-30']);
});

it('prints the script with the page, the endpoint and the sample, nothing with the module off', function () {
    config(['y-site-kit.web_vitals.sample' => 0.25]);
    $html = $this->get('/home')->assertOk()->getContent();

    expect($html)->toContain('<script type="module">', 'export function reportWebVitals', 'reportWebVitals({"endpoint":"/web-vitals","page":"web.home.index","sample":0.25});')
        ->and(WebVitals::script('x', 'abc'))->toContain('<script type="module" nonce="abc">');

    config(['y-site-kit.modules' => []]);
    expect(trim($this->get('/home')->getContent()))->toBe('');
    $this->call('POST', '/web-vitals', [], [], [], ['CONTENT_TYPE' => 'text/plain'], '{}')->assertNotFound();
});
