<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use YSiteKit\Languages\Language;
use YSiteKit\Media\MediaFile;
use YSiteKit\Media\MediaStatus;
use YSiteKit\Tests\Fixtures\TestIconRegistry;
use YSiteKit\Tests\Fixtures\TestLocales;
use YSiteKit\Tests\Fixtures\UiTextSeeders\LangUiTextSeeder;
use YSiteKit\UiTexts\FreshUiTexts;
use YSiteKit\UiTexts\JsonUiTexts;
use YSiteKit\UiTexts\UiCache;
use YSiteKit\UiTexts\UiFile;
use YSiteKit\UiTexts\UiIcon;
use YSiteKit\UiTexts\UiImage;
use YSiteKit\UiTexts\UiResources;
use YSiteKit\UiTexts\UiResourceService;
use YSiteKit\UiTexts\UiText;
use YSiteKit\UiTexts\UiTexts;

beforeEach(function () {
    $migrations = __DIR__.'/../../database/migrations';
    $this->loadMigrationsFrom($migrations);
    // ...and for FreshUiTexts' throwaway install.
    app('migrator')->path($migrations);

    TestLocales::$active = ['sk', 'cs'];
    config([
        'y-site-kit.modules' => ['ui-texts', 'media'],
        'y-site-kit.ui_texts.locales' => TestLocales::class,
        'y-site-kit.ui_texts.icon_registry' => TestIconRegistry::class,
        'y-site-kit.ui_texts.seeders_path' => __DIR__.'/../Fixtures/UiTextSeeders',
        'y-site-kit.ui_texts.seeders_namespace' => 'YSiteKit\\Tests\\Fixtures\\UiTextSeeders',
        'y-site-kit.ui_texts.pages' => fn () => ['web.home.index' => []],
        'cache.default' => 'array',
        'app.locale' => 'sk',
    ]);
    app()->useLangPath(__DIR__.'/../Fixtures/lang');
    app('translator')->setLoaded([]);
    Storage::fake('public');

    // The module's commands - registered at boot only while it's on.
    foreach (UiTexts::commands() as $command) {
        app(Kernel::class)->registerCommand(app($command));
    }
});

function uiText(string $context, string $key, string $value, string $language = 'sk', string $type = 'text'): UiText
{
    return UiText::create(compact('context', 'key', 'value', 'language', 'type'));
}

function uiMedia(array $attributes = []): MediaFile
{
    return MediaFile::create([
        'filename' => 'a.webp', 'original_name' => 'a.jpg', 'mime_type' => 'image/webp', 'extension' => 'webp',
        'path' => 'media/images/a.webp', 'size' => 10, 'original_sha256' => 'abc', 'status' => MediaStatus::Completed,
        'width' => 800, 'height' => 600,
        ...$attributes,
    ]);
}

it('gives a page its texts, the ui.* ones and the default language where a language has none', function () {
    uiText('page.home', 'title', 'Vitajte');
    uiText('page.home', 'title', 'Vítejte', 'cs');
    uiText('page.home', 'lead', 'Len po slovensky');
    uiText('page.home', 'intro', '<p>Úvod &amp; viac</p>', type: 'html');
    uiText('ui.footer', 'tagline', 'Spolu');
    uiText('page.contact', 'title', 'Kontakt');

    $page = app(UiResourceService::class)->getCached(['page.home'], 'cs');

    expect($page['texts'])->toBe([
        'page.home' => ['title' => 'Vítejte', 'lead' => 'Len po slovensky', 'intro' => '<p>Úvod & viac</p>'],
        'ui.footer' => ['tagline' => 'Spolu'],
    ])
        ->and($page['textHtml'])->toBe(['page.home' => ['intro' => true]])
        ->and(UiResources::texts(['page.contact']))->toBe(['page.contact' => ['title' => 'Kontakt']]);
});

it('gives images as a srcset and files as an address, through the media module\'s model', function () {
    $file = uiMedia();
    UiImage::create(['context' => 'page.home', 'key' => 'hero', 'media_file_id' => $file->id, 'recommended_width' => 1200]);
    UiImage::create(['context' => 'page.home', 'key' => 'empty']);
    UiFile::create(['context' => 'page.home', 'key' => 'program', 'media_file_id' => $file->id]);

    $page = app(UiResourceService::class)->getCached(['page.home'], 'sk');
    $image = UiImage::where('key', 'hero')->first();

    expect($page['images']['page.home']['hero'])->toMatchArray(['width' => 800, 'height' => 600])
        ->and($page['images']['page.home']['empty'])->toBeNull()
        ->and($page['files']['page.home']['program'])->toBe($file->url)
        ->and($image->mediaFile)->toBeInstanceOf(MediaFile::class)
        ->and($image->isTooSmall())->toBeTrue()
        ->and($image->effectiveRecommendedWidth())->toBe(1200);
});

it('gives the admin\'s icons through the site\'s icon registry, the same in every language', function () {
    UiIcon::create(['context' => 'page.home', 'key' => 'phone', 'name' => 'phone', 'weight' => 'bold']);
    UiIcon::create(['context' => 'ui.footer', 'key' => 'gone', 'name' => 'unknown', 'weight' => 'bold']);

    expect(app(UiResourceService::class)->getCached(['page.home'], 'cs')['icons'])->toBe([
        'page.home' => ['phone' => ['name' => 'phone', 'weight' => 'bold', 'svg' => '<svg>phone</svg>']],
    ]);

    config(['y-site-kit.ui_texts.icon_registry' => 'Missing\\Registry']);
    expect(UiResources::icons(['page.home']))->toBe([
        'page.home' => ['phone' => ['name' => 'phone', 'weight' => 'bold']],
        'ui.footer' => ['gone' => ['name' => 'unknown', 'weight' => 'bold']],
    ]);
});

it('refreshes the cached pages when a text, image or icon changes - other languages too when it is the default language\'s', function () {
    $text = uiText('page.home', 'only.sk', 'Pôvodný');
    $service = app(UiResourceService::class);

    expect($service->getCached(['page.home'], 'cs')['texts']['page.home']['only.sk'])->toBe('Pôvodný');
    $text->update(['value' => 'Nový']);
    expect($service->getCached(['page.home'], 'cs')['texts']['page.home']['only.sk'])->toBe('Nový');

    $footer = uiText('ui.footer', 'tagline', 'Spolu');
    expect($service->getCached(['page.contact'], 'sk')['texts']['ui.footer']['tagline'])->toBe('Spolu');
    $footer->delete();
    expect($service->getCached(['page.contact'], 'sk')['texts'])->not->toHaveKey('ui.footer');

    UiIcon::create(['context' => 'page.home', 'key' => 'phone', 'name' => 'phone', 'weight' => 'bold']);
    expect($service->getCached(['page.home'], 'cs')['icons'])->toHaveKey('page.home');
});

it('keeps a tag\'s entries until it is flushed', function () {
    expect(UiCache::remember(['a', 'b'], 'k', 60, fn () => 1))->toBe(1)
        ->and(UiCache::remember(['b', 'a'], 'k', 60, fn () => 2))->toBe(1);

    UiCache::flush('b');

    expect(UiCache::get(['a', 'b'], 'k'))->toBeNull()
        ->and(UiCache::remember(['a', 'b'], 'k', 60, fn () => 3))->toBe(3);
});

it('gives the edit-mode data: every language of a text, an image or file with the default language\'s row', function () {
    Route::post('/admin/texts', fn () => null)->name('admin.content.texts.store');
    app('router')->getRoutes()->refreshNameLookups();

    $sk = uiText('page.home', 'title', 'Vitajte');
    uiText('page.home', 'title', 'Vítejte', 'cs');
    $image = UiImage::create(['context' => 'page.home', 'key' => 'hero', 'media_file_id' => uiMedia()->id]);
    UiFile::create(['context' => 'ui.footer', 'key' => 'program']);
    $service = app(UiResourceService::class);

    $meta = $service->getTextMeta(['page.home'], 'sk')['page.home']['title'];
    expect($meta)->toMatchArray(['id' => $sk->id, 'type' => 'text', 'url' => url('/admin/texts'), 'historyUrl' => null, 'language' => 'sk'])
        ->and(collect($meta['translations'])->sortKeys()->all())->toBe(['cs' => ['value' => 'Vítejte', 'type' => 'text'], 'sk' => ['value' => 'Vitajte', 'type' => 'text']])
        ->and($service->getImageMeta(['page.home'], 'cs')['page.home']['hero'])->toMatchArray(['id' => $image->id, 'language' => 'sk'])
        ->and($service->getImageMeta(['page.home'], 'cs')['page.home']['hero']['mediaFile']['id'])->toBe($image->media_file_id)
        ->and($service->getFileMeta(['page.home'], 'cs')['ui.footer']['program']['mediaFile'])->toBeNull();
});

it('lets a lang.* text override the lang file, only with the module', function () {
    expect(__('messages.saved', [], 'sk'))->toBe('Uložené.');

    uiText('lang.messages', 'saved', 'Hotovo.');
    uiText('lang.messages', 'nested.deleted', '');
    app('translator')->setLoaded([]);

    expect(__('messages.saved', [], 'sk'))->toBe('Hotovo.')
        // An empty text keeps the file's.
        ->and(__('messages.nested.deleted', [], 'sk'))->toBe('Zmazané.');

    config(['y-site-kit.modules' => []]);
    app('translator')->setLoaded([]);
    expect(__('messages.saved', [], 'sk'))->toBe('Uložené.');
});

it('makes Lang::has() true for a lang.* override', function () {
    uiText('lang.messages', 'only_here', 'Len v databáze');
    app('translator')->setLoaded([]);

    expect(Lang::has('messages.only_here', 'sk'))->toBeTrue()
        ->and(Lang::has('messages.nowhere', 'sk'))->toBeFalse();
});

it('seeds the lang rows from the files - every language folder with the languages module, else app.locale', function () {
    config(['app.locale' => 'sk']);
    (new LangUiTextSeeder)->run();

    expect(UiText::where('context', 'lang.messages')->orderBy('key')->pluck('value', 'key')->all())
        ->toBe(['nested.deleted' => 'Zmazané.', 'saved' => 'Uložené.']);

    config(['y-site-kit.modules' => ['ui-texts', 'languages']]);
    (new LangUiTextSeeder)->run();

    expect(UiText::where('context', 'lang.messages')->distinct()->orderBy('language')->pluck('language')->all())->toBe(['cs', 'sk']);
});

it('reads a fresh install\'s texts from the seeders, leaving the real database alone', function () {
    $rows = (new FreshUiTexts)->load();

    expect($rows->map(fn ($row) => "{$row->context}.{$row->key}.{$row->language}")->all())->toBe([
        'lang.messages.nested.deleted.sk',
        'lang.messages.saved.sk',
        'page.home.intro.sk',
        'page.home.title.cs',
        'page.home.title.sk',
        'ui.footer.tagline.sk',
    ])
        ->and($rows->firstWhere('key', 'intro')->type)->toBe('html')
        ->and(UiText::count())->toBe(0)
        ->and(config('database.default'))->toBe('testing');
});

it('inserts the seeded texts the database lacks, never changing an edited one, and clears placeholders', function () {
    uiText('page.home', 'title', 'Upravené adminom');
    uiText('ui.footer', 'tagline', 'ui.footer | tagline');
    uiText('page.old', 'heading', 'heading');
    uiText('page.old', 'note', 'Napísané adminom');

    Artisan::call('ui-texts:sync', ['--dry-run' => true]);
    expect(UiText::count())->toBe(4);

    test()->artisan('ui-texts:sync')->assertSuccessful();

    $value = fn (string $context, string $key, string $language = 'sk') => UiText::where(compact('context', 'key', 'language'))->value('value');
    expect($value('page.home', 'title'))->toBe('Upravené adminom')
        ->and($value('page.home', 'title', 'cs'))->toBe('Vítejte')
        ->and($value('ui.footer', 'tagline'))->toBe('Spolu')
        ->and($value('page.old', 'heading'))->toBeNull()
        ->and($value('page.old', 'note'))->toBe('Napísané adminom');

    test()->artisan('ui-texts:sync')->expectsOutput('UI texts are in sync.');
});

it('replaces a bare-key placeholder with the seeded text', function () {
    uiText('ui.footer', 'tagline', 'tagline');

    test()->artisan('ui-texts:sync')->assertSuccessful();

    expect(UiText::where(['context' => 'ui.footer', 'key' => 'tagline'])->value('value'))->toBe('Spolu');
});

it('installs on the array cache and gives the site its cache store back', function () {
    Cache::setDefaultDriver('file');
    $during = null;
    Event::listen(MigrationsEnded::class, function () use (&$during) {
        $during = Cache::getDefaultDriver();
    });

    (new FreshUiTexts)->load();

    expect($during)->toBe('array')
        ->and(Cache::getDefaultDriver())->toBe('file');
});

it('keeps the throwaway install off the real disks and removes its folder', function () {
    config(['filesystems.disks.kit_local' => ['driver' => 'local', 'root' => $root = sys_get_temp_dir().'/ui-texts-real-'.bin2hex(random_bytes(4))]]);
    $seen = null;
    Event::listen(MigrationsEnded::class, function () use (&$seen) {
        $seen = config('filesystems.disks.kit_local.root');
        Storage::disk('kit_local')->put('fresh-probe.txt', 'x');
    });

    (new FreshUiTexts)->load();

    expect($seen)->not->toBeNull()->not->toBe($root)
        ->and(is_file($root.'/fresh-probe.txt'))->toBeFalse()
        ->and(is_dir(dirname((string) $seen)))->toBeFalse()
        ->and(config('filesystems.disks.kit_local.root'))->toBe($root);
});

it('reads the texts from JSON files when that is the source', function () {
    config(['y-site-kit.ui_texts.source' => JsonUiTexts::class, 'y-site-kit.ui_texts.json_directory' => __DIR__.'/../Fixtures/ui-texts-json']);

    test()->artisan('ui-texts:sync')->assertSuccessful();

    expect(UiText::where('key', 'title')->orderBy('language')->pluck('value', 'language')->all())->toBe(['en' => 'Welcome', 'sk' => 'Vitajte']);
});

it('writes the TypeScript list of contexts and keys', function () {
    $path = sys_get_temp_dir().'/ui-types-'.bin2hex(random_bytes(4)).'/uiTexts.generated.ts';
    config(['y-site-kit.ui_texts.types_path' => $path]);

    test()->artisan('ui-texts:generate-types', ['--fresh' => true])->assertSuccessful();

    expect(File::get($path))->toContain("'page.home': ['intro', 'title'] as const,")
        ->toContain("'ui.footer': ['tagline'] as const,");
    File::deleteDirectory(dirname($path));
});

it('lists the texts no code uses, and with the seeders where there is no code', function () {
    config(['y-site-kit.ui_texts.source_paths' => [__DIR__.'/../Fixtures/ui-code']]);
    uiText('page.home', 'title', 'Vitajte');
    uiText('page.home', 'step.contact.label', 'Kontakt');
    uiText('page.home', 'gone', 'Starý');
    uiText('page.old', 'title', 'Starý');
    uiText('lang.messages', 'saved', 'Hotovo.');
    uiText('lang.messages', 'missing', 'Nič');
    uiText('ui.page-titles', 'web.home.index', 'Domov');
    uiText('ui.page-titles', 'web.old.index', 'Staré');

    // resources/scripts doesn't exist here: compared with the seeders without asking.
    test()->artisan('ui-texts:unused')
        ->expectsOutputToContain('Comparing with the seeders')
        ->expectsOutputToContain('no seeder defines it')
        ->expectsOutputToContain('no such key in lang/sk/messages.php')
        ->expectsOutputToContain('no such page in config/pages.php')
        ->doesntExpectOutputToContain('web.home.index')
        ->expectsOutputToContain('5 unused key(s), 5 row(s).');

    File::ensureDirectoryExists(resource_path('scripts'));
    try {
        test()->artisan('ui-texts:unused')
            ->expectsOutputToContain('key not found in code')
            ->expectsOutputToContain('context not used')
            ->doesntExpectOutputToContain('step.contact.label')
            ->expectsOutputToContain('4 unused key(s), 4 row(s).')
            ->run();
    } finally {
        File::deleteDirectory(resource_path('scripts'));
    }

    test()->artisan('ui-texts:unused', ['--delete' => true, '--from-seeders' => true])
        ->expectsConfirmation('Delete these rows?', 'yes')
        ->assertSuccessful();

    expect(UiText::where('key', 'gone')->exists())->toBeFalse()
        ->and(UiText::where('context', 'ui.page-titles')->pluck('key')->all())->toBe(['web.home.index']);
});

it("counts the texts the y-ui-kit package's components use, not those of files the site doesn't take", function () {
    // The shared components come from node_modules/y-ui-kit: a text only they use is used.
    $base = app()->basePath();
    $site = sys_get_temp_dir().'/ui-unused-site-'.bin2hex(random_bytes(4));
    $package = $site.'/node_modules/y-ui-kit/scripts';
    File::ensureDirectoryExists($site.'/resources/scripts/components/ui');
    File::ensureDirectoryExists($package.'/components/ui');
    File::ensureDirectoryExists($package.'/components/features/UiEditable');
    File::put($package.'/components/ui/YShared.vue', '<template><UiText context="ui.shared" text-key="used" /></template>');
    File::put($package.'/components/features/UiEditable/UiEditModeToggle.vue', '<template><UiText context="ui.shared" text-key="edit" /></template>');
    // The site's own copy wins over the package's (which names ui.shared.overridden).
    File::put($package.'/components/ui/YOwn.vue', '<template><UiText context="ui.shared" text-key="overridden" /></template>');
    File::put($site.'/resources/scripts/components/ui/YOwn.vue', '<template><UiText context="ui.shared" text-key="own" /></template>');
    File::put($site.'/package.json', json_encode(['y-ui-kit' => ['exclude' => ['resources/scripts/components/features/UiEditable/**']]]));
    config(['y-site-kit.ui_texts.source_paths' => null]);
    uiText('ui.shared', 'used', 'Použité');
    uiText('ui.shared', 'own', 'Vlastné');
    uiText('ui.shared', 'edit', 'Úpravy');
    uiText('ui.shared', 'overridden', 'Prepísané');

    app()->setBasePath($site);
    try {
        test()->artisan('ui-texts:unused', ['--delete' => true])
            ->expectsOutputToContain('edit')
            ->expectsOutputToContain('overridden')
            ->expectsOutputToContain('2 unused key(s), 2 row(s).')
            ->expectsConfirmation('Delete these rows?', 'yes')
            ->assertSuccessful();
    } finally {
        app()->setBasePath($base);
        File::deleteDirectory($site);
    }

    expect(UiText::where('context', 'ui.shared')->orderBy('key')->pluck('key')->all())->toBe(['own', 'used']);
});

it('keeps the SEO texts of the pages that exist, no others', function () {
    uiText('ui.seo', 'web.home.index.title', 'Domov');
    uiText('ui.seo', 'web.home.index.description', 'O nás');
    uiText('ui.seo', 'web.old.index.title', 'Staré');
    uiText('ui.seo', 'web.home.index', 'Bez prípony');

    test()->artisan('ui-texts:unused', ['--delete' => true, '--from-seeders' => true])
        ->expectsConfirmation('Delete these rows?', 'yes')
        ->assertSuccessful();

    expect(UiText::where('context', 'ui.seo')->orderBy('key')->pluck('key')->all())->toBe(['web.home.index.description', 'web.home.index.title']);
});

it('counts a template string as a key only when it could build one, so value formatting doesn\'t hide stale keys', function () {
    config(['y-site-kit.ui_texts.source_paths' => [__DIR__.'/../Fixtures/ui-code-templates']]);
    uiText('page.timeline', 'title', 'Časová os');
    uiText('page.timeline', 'step.pull.label', 'Pull');
    uiText('page.timeline', 'boss.id', 'ID');
    uiText('page.timeline', 'bossLabel', 'Boss');
    uiText('page.timeline', 'mark.phase.hint', 'Fáza');
    // `${n}s${...}` used to match any key with an "s" inside it.
    uiText('page.timeline', 'gone.status', 'Staré');
    uiText('page.timeline', 'missing.key', 'Staré');

    File::ensureDirectoryExists(resource_path('scripts'));
    try {
        test()->artisan('ui-texts:unused')
            ->expectsOutputToContain('gone.status')
            ->expectsOutputToContain('missing.key')
            ->doesntExpectOutputToContain('step.pull.label')
            ->doesntExpectOutputToContain('boss.id')
            ->doesntExpectOutputToContain('bossLabel')
            ->doesntExpectOutputToContain('mark.phase.hint')
            ->expectsOutputToContain('2 unused key(s), 2 row(s).')
            ->run();
    } finally {
        File::deleteDirectory(resource_path('scripts'));
    }
});

it('creates the image and file rows the frontend uses, the widths from the code', function () {
    $dir = sys_get_temp_dir().'/ui-seed-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($dir);
    File::put("{$dir}/images.json", json_encode([
        ['context' => 'page.home', 'key' => 'hero', 'language' => 'sk', 'recommended_width' => 1600],
        ['context' => 'page.*', 'key' => 'banner', 'language' => 'sk', 'recommended_width' => 900],
    ]));
    File::put("{$dir}/files.json", json_encode([['context' => 'page.home', 'key' => 'program', 'language' => 'sk']]));
    config(['y-site-kit.ui_texts.images_file' => "{$dir}/images.json", 'y-site-kit.ui_texts.files_file' => "{$dir}/files.json"]);
    UiImage::create(['context' => 'page.about', 'key' => 'banner', 'recommended_width' => 500]);
    UiImage::create(['context' => 'page.home', 'key' => 'hero', 'language' => 'cs']);

    test()->artisan('ui-images:seed')->assertSuccessful();
    test()->artisan('ui-files:seed')->assertSuccessful();

    expect(UiImage::where('key', 'hero')->orderBy('language')->pluck('default_recommended_width', 'language')->all())->toBe(['cs' => 1600, 'sk' => 1600])
        ->and(UiImage::where('key', 'banner')->first())->default_recommended_width->toBe(900)->recommended_width->toBe(500)
        ->and(UiFile::where('key', 'program')->exists())->toBeTrue();

    config(['y-site-kit.ui_texts.files_file' => "{$dir}/none.json"]);
    test()->artisan('ui-files:seed')->assertFailed();
    File::deleteDirectory($dir);
});

it('gives a wildcard\'s width only to the rows that exist, never making one, and the admin\'s width wins', function () {
    $dir = sys_get_temp_dir().'/ui-seed-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($dir);
    File::put("{$dir}/images.json", json_encode([
        ['context' => 'page.home', 'key' => 'intro.*.image', 'language' => 'sk', 'recommended_width' => 800],
        ['context' => '*', 'key' => 'banner.image', 'language' => 'sk', 'recommended_width' => 1920],
    ]));
    config(['y-site-kit.ui_texts.images_file' => "{$dir}/images.json"]);
    $intro = UiImage::create(['context' => 'page.home', 'key' => 'intro.parent.image', 'language' => 'cs']);
    $banner = UiImage::create(['context' => 'page.pricing', 'key' => 'banner.image', 'language' => 'sk', 'recommended_width' => 1000]);

    try {
        test()->artisan('ui-images:seed')->assertSuccessful();
    } finally {
        File::deleteDirectory($dir);
    }

    expect($intro->fresh()->default_recommended_width)->toBe(800)
        ->and($intro->fresh()->effectiveRecommendedWidth())->toBe(800)
        ->and($banner->fresh()->default_recommended_width)->toBe(1920)
        ->and($banner->fresh()->effectiveRecommendedWidth())->toBe(1000)
        ->and(UiImage::count())->toBe(2);
});

it('names the site\'s models, else App\\Models\' or its own', function () {
    expect(UiTexts::textModel())->toBe(UiText::class);

    config(['y-site-kit.ui_texts.models.text' => 'App\\Custom\\UiText']);
    expect(UiTexts::textModel())->toBe('App\\Custom\\UiText');

    config(['y-site-kit.ui_texts.locales' => 'Missing\\Locales', 'app.locale' => 'cs']);
    expect(UiTexts::defaultLanguage())->toBe('cs')->and(UiTexts::activeLanguages())->toBe(['cs']);
});

it('leaves a site\'s existing tables as they are', function () {
    Schema::drop('ui_icons');
    Schema::create('ui_icons', function (Blueprint $table) {
        $table->id();
        $table->string('own_column');
    });

    (require __DIR__.'/../../database/migrations/create_ui_texts_tables.php')->up();

    expect(Schema::hasColumn('ui_icons', 'own_column'))->toBeTrue()
        ->and(Schema::hasColumn('ui_texts', 'type'))->toBeTrue();
});

it('gives a text, image or file created without a language the site\'s default - the languages module\'s, else app.locale', function () {
    // An English site: no Locales class, app.locale en.
    config(['y-site-kit.ui_texts.locales' => 'Missing\\Locales', 'app.locale' => 'en']);

    expect(UiText::create(['key' => 'title', 'value' => 'Welcome'])->language)->toBe('en')
        ->and(UiImage::create(['key' => 'hero'])->language)->toBe('en')
        ->and(UiFile::create(['key' => 'program'])->language)->toBe('en')
        ->and(UiText::create(['key' => 'lead', 'value' => 'Ahoj', 'language' => 'cs'])->language)->toBe('cs');

    // The languages module's default wins over app.locale.
    config(['y-site-kit.modules' => ['ui-texts', 'media', 'languages'], 'y-site-kit.languages.model' => Language::class]);
    Language::query()->insert([
        ['code' => 'en', 'name' => 'English', 'is_active' => true, 'is_default' => true, 'sort_order' => 1],
        ['code' => 'sk', 'name' => 'Slovenčina', 'is_active' => true, 'is_default' => false, 'sort_order' => 2],
    ]);
    Language::flushCache();
    config(['app.locale' => 'sk']);

    expect(UiText::create(['key' => 'subtitle', 'value' => 'Hello'])->language)->toBe('en');

    // A Slovak site stays as it was.
    config(['y-site-kit.ui_texts.locales' => TestLocales::class]);
    expect(UiText::create(['key' => 'footer', 'value' => 'Pätička'])->language)->toBe('sk');
    Language::flushCache();
});
