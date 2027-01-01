<?php

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Access\Access;
use YSiteKit\Access\HasRoles;
use YSiteKit\Access\Permission;
use YSiteKit\Access\Role;
use YSiteKit\Errors\ErrorLog;
use YSiteKit\PageViews\PageView;
use YSiteKit\SearchStats\SearchStats;
use YSiteKit\WeeklySummary\SummaryPeriod;
use YSiteKit\WeeklySummary\SummaryProvider;
use YSiteKit\WeeklySummary\SummarySection;
use YSiteKit\WeeklySummary\WeeklySummary;
use YSiteKit\WeeklySummary\WeeklySummaryMail;
use YSiteKit\WeeklySummary\WeeklySummaryPreviewController;

class WeeklySummaryTestUser extends User
{
    use HasRoles, Notifiable;

    protected $table = 'users';
}

class WeeklySummaryTestReservations implements SummaryProvider
{
    public static int $count = 2;

    public function section(SummaryPeriod $period, Model $recipient): ?SummarySection
    {
        return new SummarySection('Rezervácie', static::$count ? ['Nové rezervácie: '.static::$count] : [], 'https://example.test/admin/rezervacie', 'Otvoriť');
    }
}

class WeeklySummaryTestBroken implements SummaryProvider
{
    public function section(SummaryPeriod $period, Model $recipient): ?SummarySection
    {
        throw new RuntimeException('broken section');
    }
}

beforeEach(function () {
    // Monday morning, 4 January 2027: the week of 28 December - 3 January.
    $this->travelTo(CarbonImmutable::parse('2027-01-04 07:00:00'));
    $this->loadLaravelMigrations();
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    Schema::table('users', fn (Blueprint $table) => $table->boolean('is_superadmin')->default(false));
    Schema::create('page_views', function (Blueprint $table) {
        $table->id();
        foreach (['session_id', 'page_key', 'method', 'ip', 'country', 'device_type', 'browser', 'robot', 'status'] as $column) {
            $table->string($column)->nullable();
        }
        $table->foreignId('user_id')->nullable();
        $table->text('url')->nullable();
        $table->text('referrer')->nullable();
        $table->boolean('is_suspicious')->default(false);
        $table->timestamps();
    });

    config([
        'y-site-kit.modules' => ['weekly-summary', 'access', 'page-views', 'errors', 'search-stats'],
        'y-site-kit.access.role_model' => Role::class,
        'y-site-kit.access.permission_model' => Permission::class,
        'y-site-kit.weekly_summary.providers' => [WeeklySummaryTestReservations::class],
        'auth.providers.users.model' => WeeklySummaryTestUser::class,
        'app.name' => 'Karavan',
        'permissions' => [
            'permissions' => ['access-admin' => 'Admin', 'receive-weekly-summary' => 'Týždenný prehľad'],
            'roles' => [
                'admin' => ['label' => 'Administrátor', 'permissions' => '*'],
                'editor' => ['label' => 'Redaktor', 'permissions' => ['access-admin']],
            ],
            'routes' => [],
        ],
    ]);
    Access::sync();
    app()->setLocale('sk');
    WeeklySummaryTestReservations::$count = 2;

    $make = function (string $email, array $roles = [], bool $super = false): WeeklySummaryTestUser {
        $user = WeeklySummaryTestUser::forceCreate(['name' => $email, 'email' => $email, 'password' => 'x', 'is_superadmin' => $super]);
        $user->syncRoles($roles);

        return $user;
    };
    $this->admin = $make('admin@example.test', ['admin']);
    $this->editor = $make('editor@example.test', ['editor']);
    $this->owner = $make('owner@example.test', [], true);

    $ip = 0;
    $visit = function (string $at, string $url) use (&$ip) {
        $ip++;
        PageView::query()->forceCreate(['url' => $url, 'ip' => "1.2.3.{$ip}", 'created_at' => $at, 'updated_at' => $at]);
    };
    foreach (['2026-12-28 10:00', '2026-12-30 12:00', '2027-01-03 22:00'] as $at) {
        $visit($at, 'https://karavan.test/prenajom');
    }
    $visit('2027-01-01 09:00', 'https://karavan.test/');
    $visit('2026-12-22 09:00', 'https://karavan.test/'); // the week before
    $visit('2027-01-04 06:00', 'https://karavan.test/'); // this week - not counted
});

afterEach(fn () => WeeklySummary::flush());

it('covers the last full week, Monday to Sunday', function () {
    $period = SummaryPeriod::lastWeek();

    expect($period->from->toDateTimeString())->toBe('2026-12-28 00:00:00')
        ->and($period->to->toDateTimeString())->toBe('2027-01-03 23:59:59')
        ->and($period->label())->toBe('28. 12. - 3. 1. 2027');
});

it('sends one e-mail per user whose role holds the permission - not the superadmin unless included', function () {
    Notification::fake();

    $this->artisan('weekly-summary:send')->assertSuccessful();

    Notification::assertSentTo($this->admin, WeeklySummaryMail::class, function (WeeklySummaryMail $mail) {
        $titles = array_map(fn ($section) => $section->title, $mail->sections);

        return $titles === ['Rezervácie', 'Návštevnosť'];
    });
    Notification::assertNotSentTo([$this->editor, $this->owner], WeeklySummaryMail::class);
    Notification::assertSentTimes(WeeklySummaryMail::class, 1);

    config(['y-site-kit.weekly_summary.include_superadmins' => true]);
    expect(WeeklySummary::recipients()->pluck('email')->sort()->values()->all())->toBe(['admin@example.test', 'owner@example.test']);
});

it('leaves a superadmin out even when they hold a receiving role - also from the site\'s own recipients', function () {
    $this->owner->syncRoles(['admin']);

    expect(WeeklySummary::recipients()->pluck('email')->all())->toBe(['admin@example.test']);

    config(['y-site-kit.weekly_summary.recipients' => fn () => WeeklySummaryTestUser::query()->get()]);
    expect(WeeklySummary::recipients()->pluck('email')->all())->toBe(['admin@example.test', 'editor@example.test']);

    config(['y-site-kit.weekly_summary.include_superadmins' => true]);
    expect(WeeklySummary::recipients()->pluck('email')->all())->toBe(['admin@example.test', 'editor@example.test', 'owner@example.test']);
});

it('covers the last calendar month with `period` month, against the month before', function () {
    config(['y-site-kit.weekly_summary.period' => 'month']);
    $this->travelTo(CarbonImmutable::parse('2027-01-01 07:00:00'));

    $period = SummaryPeriod::last();
    expect($period->unit)->toBe('month')
        ->and($period->from->toDateTimeString())->toBe('2026-12-01 00:00:00')
        ->and($period->to->toDateTimeString())->toBe('2026-12-31 23:59:59')
        ->and($period->previous()->from->toDateTimeString())->toBe('2026-11-01 00:00:00')
        ->and($period->previous()->to->toDateTimeString())->toBe('2026-11-30 23:59:59')
        ->and($period->label())->toBe('december 2026')
        ->and($period->title())->toBe('Mesačný prehľad')
        ->and(SummaryPeriod::lastMonth(CarbonImmutable::parse('2027-03-31 10:00'))->from->toDateString())->toBe('2027-02-01')
        ->and(SummaryPeriod::lastMonth(CarbonImmutable::parse('2027-03-31 10:00'))->previous()->to->toDateString())->toBe('2027-01-31');

    // December's 4 visits (28., 30. 12.; the 22nd) against November's none; the January ones aren't counted.
    PageView::query()->forceCreate(['url' => 'https://karavan.test/', 'ip' => '9.9.9.9', 'created_at' => '2026-11-15 10:00', 'updated_at' => '2026-11-15 10:00']);
    $sections = collect(WeeklySummary::sections($period, $this->admin))->keyBy('title');
    expect($sections['Návštevnosť']->lines[0])->toBe('Návštevy: 3 (+200 % oproti predošlému mesiacu)')
        ->and(WeeklySummary::change(2, 1))->toBe(' (+100 % oproti predošlému mesiacu)');

    $mail = (new WeeklySummaryMail($period, WeeklySummary::sections($period, $this->admin)))->toMail($this->admin);
    expect($mail->subject)->toBe('Karavan - Mesačný prehľad, december 2026')
        ->and((string) $mail->render())->toContain('Mesačný prehľad')->toContain('v mesiaci december 2026')->toContain('prvý deň každého mesiaca');

    app()->setLocale('cs');
    expect($period->title())->toBe('Měsíční přehled')->and($period->label())->toBe('prosinec 2026');
    app()->setLocale('en');
    expect($period->title())->toBe('Monthly summary')->and($period->label())->toBe('December 2026');
});

it('sends a month once, on the 1st at the weekly time, under the same task name', function () {
    Notification::fake();
    config(['y-site-kit.weekly_summary.period' => 'month']);
    $this->travelTo(CarbonImmutable::parse('2027-01-01 07:00:00'));

    $this->artisan('weekly-summary:send')->expectsOutputToContain('december 2026')->assertSuccessful();
    $this->artisan('weekly-summary:send')->expectsOutputToContain('went out already')->assertSuccessful();
    Notification::assertSentTimes(WeeklySummaryMail::class, 1);
    Notification::assertSentTo($this->admin, WeeklySummaryMail::class, fn (WeeklySummaryMail $mail) => $mail->period->unit === 'month');

    // A week's lock doesn't stop the month (and the other way round).
    config(['y-site-kit.weekly_summary.period' => 'week']);
    $this->artisan('weekly-summary:send')->assertSuccessful();
    Notification::assertSentTimes(WeeklySummaryMail::class, 2);

    config(['y-site-kit.weekly_summary.period' => 'month']);
    app()->forgetInstance(Schedule::class);
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'weekly-summary:send'));
    expect($events->first()?->expression)->toBe('0 7 1 * *')
        ->and($events->first()?->description)->toBe('weekly-summary:send');
});

it('sends a week only once unless forced', function () {
    Notification::fake();

    $this->artisan('weekly-summary:send')->assertSuccessful();
    $this->artisan('weekly-summary:send')->expectsOutputToContain('went out already')->assertSuccessful();
    Notification::assertSentTimes(WeeklySummaryMail::class, 1);

    $this->artisan('weekly-summary:send', ['--force' => true])->assertSuccessful();
    Notification::assertSentTimes(WeeklySummaryMail::class, 2);
});

it('builds the kit\'s sections: visits against the week before and the top pages, searches - no errors for clients', function () {
    ErrorLog::query()->forceCreate(['fingerprint' => 'a', 'class' => 'E', 'first_seen_at' => '2026-12-29 10:00', 'last_seen_at' => '2026-12-30 10:00']);
    SearchStats::store('stan', 0, '2026-12-29');
    SearchStats::store('stan', 0, '2026-12-30');
    SearchStats::store('cena', 4, '2026-12-31');
    // Where they came from: other websites only - not the site's own links (app.url, its subdomains).
    $referrers = ['https://www.google.com/search?q=karavan', 'https://google.com/', 'http://localhost/clanky', 'https://m.facebook.com/'];
    PageView::query()->whereBetween('created_at', ['2026-12-28', '2027-01-04'])->orderBy('id')->get()
        ->each(fn (PageView $view, int $i) => $view->forceFill(['referrer' => $referrers[$i]])->save());

    $sections = collect(WeeklySummary::sections(SummaryPeriod::lastWeek(), $this->admin))->keyBy('title');

    expect($sections['Návštevnosť']->lines)->toBe([
        'Návštevy: 4 (+300 % oproti predošlému týždňu)',
        'Návštevníci: 4',
        '/prenajom - 3',
        '/ - 1',
        'Prišli z webov: google.com (2), m.facebook.com (1)',
    ])
        ->and($sections)->not->toHaveKey('Chyby')
        ->and($sections['Vyhľadávanie na webe']->lines)->toBe(['Hľadaní: 3', 'Najčastejšie: "stan" (2), "cena" (1)', 'Nič nenašli: "stan" (2)']);
});

it('never has a section from Systém - an unknown built-in name is ignored', function () {
    ErrorLog::query()->forceCreate(['fingerprint' => 'a', 'class' => 'E', 'first_seen_at' => '2026-12-29 10:00', 'last_seen_at' => '2026-12-30 10:00']);
    config(['y-site-kit.weekly_summary.builtin' => ['page-views', 'errors', 'search-stats']]);

    $titles = array_map(fn ($section) => $section->title, WeeklySummary::sections(SummaryPeriod::lastWeek(), $this->admin));

    expect($titles)->not->toContain('Chyby');
});

it('sends nothing when every section is empty', function () {
    Notification::fake();
    WeeklySummaryTestReservations::$count = 0;
    PageView::query()->delete();

    $this->artisan('weekly-summary:send')->expectsOutputToContain('nothing this week')->assertSuccessful();

    Notification::assertNothingSent();
});

it('leaves out a section that fails and reports it', function () {
    config(['y-site-kit.weekly_summary.providers' => [WeeklySummaryTestBroken::class, WeeklySummaryTestReservations::class]]);
    $reported = [];
    app(ExceptionHandler::class)->reportable(function (Throwable $e) use (&$reported) {
        $reported[] = $e->getMessage();
    });

    $titles = array_map(fn ($section) => $section->title, WeeklySummary::sections(SummaryPeriod::lastWeek(), $this->admin));

    expect($titles)->toBe(['Rezervácie', 'Návštevnosť'])->and($reported)->toBe(['broken section']);
});

it('renders the e-mail with the texts and the links, a visitor\'s Markdown kept as text', function () {
    WeeklySummary::add(new class implements SummaryProvider
    {
        public function section(SummaryPeriod $period, Model $recipient): ?SummarySection
        {
            return new SummarySection('Hľadané', ['[klikni](https://evil.test) *tučne*']);
        }
    });

    $period = SummaryPeriod::lastWeek();
    $mail = (new WeeklySummaryMail($period, WeeklySummary::sections($period, $this->admin)))->toMail($this->admin);
    $html = (string) $mail->render();

    expect($mail->subject)->toBe('Karavan - Týždenný prehľad, 28. 12. - 3. 1. 2027')
        ->and($html)->toContain('Týždenný prehľad')->toContain('každý pondelok')->toContain('Rezervácie')->toContain('Nové rezervácie: 2')
        ->toContain('href="https://example.test/admin/rezervacie"')
        ->toContain('[klikni](https://evil.test) *tučne*')
        ->not->toContain('href="https://evil.test"')
        ->not->toContain('<em>');
});

it('previews the summary in the console and through the route, sending nothing', function () {
    Notification::fake();
    Route::middleware('web')->get('/admin/tyzdenny-prehlad', WeeklySummaryPreviewController::class);

    $this->artisan('weekly-summary:send', ['--preview' => 'admin@example.test'])
        ->expectsOutputToContain('Rezervácie')
        ->expectsOutputToContain('Nové rezervácie: 2')
        ->assertSuccessful();
    $this->artisan('weekly-summary:send', ['--dry-run' => true])->expectsOutputToContain('admin@example.test: Rezervácie, Návštevnosť')->assertSuccessful();

    $this->actingAs($this->admin)->get('/admin/tyzdenny-prehlad')->assertOk()->assertSee('Nové rezervácie: 2')->assertSee('<title>Týždenný prehľad</title>', false);

    WeeklySummaryTestReservations::$count = 0;
    PageView::query()->delete();
    $this->actingAs($this->admin)->get('/admin/tyzdenny-prehlad')->assertOk()->assertSee('by sa neposlal')->assertSee('Tento týždeň nič');

    config(['y-site-kit.weekly_summary.period' => 'month']);
    $this->actingAs($this->admin)->get('/admin/tyzdenny-prehlad')->assertOk()->assertSee('<title>Mesačný prehľad</title>', false)->assertSee('Tento mesiac nič');

    Notification::assertNothingSent();
});

it('is scheduled on Monday morning', function () {
    $events = fn () => collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'weekly-summary:send'));

    expect($events()->first()?->expression)->toBe('0 7 * * 1')
        ->and($events()->first()?->description)->toBe('weekly-summary:send');
});

it('does nothing without the module', function () {
    config(['y-site-kit.modules' => []]);

    $this->artisan('weekly-summary:send')->assertFailed();
});
