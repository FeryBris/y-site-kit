<?php

use Illuminate\Support\Facades\Route;
use YSiteKit\Languages\Language;
use YSiteKit\Languages\LocaleDomains;
use YSiteKit\Languages\LocalizedPaths;
use YSiteKit\Languages\SetLocale;
use YSiteKit\YSiteKitServiceProvider;

beforeEach(function () {
    (require __DIR__.'/../../database/migrations/create_languages_table.php')->up();
    config([
        'y-site-kit.modules' => ['languages'],
        'y-site-kit.languages.model' => Language::class,
        'app.locale' => 'sk',
    ]);
    Language::query()->insert([
        ['code' => 'sk', 'name' => 'Slovenčina', 'is_active' => true, 'is_default' => true, 'sort_order' => 1],
        ['code' => 'cs', 'name' => 'Čeština', 'is_active' => true, 'is_default' => false, 'sort_order' => 2],
        ['code' => 'en', 'name' => 'English', 'is_active' => false, 'is_default' => false, 'sort_order' => 3],
    ]);
    Language::flushCache();

    Route::middleware(['web', SetLocale::class])->group(function () {
        Route::get('/galeria/{slug}', fn () => app()->getLocale())->name('web.gallery');
        Route::get('/', fn () => app()->getLocale());
    });
});

it('knows the default and the active languages', function () {
    expect(Language::defaultCode())->toBe('sk')
        ->and(Language::activeCodes())->toBe(['sk', 'cs']);
});

it('takes ?lang=, then the cookie, then the browser, then the default', function () {
    $fresh = function () {
        $this->flushHeaders();
        $this->defaultCookies = [];

        return $this;
    };

    $fresh()->get('/?lang=cs')->assertSeeText('cs')->assertCookie('active_language', 'cs');
    $fresh()->withCookie('active_language', 'cs')->get('/')->assertSeeText('cs');
    $fresh()->withHeader('Accept-Language', 'cs-CZ,cs;q=0.9')->get('/')->assertSeeText('cs');
    $fresh()->withHeader('Accept-Language', 'en-US')->get('/')->assertSeeText('sk');
    $fresh()->get('/?lang=en')->assertSeeText('sk');
});

it('serves a close browser language through an alias', function () {
    config(['y-site-kit.languages.browser_aliases' => ['de' => 'cs']]);

    $this->withHeader('Accept-Language', 'de-AT')->get('/')->assertSeeText('cs');
});

it('lets the domain decide and sends ?lang= to the other language\'s domain in its words', function () {
    config([
        'y-site-kit.languages.domains' => 'sk=https://example.sk,cs=https://example.cz',
        'y-site-kit.languages.paths' => ['cs' => ['galeria' => 'galerie']],
    ]);

    $this->get('https://www.example.cz/')->assertSeeText('cs');
    $this->get('https://example.sk/galeria/leto?lang=cs&x=1')->assertRedirect('https://example.cz/galerie/leto?x=1');

    expect(LocalizedPaths::toRoute('/galerie/leto', 'cs'))->toBe('/galeria/leto')
        ->and(LocaleDomains::adminRoot())->toBe('https://example.sk')
        ->and(LocaleDomains::languageForHost('www.example.cz'))->toBe('cs');
});

it('lets the domain win over the language cookie, and moves ?lang= for good (301)', function () {
    config(['y-site-kit.languages.domains' => 'sk=https://example.sk,cs=https://example.cz']);

    $this->withCookie('active_language', 'cs')->get('https://example.sk/')->assertSeeText('sk');
    $this->withCookie('active_language', 'sk')->get('https://example.cz/')->assertSeeText('cs');

    $this->get('https://example.sk/?lang=cs')->assertStatus(301)->assertRedirect('https://example.cz/');
});

it('points links to the language\'s domain after a locale change', function () {
    config(['y-site-kit.languages.domains' => 'sk=https://example.sk,cs=https://example.cz']);

    app()->setLocale('cs');

    expect(url('/x'))->toBe('https://example.cz/x');
});

it('gives Carbon the base of a private-use code', function () {
    config(['y-site-kit.languages.carbon_aliases' => ['cs-x-wow' => 'cs']]);

    expect(Language::carbonLocale('cs-x-wow'))->toBe('cs')->and(Language::carbonLocale('sk'))->toBe('sk');
});

it('builds links in the language\'s words on its domain', function () {
    config([
        'y-site-kit.languages.domains' => 'sk=https://example.sk,cs=https://example.cz',
        'y-site-kit.languages.paths' => ['cs' => ['galeria' => 'galerie']],
    ]);
    (new YSiteKitServiceProvider(app()))->boot();

    app()->setLocale('cs');

    expect(route('web.gallery', 'leto'))->toBe('https://example.cz/galerie/leto');
});
