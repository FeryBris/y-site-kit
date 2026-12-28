<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use YSiteKit\PageViews\PageView;
use YSiteKit\PageViews\PageViewRecorder;
use YSiteKit\PageViews\StaffVisits;
use YSiteKit\PageViews\VisitCountry;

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
