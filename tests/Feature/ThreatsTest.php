<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use YSiteKit\PageViews\PageView;
use YSiteKit\Threats\SuspiciousPattern;

beforeEach(function () {
    Schema::create('page_views', function (Blueprint $table) {
        $table->id();
        $table->string('page_key')->nullable();
        $table->text('url')->nullable();
        $table->text('attempted_url')->nullable();
        $table->boolean('is_suspicious')->default(false);
        $table->timestamps();
    });
    (require __DIR__.'/../../database/migrations/create_suspicious_patterns_table.php')->up();
});

it('starts with the kit\'s list and adds only what is missing', function () {
    expect(SuspiciousPattern::count())->toBe(count(SuspiciousPattern::defaults()))
        ->and(SuspiciousPattern::seedDefaults())->toBe(0);

    SuspiciousPattern::where('pattern', '.env')->delete();
    SuspiciousPattern::where('pattern', 'wp-admin')->update(['pattern' => 'WP-ADMIN']);

    expect(SuspiciousPattern::seedDefaults())->toBe(1)
        ->and(SuspiciousPattern::where('pattern', 'wp-admin')->exists())->toBeFalse();
});

it('matches any case, in either address, and only active fragments', function () {
    expect(SuspiciousPattern::matches('/x', '/.ENV'))->toBeTrue()
        ->and(SuspiciousPattern::matches('/about', null))->toBeFalse();

    SuspiciousPattern::where('pattern', '.env')->first()->update(['is_active' => false]);

    expect(SuspiciousPattern::matches('/.env'))->toBeFalse();
});

it('takes only a missing page for a probe', function () {
    expect(SuspiciousPattern::isProbe(['page_key' => 'web.error.index', 'url' => '/chyba', 'attempted_url' => '/wp-admin']))->toBeTrue()
        ->and(SuspiciousPattern::isProbe(['page_key' => 'web.item', 'url' => '/wp-admin', 'attempted_url' => null]))->toBeFalse();
});

it('marks the stored visits again by the current list, missing pages only', function () {
    DB::table('page_views')->insert([
        ['page_key' => 'web.error.index', 'url' => null, 'attempted_url' => '/.env', 'is_suspicious' => false],
        ['page_key' => 'web.item', 'url' => '/backup-tips', 'attempted_url' => null, 'is_suspicious' => true],
        ['page_key' => 'web.error.index', 'url' => null, 'attempted_url' => '/about', 'is_suspicious' => true],
    ]);

    SuspiciousPattern::remark();

    expect(DB::table('page_views')->where('is_suspicious', true)->pluck('attempted_url')->all())->toBe(['/.env']);

    $env = SuspiciousPattern::where('pattern', '.env')->first();
    $backup = SuspiciousPattern::where('pattern', 'backup')->first();
    expect(SuspiciousPattern::hits([$env, $backup]))->toBe([$env->id => 1, $backup->id => 0]);
});

it('takes % and _ in a pattern literally', function () {
    DB::table('page_views')->insert([
        ['page_key' => 'web.error.index', 'url' => null, 'attempted_url' => '/clanky', 'is_suspicious' => false],
        ['page_key' => 'web.error.index', 'url' => null, 'attempted_url' => '/a_b%c', 'is_suspicious' => false],
    ]);
    SuspiciousPattern::query()->delete();
    SuspiciousPattern::create(['pattern' => 'a_b%c']);

    SuspiciousPattern::remark();

    expect(DB::table('page_views')->where('is_suspicious', true)->pluck('attempted_url')->all())->toBe(['/a_b%c']);
});

it('reads the site\'s visits table', function () {
    Schema::create('app_page_views', function (Blueprint $table) {
        $table->id();
        $table->string('page_key')->nullable();
        $table->text('url')->nullable();
        $table->text('attempted_url')->nullable();
        $table->boolean('is_suspicious')->default(false);
    });
    $model = new class extends PageView
    {
        protected $table = 'app_page_views';
    };
    config(['y-site-kit.page_views.model' => $model::class]);
    DB::table('app_page_views')->insert(['page_key' => 'web.error.index', 'attempted_url' => '/.git/config']);

    SuspiciousPattern::remark();

    expect(DB::table('app_page_views')->where('is_suspicious', true)->count())->toBe(1);
});
