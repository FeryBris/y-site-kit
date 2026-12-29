<?php

use YSiteKit\KitConfig;
use YSiteKit\YSiteKitServiceProvider;

it('keeps the kit\'s nested defaults a site\'s module settings leave out', function () {
    // A site's config/y-site-kit.php, as Laravel loads it before the kit's provider.
    config()->set('y-site-kit', [
        'modules' => ['ui-texts', 'media'],
        'ui_texts' => ['cache_seconds' => 3600, 'routes' => ['files' => null]],
        'media' => ['folders' => ['images' => 'uploads/images']],
        'queue' => ['time_budget' => 25],
        'page_views' => ['enabled' => true, 'filters' => ['query' => ['period' => 'period']]],
    ]);

    KitConfig::apply(config());

    expect(config('y-site-kit.ui_texts.cache_seconds'))->toBe(3600)
        ->and(config('y-site-kit.ui_texts.pages'))->toBe('App\\Helpers\\PageInfoHelper::getPages')
        ->and(config('y-site-kit.ui_texts.lang_groups'))->toBe(['messages', 'validation-messages'])
        ->and(config('y-site-kit.ui_texts.routes.texts'))->toBe('admin.content.texts.store')
        ->and(config('y-site-kit.ui_texts.routes.files'))->toBeNull()
        ->and(config('y-site-kit.media.folders'))->toBe([
            'images' => 'uploads/images', 'files' => 'media/files', 'variants' => 'media/variants',
        ])
        ->and(config('y-site-kit.media.max_kb'))->toBe(20000)
        ->and(config('y-site-kit.queue.time_budget'))->toBe(25)
        ->and(config('y-site-kit.queue.wait_minutes'))->toBe(120)
        ->and(config('y-site-kit.page_views.enabled'))->toBeTrue()
        ->and(config('y-site-kit.page_views.error_page'))->toBe('web.error.index')
        ->and(config('y-site-kit.page_views.filters.query'))->toBe(['period' => 'period'])
        ->and(config('y-site-kit.page_views.filters.periods'))->toBe([])
        ->and(config('y-site-kit.search.per_provider'))->toBe(6);
});

it('takes a site\'s values, nulls, lists and empty arrays as they are', function () {
    $merged = KitConfig::merge(
        [
            'modules' => [],
            'media' => [
                'extensions' => ['jpg', 'png', 'pdf'],
                'variants' => null,
                'folders' => ['images' => 'a', 'files' => 'b'],
                'share' => null,
                'usage' => [],
            ],
            'ui_texts' => ['pages' => 'Pages::all', 'routes' => ['texts' => 'x', 'files' => 'y']],
        ],
        [
            'modules' => ['media'],
            'media' => [
                'extensions' => ['jpg'],
                'variants' => ['thumb' => ['width' => 100]],
                'folders' => [],
                'share' => ['width' => 600],
                'usage' => ['App\\Media\\Usage'],
            ],
            'ui_texts' => ['pages' => null, 'routes' => []],
        ],
    );

    expect($merged)->toBe([
        'modules' => ['media'],
        'media' => [
            'extensions' => ['jpg'],
            'variants' => ['thumb' => ['width' => 100]],
            'folders' => [],
            'share' => ['width' => 600],
            'usage' => ['App\\Media\\Usage'],
        ],
        'ui_texts' => ['pages' => null, 'routes' => []],
    ]);
});

it('lays the site\'s settings over the kit\'s as the provider registers', function () {
    config()->set('y-site-kit', ['ui_texts' => ['cache_seconds' => 60]]);

    (new YSiteKitServiceProvider(app()))->register();

    expect(config('y-site-kit.ui_texts.cache_seconds'))->toBe(60)
        ->and(config('y-site-kit.ui_texts.pages'))->toBe('App\\Helpers\\PageInfoHelper::getPages')
        ->and(config('y-site-kit.queue.wait_minutes'))->toBe(120)
        ->and(config('y-site-kit.modules'))->toBe([]);
});
