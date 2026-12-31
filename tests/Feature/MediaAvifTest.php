<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use YSiteKit\Media\Avif;
use YSiteKit\Media\MediaFile;
use YSiteKit\Media\MediaFileService;
use YSiteKit\Media\PruneMediaOrphans;
use YSiteKit\SiteCheck\ServerChecks;

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    config(['y-site-kit.modules' => ['media'], 'queue.default' => 'sync']);
    Storage::fake('public');
    Avif::flush();
});

afterEach(fn () => Avif::flush());

function avifUpload(): MediaFile
{
    return app(MediaFileService::class)->upload(UploadedFile::fake()->image('Leto.jpg', 1600, 900))->fresh();
}

it('makes no AVIF copies while media.avif is off', function () {
    $image = avifUpload();

    expect(collect($image->variants)->pluck('avif')->filter()->all())->toBe([])
        ->and($image->pictureSources())->toHaveCount(1)
        ->and($image->pictureSources()[0]['type'])->toBe('image/webp')
        ->and($image->variantAvifUrl('small'))->toBeNull();
});

it('makes an AVIF copy of each srcset size and lists it first in the picture sources', function () {
    config(['y-site-kit.media.avif' => true]);

    $image = avifUpload();

    foreach (['small', 'medium', 'large'] as $name) {
        expect($image->variants[$name]['avif']['path'])->toEndWith('.avif')->toStartWith('media/variants/leto/')
            ->and($image->variants[$name]['avif']['sha256'])->toHaveLength(64);
        Storage::disk('public')->assertExists($image->variants[$name]['avif']['path']);
    }

    $sources = $image->pictureSources();

    expect($image->variants['thumbnail'])->not->toHaveKey('avif')
        ->and($image->variants['preview'])->not->toHaveKey('avif')
        ->and(array_column($sources, 'type'))->toBe(['image/avif', 'image/webp'])
        ->and($sources[0]['srcset'])->toContain('.avif?v=')->toContain(' 400w, ')->toEndWith(' 1600w')
        ->and($sources[1]['srcset'])->toContain('.webp?v=')
        // The existing fields stay as they were.
        ->and($image->responsiveImage()['srcset'])->not->toContain('.avif')
        ->and($image->responsiveImage()['sources'])->toBe($sources)
        ->and($image->variantAvifUrl('medium'))->toContain('.avif');

    $avifPaths = collect($image->variants)->pluck('avif.path')->filter()->values();
    app(MediaFileService::class)->delete($image);

    $avifPaths->each(fn (string $path) => Storage::disk('public')->assertMissing($path));
})->skip(fn () => ! Avif::supported(), 'The image library here cannot write AVIF.');

it('takes the variants and the quality from the config', function () {
    config(['y-site-kit.media.avif' => true, 'y-site-kit.media.avif_variants' => ['large'], 'y-site-kit.media.avif_quality' => 40]);

    $image = avifUpload();

    expect($image->variants['large'])->toHaveKey('avif')
        ->and($image->variants['small'])->not->toHaveKey('avif')
        ->and(Avif::quality(['quality' => 90]))->toBe(40);
})->skip(fn () => ! Avif::supported(), 'The image library here cannot write AVIF.');

it('skips the copies quietly when the server cannot write AVIF, and the site check says so', function () {
    config(['y-site-kit.media.avif' => true]);
    Avif::flush(false);
    app()->setLocale('en');

    $image = avifUpload();
    $check = collect((new ServerChecks)->run())->firstWhere('label', 'AVIF images');

    expect($image->variants['small'])->not->toHaveKey('avif')
        ->and($image->pictureSources())->toHaveCount(1)
        ->and($check['status'])->toBe('warning')
        ->and($check['detail'])->toContain("can't write AVIF");
});

it('leaves the AVIF line out of the site check unless the site wants AVIF', function () {
    app()->setLocale('en');

    expect(collect((new ServerChecks)->run())->firstWhere('label', 'AVIF images'))->toBeNull();
});

it('backfills the missing AVIF copies and keeps them out of the orphans', function () {
    $image = avifUpload();
    config(['y-site-kit.media.avif' => true]);

    $this->artisan('media:backfill-variants')->assertSuccessful();

    $image->refresh();
    $this->travel(2)->days();
    expect($image->variants['small'])->toHaveKey('avif')
        ->and($image->variants['thumbnail'])->not->toHaveKey('avif')
        ->and(PruneMediaOrphans::find())->toBe([]);

    $this->artisan('media:backfill-variants')->expectsOutputToContain('Nothing to do')->assertSuccessful();
})->skip(fn () => ! Avif::supported(), 'The image library here cannot write AVIF.');
