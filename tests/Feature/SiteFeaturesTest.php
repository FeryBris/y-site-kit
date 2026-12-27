<?php

use Illuminate\Support\Facades\Route;
use YSiteKit\SiteFeatures;

beforeEach(function () {
    Route::get('/admin/page-views', fn () => 'ok')->name('admin.page-views.index');
    Route::get('/admin/errors', fn () => 'ok')->name('admin.errors.index');
    Route::getRoutes()->refreshNameLookups();
});

it('reports the features found in the routes', function () {
    expect(SiteFeatures::list())->toContain('PV', 'ERR', 'HLT');
});

it('leaves out a feature switched off in config/features.php', function () {
    config(['features' => ['page_views' => false, 'error_monitoring' => true]]);

    expect(SiteFeatures::list())->not->toContain('PV')
        ->and(SiteFeatures::list())->toContain('ERR', 'HLT');
});
