<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Access\Access;
use YSiteKit\Access\Permission;
use YSiteKit\Access\Role;
use YSiteKit\Search\AdminSearch;
use YSiteKit\Search\AdminSearchController;
use YSiteKit\Search\SearchProviders;
use YSiteKit\Search\SearchQuery;
use YSiteKit\Search\SearchResult;
use YSiteKit\Search\TextMatch;
use YSiteKit\Tests\Fixtures\AccessUser;
use YSiteKit\Tests\Fixtures\TestSearchProvider;

beforeEach(function () {
    config(['y-site-kit.modules' => ['admin-search']]);
    $this->user = new GenericUser(['id' => 1, 'name' => 'Admin']);
    $this->search = fn () => app(AdminSearch::class);
    $this->hits = fn (string $key, int $count = 20) => new TestSearchProvider($key, titles: array_map(fn (int $i) => "Hit {$i}", range(1, $count)));
});

it('lists the configured providers in order, then the added ones, a repeated key taking the place', function () {
    config(['y-site-kit.search.providers' => [TestSearchProvider::class]]);
    $users = new TestSearchProvider('users');
    $articles = new TestSearchProvider('articles', titles: ['Iný článok']);

    $providers = app(SearchProviders::class)->add($users, $articles)->all();

    expect(array_keys($providers))->toBe(['articles', 'users'])
        ->and($providers['articles'])->toBe($articles)
        ->and(app(SearchProviders::class)->all())->toHaveKeys(['articles', 'users']);
});

it('refuses a class that is no provider', function () {
    config(['y-site-kit.search.providers' => [stdClass::class]]);

    app(SearchProviders::class)->all();
})->throws(InvalidArgumentException::class);

it('finds the matches, accents and case ignored, as the search window reads them', function () {
    app(SearchProviders::class)->add(new TestSearchProvider);

    expect(($this->search)()->search('  ZILIN ', $this->user))->toBe(['articles' => [
        ['title' => 'Workshop Žilina', 'url' => 'https://example.test/articles/0', 'subtitle' => 'meta 0', 'meta' => 'meta 0', 'type' => 'articles'],
        ['title' => 'Leto v Žiline', 'url' => 'https://example.test/articles/2', 'subtitle' => 'meta 2', 'meta' => 'meta 2', 'type' => 'articles'],
    ]])->and(($this->search)()->search('dieta', $this->user)['articles'][0])
        ->toMatchArray(['title' => 'Dieťa a hra', 'subtitle' => 'meta 1', 'type' => 'articles']);
});

it('leaves out the groups that found nothing', function () {
    app(SearchProviders::class)->add(new TestSearchProvider, new TestSearchProvider('users', titles: ['Mária']));

    expect(($this->search)()->search('zilina', $this->user))->toHaveKeys(['articles'])->not->toHaveKey('users');
});

it('runs only the providers the user may see (Gate abilities without the access module)', function () {
    Gate::define('users.manage', fn ($user) => $user->id === 2);
    $users = new TestSearchProvider('users', 'users.manage', ['Mária Žilinská']);
    app(SearchProviders::class)->add(new TestSearchProvider, $users);

    expect(($this->search)()->search('zilin', $this->user))->toHaveKey('articles')->not->toHaveKey('users')
        ->and($users->calls)->toBe(0)
        ->and(($this->search)()->search('zilin', new GenericUser(['id' => 2])))->toHaveKeys(['articles', 'users'])
        ->and(($this->search)()->labels($this->user))->toBe(['articles' => 'Articles'])
        ->and(($this->search)()->search('zilin', null))->toBe([]);
});

it('checks the provider\'s route with the access module', function () {
    $this->loadLaravelMigrations();
    Schema::table('users', fn (Blueprint $table) => $table->boolean('is_superadmin')->default(false));
    (require __DIR__.'/../../database/migrations/create_access_tables.php')->up();
    config([
        'y-site-kit.modules' => ['admin-search', 'access'],
        'y-site-kit.access.role_model' => Role::class,
        'y-site-kit.access.permission_model' => Permission::class,
        'permissions' => [
            'permissions' => ['access-admin' => 'Admin', 'content.manage' => 'Obsah', 'users.manage' => 'Používatelia'],
            'roles' => [
                'admin' => ['label' => 'Administrátor', 'permissions' => '*'],
                'editor' => ['label' => 'Redaktor', 'permissions' => ['access-admin', 'content.manage']],
            ],
            'routes' => ['admin.articles.*' => 'content.manage', 'admin.users.*' => 'users.manage'],
        ],
    ]);
    Access::sync();
    $make = function (string $role): AccessUser {
        $user = AccessUser::forceCreate(['name' => 'U', 'email' => uniqid().'@example.test', 'password' => 'x']);
        $user->syncRoles([$role]);

        return $user;
    };
    app(SearchProviders::class)->add(
        new TestSearchProvider('articles', 'admin.articles.edit'),
        new TestSearchProvider('users', 'admin.users.edit', ['Mária Žilinská']),
    );

    expect(array_keys(($this->search)()->search('zilin', $make('editor'))))->toBe(['articles'])
        ->and(array_keys(($this->search)()->search('zilin', $make('admin'))))->toBe(['articles', 'users']);
});

it('keeps each group to the configured number of results and tells the provider', function () {
    $articles = ($this->hits)('articles');
    app(SearchProviders::class)->add($articles, ($this->hits)('users', 3));

    $results = ($this->search)()->search('hit', $this->user);
    expect($results['articles'])->toHaveCount(6)->and($results['users'])->toHaveCount(3)->and($articles->limit)->toBe(6);

    config(['y-site-kit.search.per_provider' => 2]);
    expect(($this->search)()->search('hit', $this->user)['articles'])->toHaveCount(2)->and($articles->limit)->toBe(2);
});

it('does not search a query that is too short', function () {
    $articles = ($this->hits)('articles');
    app(SearchProviders::class)->add($articles);

    expect(($this->search)()->search('h', $this->user))->toBe([])
        ->and(($this->search)()->search('   ', $this->user))->toBe([])
        ->and($articles->calls)->toBe(0)
        ->and(($this->search)()->search('hi', $this->user))->toHaveKey('articles');

    config(['y-site-kit.search.min_length' => 3]);
    expect(($this->search)()->search('hi', $this->user))->toBe([]);
});

it('cuts a long query and keeps its text for SQL', function () {
    config(['y-site-kit.search.max_length' => 5]);
    $query = SearchQuery::make('  50%_off now  ', $this->user);

    expect($query->text)->toBe('50%_o')
        ->and($query->like())->toBe('%50\\%\\_o%')
        ->and((new SearchQuery('jana  nov'))->words())->toBe(['jana', 'nov'])
        ->and(TextMatch::matches(TextMatch::terms('ziline leto'), 'Leto v Žiline'))->toBeTrue()
        ->and(TextMatch::matches([], 'anything'))->toBeFalse();
});

it('answers nothing while the module is off', function () {
    config(['y-site-kit.modules' => []]);
    app(SearchProviders::class)->add(new TestSearchProvider);

    expect(($this->search)()->search('zilina', $this->user))->toBe([]);
});

it('reports a failing provider and still answers with the rest', function () {
    Exceptions::fake();
    app(SearchProviders::class)->add(new TestSearchProvider('broken', fails: true), new TestSearchProvider);

    expect(array_keys(($this->search)()->search('zilina', $this->user)))->toBe(['articles']);
    Exceptions::assertReported(RuntimeException::class);
});

it('builds a result from an array, a given type kept', function () {
    expect(SearchResult::from(['title' => 'A', 'url' => '/a', 'subtitle' => '', 'type' => 'page'], 'articles')->toArray())
        ->toBe(['title' => 'A', 'url' => '/a', 'subtitle' => null, 'meta' => null, 'type' => 'page']);
});

it('answers the site\'s route as JSON', function () {
    Route::get('/admin/search', AdminSearchController::class)->name('admin.search');
    app(SearchProviders::class)->add(new TestSearchProvider);

    $this->actingAs($this->user)->getJson('/admin/search?q=zilina')->assertOk()
        ->assertJsonPath('articles.0.title', 'Workshop Žilina')
        ->assertJsonPath('articles.0.meta', 'meta 0');
    $this->actingAs($this->user)->getJson('/admin/search?q=z')->assertOk()->assertExactJson([]);
    $this->actingAs($this->user)->getJson('/admin/search?q[]=zilina')->assertOk()->assertExactJson([]);
});
