<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use YSiteKit\PageViews\PageView;
use YSiteKit\PageViews\PageViewRecorder;
use YSiteKit\PageViews\StaffVisits;

const DESKTOP_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';
const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

beforeEach(function () {
    $this->loadLaravelMigrations();
    Schema::create('page_views', function (Blueprint $table) {
        $table->id();
        foreach (['session_id', 'page_key', 'method', 'ip', 'referrer', 'accept_language', 'device_type', 'browser', 'browser_version', 'platform', 'platform_version', 'robot', 'status'] as $column) {
            $table->string($column)->nullable();
        }
        $table->foreignId('user_id')->nullable();
        $table->text('url')->nullable();
        $table->text('attempted_url')->nullable();
        $table->text('user_agent')->nullable();
        $table->boolean('is_suspicious')->default(false);
        $table->boolean('is_team')->default(false);
        $table->timestamps();
    });
    $this->withoutDefer();
    config(['y-site-kit.modules' => ['page-views'], 'y-site-kit.page_views.enabled' => true]);
    StaffVisits::staffUsing(fn ($user) => $user->email === 'staff@example.test');

    Route::middleware('web')->group(function () {
        Route::get('/page', fn () => PageViewRecorder::record('web.page'))->name('web.page');
        Route::get('/admin', fn () => PageViewRecorder::record('admin.home'))->name('admin.home');
    });
});

afterEach(function () {
    StaffVisits::staffUsing(null);
    PageViewRecorder::suspiciousUsing(null);
});

function user(string $email): User
{
    return User::forceCreate(['name' => 'X', 'email' => $email, 'password' => 'x']);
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

it('leaves out a staff user and marks the device for good', function () {
    $response = $this->actingAs(user('staff@example.test'))->get('/admin');
    $response->assertCookie(StaffVisits::COOKIE);

    $this->actingAs(user('visitor@example.test'))->get('/page');
    auth()->logout();
    // Signed out on the staff's device (withCookie stays for later requests).
    $this->withCookie(StaffVisits::COOKIE, '1')->get('/page');

    expect(PageView::sole()->user_id)->not->toBeNull();
});

it('stores the staff visits flagged with keep_staff, out of real()', function () {
    config(['y-site-kit.page_views.keep_staff' => true]);

    $this->actingAs(user('staff@example.test'))->get('/page');
    auth()->logout();
    $this->get('/page');

    expect(PageView::count())->toBe(2)
        ->and(PageView::where('is_team', true)->count())->toBe(1)
        ->and(PageView::real()->count())->toBe(1);
});

it('leaves out a staff user\'s network for a day only with the network option', function (bool $network, int $counted) {
    config(['y-site-kit.page_views.network' => $network]);

    $this->actingAs(user('staff@example.test'))->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get('/page');
    auth()->logout();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get('/page');

    expect(PageView::count())->toBe($counted);
})->with([
    'off' => [false, 1],
    'on' => [true, 0],
]);

it('takes a private address as no network', function () {
    $request = Request::create('/', server: ['REMOTE_ADDR' => '10.0.0.5']);

    expect(StaffVisits::network($request))->toBeNull()
        ->and(StaffVisits::network(Request::create('/', server: ['REMOTE_ADDR' => '2001:db8:1:2:3:4:5:6'])))->toBe('20010db800010002');
});

it('asks the site whether a visit is an attack probe', function () {
    PageViewRecorder::suspiciousUsing(fn (array $data, string $pageKey) => str_contains($data['url'], 'wp-login'));

    $this->get('/page?wp-login');
    $this->get('/page');

    expect(PageView::suspicious()->count())->toBe(1)->and(PageView::real()->count())->toBe(1);
});

it('counts the error page as an error, not a person', function () {
    PageView::create(['page_key' => 'web.error.index', 'attempted_url' => '/missing']);
    PageView::create(['page_key' => 'web.page']);

    expect(PageView::errors()->count())->toBe(1)->and(PageView::humans()->count())->toBe(1);
});
