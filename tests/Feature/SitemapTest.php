<?php

use Illuminate\Support\Facades\Storage;
use YSiteKit\Sitemap\Sitemap;

beforeEach(fn () => Storage::fake('public'));

it('writes a sitemap per kind and an index of the ones with URLs', function () {
    Storage::disk('public')->put('sitemaps/sitemap-events-cs.xml', 'old');

    $index = Sitemap::write('https://example.test/', [
        'main' => [['loc' => 'https://example.test/', 'priority' => '1.0']],
        'articles' => [['loc' => 'https://example.test/clanky/a&b', 'lastmod' => '2026-12-01T10:00:00+00:00', 'image' => '/storage/a.jpg']],
        'events' => [],
    ], '-cs');

    expect($index)->toBe('https://example.test/sitemaps/sitemap-index-cs.xml')
        ->and(Sitemap::indexUrl('https://example.test', '-cs'))->toBe($index);

    $disk = Storage::disk('public');
    expect($disk->exists('sitemaps/sitemap-events-cs.xml'))->toBeFalse()
        ->and($disk->get('sitemaps/sitemap-main-cs.xml'))->toContain('<loc>https://example.test/</loc><priority>1.0</priority>')
        ->not->toContain('xmlns:image');

    $articles = $disk->get('sitemaps/sitemap-articles-cs.xml');
    expect($articles)->toContain('xmlns:image')
        ->toContain('<loc>https://example.test/clanky/a&amp;b</loc>')
        ->toContain('<image:loc>https://example.test/storage/a.jpg</image:loc>');

    $xml = $disk->get('sitemaps/sitemap-index-cs.xml');
    expect($xml)->toContain('sitemap-main-cs.xml')->toContain('sitemap-articles-cs.xml')->not->toContain('sitemap-events');
    expect(simplexml_load_string($xml))->not->toBeFalse()
        ->and(simplexml_load_string($articles))->not->toBeFalse();
});

it('prunes the sitemaps no set wrote', function () {
    Storage::disk('public')->put('sitemaps/sitemap-articles.xml', 'old');
    Storage::disk('public')->put('sitemaps/sitemap-main-cs.xml', 'old');
    Storage::disk('public')->put('sitemaps/notes.txt', 'keep');

    $sets = ['main' => [['loc' => 'https://example.test/']], 'news' => null];
    Sitemap::write('https://example.test', $sets);
    Sitemap::prune(Sitemap::files($sets));

    expect(Storage::disk('public')->files('sitemaps'))->toEqualCanonicalizing([
        'sitemaps/sitemap-main.xml', 'sitemaps/sitemap-index.xml', 'sitemaps/notes.txt',
    ]);
});
