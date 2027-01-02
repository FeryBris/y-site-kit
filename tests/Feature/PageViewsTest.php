<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use YSiteKit\PageViews\PageView;
use YSiteKit\PageViews\PageViewRecorder;
use YSiteKit\PageViews\StaffVisits;
use YSiteKit\PageViews\VisitCountry;
use YSiteKit\PageViews\VisitFilters;

const DESKTOP_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';
const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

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
    Schema::table('users', fn (Blueprint $table) => $table->boolean('is_superadmin')->default(false));
    $this->withoutDefer();
    config(['y-site-kit.modules' => ['page-views'], 'y-site-kit.page_views.enabled' => true]);

    Route::middleware('web')->group(function () {
        Route::get('/page', fn () => PageViewRecorder::record('web.page'))->name('web.page');
        Route::get('/admin', fn () => PageViewRecorder::record('admin.home'))->name('admin.home');
    });
});

function user(string $email): User
{
    return User::forceCreate(['name' => 'X', 'email' => $email, 'password' => 'x', 'is_superadmin' => $email === 'staff@example.test']);
}

it('records a visit with the browser', function () {
    $this->withHeaders(['User-Agent' => DESKTOP_CHROME, 'Accept-Language' => 'sk'])->get('/page?a=1');

    $view = PageView::sole();
    expect($view->page_key)->toBe('web.page')
        ->and($view->url)->toEndWith('/page?a=1')
        ->and($view->browser)->toBe('Chrome')
        ->and($view->platform)->toBe('Windows')
        ->and($view->device_type)->toBe('desktop')
        ->and($view->robot)->toBeNull()
        ->and($view->accept_language)->toBe('sk')
        ->and($view->is_suspicious)->toBeFalse();
});

it('marks robots, which real() leaves out', function () {
    $this->withHeaders(['User-Agent' => GOOGLEBOT])->get('/page');

    expect(PageView::sole()->robot)->toBe('Bot')
        ->and(PageView::robots()->count())->toBe(1)
        ->and(PageView::real()->count())->toBe(0);
});

it('records nothing for admin pages, the site check, or with the module off', function () {
    $this->get('/admin');
    $this->withHeaders(['X-Site-Check' => '1'])->get('/page');
    config(['y-site-kit.modules' => []]);
    $this->get('/page');

    expect(PageView::count())->toBe(0);
});

it('leaves out a superadmin and marks the device for good', function () {
    $response = $this->actingAs(user('staff@example.test'))->get('/admin');
    $response->assertCookie(StaffVisits::COOKIE);

    $this->actingAs(user('visitor@example.test'))->get('/page');
    auth()->logout();
    // Signed out on the staff's device (withCookie stays for later requests).
    $this->withCookie(StaffVisits::COOKIE, '1')->get('/page');

    expect(PageView::sole()->user_id)->not->toBeNull();
});

it('leaves out a signed-in superadmin on a website page', function () {
    $this->actingAs(user('staff@example.test'))->get('/page');

    expect(PageView::count())->toBe(0);
});

it('stores a visit after the response, without a queue job', function () {
    Queue::fake();
    $this->withDefer();

    // Called outside an HTTP test, whose kernel runs the deferred work at once.
    PageViewRecorder::record('web.page', Request::create('/page', server: ['HTTP_ACCEPT_LANGUAGE' => 'sk']));
    expect(PageView::count())->toBe(0);

    app(DeferredCallbackCollection::class)->invoke();

    expect(PageView::sole()->page_key)->toBe('web.page');
    Queue::assertNothingPushed();
});

it('records nothing while page views are switched off', function () {
    config(['y-site-kit.page_views.enabled' => false]);

    $this->get('/page');

    expect(PageView::count())->toBe(0);
});

it('marks only a missing page as an attack probe, with the threats module', function () {
    (require __DIR__.'/../../database/migrations/create_suspicious_patterns_table.php')->up();
    Route::middleware('web')->get('/missing', fn () => PageViewRecorder::record('web.error.index'));

    $this->get('/missing?attemptedUrl=/wp-login.php');
    $this->get('/page?wp-login');
    expect(PageView::suspicious()->count())->toBe(0);

    config(['y-site-kit.modules' => ['page-views', 'threats']]);
    $this->get('/missing?attemptedUrl=/wp-login.php');
    $this->get('/page?wp-login');

    expect(PageView::suspicious()->count())->toBe(1)->and(PageView::real()->count())->toBe(2);
});

it('counts the error page as an error, not a person', function () {
    PageView::create(['page_key' => 'web.error.index', 'attempted_url' => '/missing']);
    PageView::create(['page_key' => 'web.page']);

    expect(PageView::errors()->count())->toBe(1)->and(PageView::humans()->count())->toBe(1);
});

it('takes a user without is_superadmin as a visitor, also in strict mode', function () {
    $user = (new User)->forceFill(['email' => 'x@example.test']);
    $user->exists = true;
    Model::preventAccessingMissingAttributes();

    try {
        expect(StaffVisits::isStaffUser($user))->toBeFalse();
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }

    expect(StaffVisits::isStaffUser($user))->toBeFalse();
});

it('marks an attack probe however the visit is stored', function () {
    (require __DIR__.'/../../database/migrations/create_suspicious_patterns_table.php')->up();
    config(['y-site-kit.modules' => ['page-views', 'threats']]);

    PageView::create(['page_key' => 'web.error.index', 'attempted_url' => '/.env']);
    PageView::create(['page_key' => 'web.page', 'url' => '/']);
    PageView::create(['page_key' => 'web.page', 'url' => '/given', 'is_suspicious' => true]);

    expect(PageView::suspicious()->count())->toBe(2);
});

// MaxMind's test file (github.com/maxmind/MaxMind-DB, test-data, CC BY-SA 4.0) - the same format as DB-IP's.
const COUNTRY_FIXTURE = __DIR__.'/../Fixtures/GeoIP2-Country-Test.mmdb';

it('keeps the visit\'s country from its IP, when the site has turned it on', function () {
    config(['y-site-kit.page_views.country' => true, 'y-site-kit.page_views.country_file' => COUNTRY_FIXTURE]);

    $this->withServerVariables(['REMOTE_ADDR' => '89.160.20.112'])->get('/page');
    $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.5'])->get('/page');

    expect(PageView::orderBy('id')->pluck('country')->all())->toBe(['SE', null]);
});

it('leaves the country out when it is off or the file is missing', function () {
    expect(VisitCountry::of('89.160.20.112'))->toBeNull();

    config(['y-site-kit.page_views.country' => true, 'y-site-kit.page_views.country_file' => '/nowhere/x.mmdb']);
    expect(VisitCountry::of('89.160.20.112'))->toBeNull();
});

it('downloads the country file and fills in older visits', function () {
    $file = sys_get_temp_dir().'/y-site-kit-geo-'.getmypid().'/country.mmdb';
    config(['y-site-kit.page_views.country' => true, 'y-site-kit.page_views.country_file' => $file]);
    Http::fake([
        'download.db-ip.com/free/dbip-country-lite-'.now()->format('Y-m').'.mmdb.gz' => Http::response(gzencode(file_get_contents(COUNTRY_FIXTURE))),
    ]);
    PageView::forceCreate(['ip' => '81.2.69.160', 'page_key' => 'web.page']);

    expect(Artisan::call('page-views:geo-update'))->toBe(0)
        ->and(is_file($file))->toBeTrue()
        ->and(Artisan::call('page-views:fill-countries'))->toBe(0)
        ->and(PageView::value('country'))->toBe('GB');

    @unlink($file);
    @rmdir(dirname($file));
});

function visitAt(string $at, array $attributes = []): PageView
{
    return PageView::forceCreate(['ip' => '81.2.69.1', 'page_key' => 'web.page', 'device_type' => 'desktop', 'is_suspicious' => false, 'created_at' => $at, 'updated_at' => $at, ...$attributes]);
}

it('reads the filters from the address and leaves out what is not a choice', function () {
    config(['y-site-kit.page_views.country' => true]);
    visitAt('2026-12-01 10:00');
    $request = Request::create('/', 'GET', ['obdobie' => '7', 'zariadenie' => 'mobile', 'stranka' => 'web.page', 'krajina' => 'sk']);

    expect(VisitFilters::fromRequest($request)->toArray())->toBe(['period' => '7', 'device' => 'mobile', 'page' => 'web.page', 'country' => 'SK'])
        ->and(VisitFilters::fromRequest($request)->query())->toBe(['obdobie' => '7', 'zariadenie' => 'mobile', 'stranka' => 'web.page', 'krajina' => 'SK'])
        ->and(VisitFilters::fromRequest(Request::create('/', 'GET', ['obdobie' => 'x', 'zariadenie' => 'fridge', 'stranka' => 'web.none']), defaultPeriod: '30')->toArray())
        ->toBe(['period' => '30', 'device' => '', 'page' => '', 'country' => '']);

    // A site may rename them; the country only when the site keeps countries.
    config(['y-site-kit.page_views.filters' => ['query' => ['period' => 'period'], 'periods' => ['7d' => '7d']], 'y-site-kit.page_views.country' => false]);
    expect(VisitFilters::fromRequest(Request::create('/', 'GET', ['period' => '7d', 'krajina' => 'SK']))->toArray())
        ->toBe(['period' => '7d', 'device' => '', 'page' => '', 'country' => '']);
});

it('offers the periods with the months back to the first visit, and the devices, pages and countries', function () {
    $this->travelTo('2026-12-15 12:00');
    config(['y-site-kit.page_views.country' => true]);
    visitAt('2026-10-03 10:00', ['country' => 'CZ', 'page_key' => 'web.b']);
    visitAt('2026-12-01 10:00', ['country' => 'SK']);
    app()->setLocale('sk');

    expect(VisitFilters::periods())->toBe([
        'dnes' => 'Dnes', 7 => 'Posledných 7 dní', 30 => 'Posledných 30 dní', 'rok' => 'Posledný rok',
        '2026-12' => 'december 2026', '2026-11' => 'november 2026', '2026-10' => 'október 2026',
    ])
        ->and(array_keys(VisitFilters::periods(withToday: false, withMonths: false)))->toBe([7, 30, 'rok'])
        ->and(VisitFilters::devices())->toBe(['desktop' => 'Počítač', 'mobile' => 'Mobil', 'tablet' => 'Tablet'])
        ->and(VisitFilters::pages(fn (string $key) => $key === 'web.b' ? 'Bé' : null))->toBe(['web.b' => 'Bé', 'web.page' => 'web.page'])
        ->and(array_keys(VisitFilters::countries()))->toBe(['CZ', 'SK'])
        ->and(VisitFilters::options(['a' => 'A']))->toBe([['value' => 'a', 'label' => 'A']]);
});

it('narrows the visits to whole days of the period, the device, the page and the country', function () {
    $this->travelTo('2026-12-15 12:00');
    config(['y-site-kit.page_views.country' => true]);
    visitAt('2026-12-15 00:10');
    visitAt('2026-12-09 00:10', ['device_type' => 'mobile']);
    visitAt('2026-12-08 23:50', ['country' => 'CZ']);
    visitAt('2026-11-20 10:00', ['page_key' => 'web.other']);

    $count = fn (array $filters) => (new VisitFilters(...$filters))->apply(PageView::query()->real())->count();

    expect($count(['period' => 'dnes']))->toBe(1)
        ->and($count(['period' => '7']))->toBe(2)
        ->and($count(['period' => '30']))->toBe(4)
        ->and($count(['period' => '2026-11']))->toBe(1)
        ->and($count(['device' => 'mobile']))->toBe(1)
        ->and($count(['page' => 'web.other']))->toBe(1)
        ->and($count(['country' => 'CZ']))->toBe(1)
        ->and((new VisitFilters('dnes', 'mobile'))->apply(PageView::query(), withPeriod: false)->count())->toBe(1)
        ->and((new VisitFilters('7', 'mobile', 'web.page', 'CZ'))->activeCount())->toBe(3);
});

it('charts the period per day, the year per month, the empty ones too', function () {
    $this->travelTo('2026-12-15 12:00');
    app()->setLocale('sk');
    visitAt('2026-12-15 08:00');
    visitAt('2026-12-15 09:00');
    visitAt('2026-12-14 09:00', ['ip' => '81.2.69.2']);
    visitAt('2026-02-10 09:00');

    $week = VisitFilters::chart(PageView::query()->real(), '7');
    $year = VisitFilters::chart(PageView::query()->real(), 'rok');

    expect($week)->toHaveCount(7)
        ->and($week[0])->toBe(['date' => '2026-12-09', 'label' => '9', 'title' => '9. 12. 2026', 'views' => 0, 'visitors' => 0])
        ->and($week[6])->toMatchArray(['date' => '2026-12-15', 'views' => 2, 'visitors' => 1])
        ->and($year)->toHaveCount(12)
        ->and($year[0])->toMatchArray(['date' => '2026-01', 'views' => 0])
        ->and($year[1])->toMatchArray(['date' => '2026-02', 'views' => 1])
        ->and($year[11])->toMatchArray(['date' => '2026-12', 'title' => 'december 2026', 'views' => 3, 'visitors' => 2])
        ->and(VisitFilters::chart(PageView::query()->real(), '2026-12'))->toHaveCount(15);
});

it('marks a visit without a browser language as a robot', function () {
    // The test client sends one by default (Symfony's "en-us,en;q=0.5").
    $this->withHeaders(['User-Agent' => DESKTOP_CHROME, 'Accept-Language' => ''])->get('/page');

    expect(PageView::value('robot'))->toBe('No language')
        ->and(PageView::real()->count())->toBe(0);
});

it('does not count the sign-in pages', function () {
    Route::middleware('web')->get('/login', fn () => PageViewRecorder::record('auth.login'));
    $this->withHeaders(['User-Agent' => DESKTOP_CHROME, 'Accept-Language' => 'sk'])->get('/login');
    PageView::forceCreate(['page_key' => 'auth.login', 'ip' => '1.2.3.4']);
    PageView::forceCreate(['page_key' => 'web.page', 'ip' => '1.2.3.4']);

    expect(PageView::count())->toBe(2)
        ->and(PageView::real()->pluck('page_key')->all())->toBe(['web.page']);
});

it('marks an address that opens many pages within a minute as a crawler, from then on', function () {
    config(['y-site-kit.page_views.crawler_pages' => 3]);
    Cache::flush();
    foreach (['a', 'b'] as $page) {
        Route::middleware('web')->get("/p-{$page}", fn () => PageViewRecorder::record("web.{$page}"));
    }
    Route::middleware('web')->get('/p-c', fn () => PageViewRecorder::record('web.c'));
    $headers = ['User-Agent' => DESKTOP_CHROME, 'Accept-Language' => 'sk'];

    $this->withHeaders($headers)->get('/p-a');
    $this->withHeaders($headers)->get('/p-b');
    expect(PageView::whereNull('robot')->count())->toBe(2);

    $this->withHeaders($headers)->get('/p-c');
    $this->withHeaders($headers)->get('/page');

    expect(PageView::where('robot', 'Crawler')->count())->toBe(4);
});

it('marks the stored visits again by the robot rules', function () {
    config(['y-site-kit.page_views.crawler_pages' => 3]);
    $at = now()->subDay();
    foreach (['web.a', 'web.b', 'web.c'] as $i => $page) {
        PageView::forceCreate(['page_key' => $page, 'ip' => '9.9.9.9', 'accept_language' => 'en', 'created_at' => $at->copy()->addSeconds($i * 5)]);
    }
    PageView::forceCreate(['page_key' => 'web.a', 'ip' => '8.8.8.8', 'accept_language' => 'sk']);
    PageView::forceCreate(['page_key' => 'web.b', 'ip' => '8.8.8.8', 'accept_language' => 'sk', 'created_at' => now()->addMinutes(5)]);
    PageView::forceCreate(['page_key' => 'web.a', 'ip' => '7.7.7.7']);

    expect(Artisan::call('page-views:mark-bots'))->toBe(0)
        ->and(PageView::where('robot', 'Crawler')->count())->toBe(3)
        ->and(PageView::where('robot', 'No language')->count())->toBe(1)
        ->and(PageView::whereNull('robot')->count())->toBe(2);
});
