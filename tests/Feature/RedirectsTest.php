<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Redirects\Redirects;
use YSiteKit\Redirects\UrlRedirect;

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    config(['y-site-kit.modules' => ['redirects']]);
});

function redirectFor(string $path, int $status = 404, string $method = 'GET'): ?string
{
    return Redirects::respond(Request::create($path, $method), $status)?->getTargetUrl();
}

it('sends an old address to its new one and counts the use', function () {
    $redirect = UrlRedirect::create(['from_path' => '/o-nas/stary', 'to_url' => 'https://example.test/o-nas']);

    expect(redirectFor('/O-nas/stary/'))->toBe('https://example.test/o-nas');

    $redirect->refresh();
    expect($redirect->hits)->toBe(1)->and($redirect->last_hit_at)->not->toBeNull();
});

it('covers everything under a "/*" path, the longest one first', function () {
    UrlRedirect::create(['from_path' => '/blog/*', 'to_url' => 'https://example.test/clanky']);
    UrlRedirect::create(['from_path' => '/blog/2020/*', 'to_url' => 'https://example.test/archiv']);

    expect(redirectFor('/blog/2020/clanok'))->toBe('https://example.test/archiv')
        ->and(redirectFor('/blog/iny'))->toBe('https://example.test/clanky')
        ->and(redirectFor('/blog'))->toBe('https://example.test/clanky')
        ->and(redirectFor('/blogger'))->toBeNull();
});

it('prefers an exact path to a "/*" one', function () {
    UrlRedirect::create(['from_path' => '/a/*', 'to_url' => 'https://example.test/all']);
    UrlRedirect::create(['from_path' => '/a/b', 'to_url' => 'https://example.test/b']);

    expect(redirectFor('/a/b'))->toBe('https://example.test/b');
});

it('only answers a GET that would be a 404', function () {
    UrlRedirect::create(['from_path' => '/stary', 'to_url' => 'https://example.test/novy']);

    expect(redirectFor('/stary', 500))->toBeNull()
        ->and(redirectFor('/stary', 404, 'POST'))->toBeNull()
        ->and(redirectFor('/iny'))->toBeNull();
});

it('does nothing without the module', function () {
    UrlRedirect::create(['from_path' => '/stary', 'to_url' => 'https://example.test/novy']);
    config(['y-site-kit.modules' => []]);

    expect(redirectFor('/stary'))->toBeNull();
});

it('sees a changed redirect at once', function () {
    $redirect = UrlRedirect::create(['from_path' => '/stary', 'to_url' => 'https://example.test/novy']);
    expect(redirectFor('/stary'))->toBe('https://example.test/novy');

    $redirect->update(['to_url' => 'https://example.test/inak']);
    expect(redirectFor('/stary'))->toBe('https://example.test/inak');

    $redirect->delete();
    expect(redirectFor('/stary'))->toBeNull();
});

it('is no error of its own when the table is missing', function () {
    Schema::drop('url_redirects');

    expect(redirectFor('/stary'))->toBeNull();
});

it('normalizes paths the way they are stored', function () {
    expect(UrlRedirect::normalize('/O-nas/Nas-tim/'))->toBe('/o-nas/nas-tim')
        ->and(UrlRedirect::normalize('/'))->toBe('/')
        ->and(UrlRedirect::normalize('o%20nas'))->toBe('/o nas');
});
