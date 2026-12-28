<?php

use Illuminate\Support\Facades\Http;
use YSiteKit\Errors\ErrorLog;
use YSiteKit\Performance\HttpCalls;

beforeEach(function () {
    $this->loadLaravelMigrations();
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    $this->withoutDefer();
    config(['y-site-kit.modules' => ['errors'], 'y-site-kit.errors.mail' => false]);
    @unlink(config('y-site-kit.scheduler.state_path').'/http-calls.json');
});

it('lists outgoing calls per service, without the query string', function () {
    Http::fake(['api.example.test/*' => Http::response('ok'), 'other.example.test/*' => Http::response('', 503)]);

    Http::get('https://api.example.test/matches?token=secret');
    Http::get('https://api.example.test/teams');
    Http::post('https://other.example.test/hook');

    $rows = HttpCalls::byHost()->keyBy('host');
    expect($rows['api.example.test']['calls'])->toBe(2)
        ->and($rows['api.example.test']['failed'])->toBe(0)
        ->and($rows['other.example.test']['failed'])->toBe(1)
        ->and($rows['other.example.test']['lastStatus'])->toBe(503)
        ->and($rows['other.example.test']['lastPath'])->toBe('POST /hook')
        ->and(file_get_contents(config('y-site-kit.scheduler.state_path').'/http-calls.json'))->not->toContain('secret');
});

it('reports a service whose last calls all failed, and lists nothing done quietly', function () {
    config(['y-site-kit.http.alert_failures' => 3]);
    Http::fake(['down.example.test/*' => Http::failedConnection(), 'links.example.test/*' => Http::response('')]);

    foreach (range(1, 2) as $try) {
        rescue(fn () => Http::get('https://down.example.test/x'), report: false);
    }
    expect(ErrorLog::count())->toBe(0);
    rescue(fn () => Http::get('https://down.example.test/x'), report: false);

    expect(ErrorLog::sole()->message)->toBe('down.example.test: the last 3 calls failed (no answer)')
        ->and(HttpCalls::byHost()->firstWhere('host', 'down.example.test')['failingInRow'])->toBe(3);

    HttpCalls::quietly(fn () => Http::get('https://links.example.test/page'));
    expect(HttpCalls::byHost()->pluck('host'))->not->toContain('links.example.test');
});
