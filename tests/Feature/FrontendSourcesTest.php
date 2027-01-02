<?php

use Illuminate\Support\Facades\File;
use YSiteKit\Frontend\FrontendSources;
use YSiteKit\SiteFeatures;

// A site whose shared frontend is the y-ui-kit package (node_modules/y-ui-kit).
beforeEach(function () {
    $this->site = sys_get_temp_dir().'/y-ui-kit-site-'.bin2hex(random_bytes(4));
    $this->basePath = app()->basePath();
    File::ensureDirectoryExists($this->site.'/resources/scripts/pages');
    File::ensureDirectoryExists($this->site.'/node_modules/y-ui-kit/scripts/components/features/UiEditable');
    File::put($this->site.'/node_modules/y-ui-kit/scripts/components/features/UiEditable/UiEditableText.vue', '<template />');
    File::ensureDirectoryExists($this->site.'/node_modules/y-ui-kit/scripts/components/ui');
    File::put($this->site.'/node_modules/y-ui-kit/scripts/components/ui/YButton.vue', '<template />');
    File::put($this->site.'/package.json', '{}');
    app()->setBasePath($this->site);
});

afterEach(function () {
    app()->setBasePath($this->basePath);
    File::deleteDirectory($this->site);
});

function excludeInSite(array $globs): void
{
    File::put(base_path('package.json'), json_encode(['y-ui-kit' => ['exclude' => $globs]]));
}

it('finds a file or folder in the site or in the package', function () {
    expect(FrontendSources::has('resources/scripts/components/ui/YButton.vue'))->toBeTrue()
        ->and(FrontendSources::has('resources/scripts/components/features/UiEditable'))->toBeTrue()
        ->and(FrontendSources::has('resources/scripts/pages'))->toBeTrue()
        ->and(FrontendSources::has('resources/scripts/components/ui/YMissing.vue'))->toBeFalse()
        ->and(FrontendSources::scriptDirs())->toBe([resource_path('scripts'), base_path('node_modules/y-ui-kit/scripts')]);
});

it("leaves out the package's files the site excludes", function () {
    excludeInSite(['resources/scripts/components/features/UiEditable/**']);

    expect(FrontendSources::has('resources/scripts/components/features/UiEditable'))->toBeFalse()
        ->and(FrontendSources::has('resources/scripts/components/ui/YButton.vue'))->toBeTrue()
        ->and(FrontendSources::isShadowed(base_path('node_modules/y-ui-kit/scripts/components/features/UiEditable/UiEditableText.vue')))->toBeTrue()
        ->and(FrontendSources::isShadowed(base_path('node_modules/y-ui-kit/scripts/components/ui/YButton.vue')))->toBeFalse();
});

it("reads a package file by its path in the site, and the site's own copy wins", function () {
    $file = base_path('node_modules/y-ui-kit/scripts/components/ui/YButton.vue');
    expect(FrontendSources::sitePath($file))->toBe('resources/scripts/components/ui/YButton.vue')
        ->and(FrontendSources::sitePath(base_path('app/Models/User.php')))->toBeNull();

    File::ensureDirectoryExists(resource_path('scripts/components/ui'));
    File::put(resource_path('scripts/components/ui/YButton.vue'), '<template />');

    expect(FrontendSources::isShadowed($file))->toBeTrue();
});

it('counts click-to-edit where the package brings it, not where the site excludes it', function () {
    expect(SiteFeatures::list())->toContain('CTE');

    excludeInSite(['resources/scripts/components/features/UiEditable/**']);

    expect(SiteFeatures::list())->not->toContain('CTE');
});

it('counts click-to-edit in a site without the package by its own folder, as before', function () {
    File::deleteDirectory(base_path('node_modules'));
    expect(SiteFeatures::list())->not->toContain('CTE');

    File::ensureDirectoryExists(resource_path('scripts/components/features/UiEditable'));
    expect(SiteFeatures::list())->toContain('CTE');
});
