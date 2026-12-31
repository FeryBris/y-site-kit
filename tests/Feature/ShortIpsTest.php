<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use YSiteKit\PageViews\PageView;
use YSiteKit\PageViews\PageViewRecorder;
use YSiteKit\PageViews\ShortIp;
use YSiteKit\PageViews\VisitFilters;

const SHORT_IPS_BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

beforeEach(function () {
    $this->loadLaravelMigrations();
    Schema::create('page_views', function (Blueprint $table) {
        $table->id();
        foreach (['session_id', 'page_key', 'method', 'ip', 'country', 'referrer', 'accept_language', 'device_type', 'browser', 'browser_version', 'platform', 'platform_version', 'robot', 'status'] as $column) {
            $table->string($column)->nullable();
        }
        $table->foreignId('user_id')->nullable();
        $table->text('url')->nullable();
        $table->text('attempted_url')->nullable();
        $table->text('user_agent')->nullable();
        $table->boolean('is_suspicious')->default(false);
        $table->timestamps();
    });
    (require __DIR__.'/../../database/migrations/add_visitor_to_page_views_table.php')->up();
    Schema::table('users', fn (Blueprint $table) => $table->boolean('is_superadmin')->default(false));
    $this->withoutDefer();
    config(['y-site-kit.modules' => ['page-views'], 'y-site-kit.page_views.enabled' => true]);
    Route::middleware('web')->get('/page', fn () => PageViewRecorder::record('web.page'));
});

function visitFrom(string $ip): void
{
    test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->withHeaders(['User-Agent' => SHORT_IPS_BROWSER, 'Accept-Language' => 'sk'])->get('/page');
}

it('shortens IPv4 to /24 and IPv6 to /48', function () {
    expect(ShortIp::shorten('81.2.69.160'))->toBe('81.2.69.0')
        ->and(ShortIp::shorten('2001:db8:abcd:12:3456::1'))->toBe('2001:db8:abcd::')
        ->and(ShortIp::shorten('::ffff:81.2.69.160'))->toBe('81.2.69.0')
        ->and(ShortIp::shorten('not an ip'))->toBe('not an ip')
        ->and(ShortIp::shorten(null))->toBeNull()
        ->and(ShortIp::isShort('81.2.69.0'))->toBeTrue()
        ->and(ShortIp::isShort('81.2.69.1'))->toBeFalse();
});

it('stores a new visit short, after the country lookup, with the visitor hash', function () {
    config(['y-site-kit.page_views.country' => true, 'y-site-kit.page_views.country_file' => __DIR__.'/../Fixtures/GeoIP2-Country-Test.mmdb']);

    visitFrom('89.160.20.112');

    $view = PageView::sole();
    expect($view->ip)->toBe('89.160.20.0')
        ->and($view->country)->toBe('SE')
        ->and($view->visitor)->toBe(ShortIp::visitor('89.160.20.112'))
        ->and(strlen($view->visitor))->toBe(32);
});

it('keeps the full address with the switch off or without the column', function () {
    config(['y-site-kit.page_views.short_ips' => false]);
    visitFrom('81.2.69.160');
    expect(PageView::sole()->ip)->toBe('81.2.69.160');

    PageView::query()->delete();
    config(['y-site-kit.page_views.short_ips' => true]);
    (require __DIR__.'/../../database/migrations/add_visitor_to_page_views_table.php')->down();
    visitFrom('81.2.69.160');
    expect(PageView::sole()->ip)->toBe('81.2.69.160');
});

it('counts two visitors of one /24 network as two', function () {
    $this->travelTo('2026-12-15 12:00');
    visitFrom('81.2.69.1');
    visitFrom('81.2.69.2');
    visitFrom('81.2.69.2');

    expect(PageView::pluck('ip')->unique()->all())->toBe(['81.2.69.0'])
        ->and(PageView::countVisitors(PageView::query()))->toBe(2)
        ->and(collect(VisitFilters::chart(PageView::query(), '7d'))->sum('visitors'))->toBe(2);
});

it('counts old full-address rows and new hashed ones together', function () {
    PageView::forceCreate(['ip' => '7.7.7.7', 'page_key' => 'web.page']);
    visitFrom('8.8.8.8');

    expect(PageView::countVisitors(PageView::query()))->toBe(2)
        ->and(PageView::visitorKey('page_views'))->toBe('COALESCE(page_views.visitor, page_views.ip)');
});

it('changes the hash daily with visitor_salt = day', function () {
    expect(ShortIp::visitor('1.2.3.4', now()))->toBe(ShortIp::visitor('1.2.3.4', now()));

    config(['y-site-kit.page_views.visitor_salt' => 'day']);
    expect(ShortIp::visitor('1.2.3.4', now()))->not->toBe(ShortIp::visitor('1.2.3.4', now()->addDay()));
});

it('marks crawlers by their visitor, not their shared /24 network', function () {
    config(['y-site-kit.page_views.crawler_pages' => 3]);
    foreach (['a', 'b', 'c'] as $page) {
        Route::middleware('web')->get("/p-{$page}", fn () => PageViewRecorder::record("web.{$page}"));
    }
    $headers = ['User-Agent' => SHORT_IPS_BROWSER, 'Accept-Language' => 'sk'];

    // Three people of one network, a page each: not a crawler.
    foreach (['a' => '81.2.69.1', 'b' => '81.2.69.2', 'c' => '81.2.69.3'] as $page => $ip) {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders($headers)->get("/p-{$page}");
    }
    expect(PageView::whereNull('robot')->count())->toBe(3);

    // One address taking three pages: a crawler.
    foreach (['a', 'b', 'c'] as $page) {
        $this->withServerVariables(['REMOTE_ADDR' => '81.2.69.9'])->withHeaders($headers)->get("/p-{$page}");
    }
    expect(PageView::where('robot', 'Crawler')->count())->toBe(3)
        ->and(Artisan::call('page-views:mark-bots'))->toBe(0)
        ->and(PageView::where('robot', 'Crawler')->count())->toBe(3);
});

it('shortens the stored rows by hand, keeping the counts and filling the country', function () {
    config(['y-site-kit.page_views.country' => true, 'y-site-kit.page_views.country_file' => __DIR__.'/../Fixtures/GeoIP2-Country-Test.mmdb']);
    PageView::forceCreate(['ip' => '89.160.20.112', 'page_key' => 'web.page']);
    PageView::forceCreate(['ip' => '89.160.20.113', 'page_key' => 'web.page']);
    PageView::forceCreate(['ip' => '2001:db8:abcd:12::1', 'page_key' => 'web.page']);
    $before = PageView::countVisitors(PageView::query());

    expect(Artisan::call('page-views:shorten-ips', ['--force' => true]))->toBe(0)
        ->and(PageView::orderBy('id')->pluck('ip')->all())->toBe(['89.160.20.0', '89.160.20.0', '2001:db8:abcd::'])
        ->and(PageView::orderBy('id')->value('country'))->toBe('SE')
        ->and(PageView::orderBy('id')->value('visitor'))->toBe(ShortIp::visitor('89.160.20.112'))
        ->and(PageView::countVisitors(PageView::query()))->toBe($before)->toBe(3)
        // Again: nothing left to do.
        ->and(Artisan::call('page-views:shorten-ips', ['--force' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('0 visits');
});

it('refuses to shorten the stored rows without the visitor column', function () {
    (require __DIR__.'/../../database/migrations/add_visitor_to_page_views_table.php')->down();
    PageView::forceCreate(['ip' => '81.2.69.160', 'page_key' => 'web.page']);

    expect(Artisan::call('page-views:shorten-ips', ['--force' => true]))->toBe(1)
        ->and(PageView::value('ip'))->toBe('81.2.69.160');
});
