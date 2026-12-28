<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use YSiteKit\Performance\SlowLog;
use YSiteKit\Performance\SlowRequests;

beforeEach(function () {
    config(['y-site-kit.modules' => ['errors']]);
    @unlink(config('y-site-kit.scheduler.state_path').'/slow-log.json');
});

it('lists slow requests by route, longest first, without the query string', function () {
    config(['y-site-kit.slow.request_ms' => 1]);
    Route::middleware(SlowRequests::class)->get('/slow/{id}', function () {
        usleep(5000);

        return 'ok';
    })->name('web.slow');

    $this->get('/slow/1?key=secret')->assertOk();
    $this->travel(1)->seconds();
    $this->get('/slow/2')->assertOk();

    $rows = SlowLog::byKey(SlowLog::REQUEST);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['key'])->toBe('GET web.slow')
        ->and($rows[0]['count'])->toBe(2)
        ->and($rows[0]['page'])->toBe('/slow/2')
        ->and($rows[0]['maxMs'])->toBeGreaterThanOrEqual(5)
        ->and(file_get_contents(config('y-site-kit.scheduler.state_path').'/slow-log.json'))->not->toContain('secret');
});

it('lists a slow query\'s SQL without its values, and nothing under the limit or with the module off', function () {
    event(new QueryExecuted('select * from users where email = ?', ['secret@example.test'], 2000.0, DB::connection()));
    event(new QueryExecuted('select 1', [], 10.0, DB::connection()));
    config(['y-site-kit.modules' => []]);
    event(new QueryExecuted('select 2', [], 5000.0, DB::connection()));

    $rows = SlowLog::byKey(SlowLog::QUERY);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['key'])->toBe('select * from users where email = ?')
        ->and($rows[0]['maxMs'])->toBe(2000)
        ->and(file_get_contents(config('y-site-kit.scheduler.state_path').'/slow-log.json'))->not->toContain('secret@example.test');
});
