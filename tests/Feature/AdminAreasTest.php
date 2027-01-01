<?php

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Admin\AdminAreas;
use YSiteKit\Admin\AdminPages;
use YSiteKit\Mail\EmailLog;
use YSiteKit\Mail\SentEmailsController;
use YSiteKit\Passwords\WeakPassword;
use YSiteKit\Passwords\WeakPasswordRequest;
use YSiteKit\Passwords\WeakPasswordsController;
use YSiteKit\Tests\Fixtures\TestAdminPages;
use YSiteKit\Threats\SuspiciousPattern;
use YSiteKit\Threats\SuspiciousPatternRequest;
use YSiteKit\Threats\SuspiciousPatternsController;

class AdminAreasTestWeakPassword extends WeakPassword
{
    public static int $deleted = 0;

    protected static function booted(): void
    {
        static::deleted(fn () => self::$deleted++);
    }
}

class AdminAreasTestSuspiciousPattern extends SuspiciousPattern
{
    public static int $created = 0;

    protected static function booted(): void
    {
        parent::booted();
        static::created(fn () => self::$created++);
    }
}

class AdminAreasTestEmail extends Mailable {}

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    config(['y-site-kit.modules' => ['weak-passwords'], 'y-site-kit.admin_pages' => TestAdminPages::class]);
    app()->setLocale('sk');

    // As a site adds it: inside its admin group, which brings the prefix, the names and the middleware.
    Route::middleware('web')->prefix('admin/system')->name('admin.')->group(fn () => Route::ySiteKitArea(AdminAreas::WEAK_PASSWORDS));
    app('router')->getRoutes()->refreshNameLookups();
});

it('binds the site\'s pages, App\\Http\\Inertia\\KitAdminPages unless set', function () {
    expect(app(AdminPages::class))->toBeInstanceOf(TestAdminPages::class);

    config(['y-site-kit.admin_pages' => null]);
    expect(fn () => app(AdminPages::class))->toThrow(BindingResolutionException::class, 'App\\Http\\Inertia\\KitAdminPages');
});

it('adds the weak passwords routes inside the site\'s group', function () {
    expect(route('admin.weak-passwords.index', absolute: false))->toBe('/admin/system/weak-passwords')
        ->and(route('admin.weak-passwords.store', absolute: false))->toBe('/admin/system/weak-passwords')
        ->and(route('admin.weak-passwords.destroy', 5, absolute: false))->toBe('/admin/system/weak-passwords/5')
        ->and(Route::getRoutes()->getByName('admin.weak-passwords.index')->gatherMiddleware())->toContain('web');
});

it('has the areas it lists', function () {
    expect(AdminAreas::AREAS)->toBe(['weak-passwords', 'threat-patterns', 'sent-emails', 'errors', 'scheduler', 'maintenance', 'redirects', 'logs', 'test-plan']);
});

it('refuses an area it doesn\'t have', function () {
    Route::ySiteKitArea('nothing');
})->throws(InvalidArgumentException::class, 'no admin area [nothing]');

it('lists the weak passwords in order, each with its delete link', function () {
    WeakPassword::query()->delete();
    WeakPassword::create(['password' => 'zebra1']);
    $first = WeakPassword::create(['password' => 'abc123']);

    $this->get(route('admin.weak-passwords.index'))
        ->assertOk()
        ->assertJsonPath('page', 'admin.weak-passwords.index')
        ->assertJsonPath('props.items.0', ['id' => $first->id, 'password' => 'abc123', 'destroyUrl' => route('admin.weak-passwords.destroy', $first)])
        ->assertJsonCount(2, 'props.items');
});

it('adds a password lower-cased and trimmed, without duplicates', function () {
    $this->from('/admin/system/weak-passwords')->post(route('admin.weak-passwords.store'), ['password' => '  MojeTajne2026 '])
        ->assertRedirect('/admin/system/weak-passwords')
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'admin.weak-passwords.created');
    expect(WeakPassword::isWeak('mojetajne2026'))->toBeTrue();

    $this->post(route('admin.weak-passwords.store'), ['password' => 'MOJETAJNE2026'])
        ->assertSessionHasErrors('password');
    $this->post(route('admin.weak-passwords.store'), ['password' => '   '])
        ->assertSessionHasErrors('password');
});

it('names the field in the site\'s language', function () {
    expect((new WeakPasswordRequest)->attributes())->toBe(['password' => 'heslo']);

    app()->setLocale('en');
    expect((new WeakPasswordRequest)->attributes())->toBe(['password' => 'password']);
});

it('deletes a password', function () {
    $item = WeakPassword::create(['password' => 'mojetajne2026']);

    $this->delete(route('admin.weak-passwords.destroy', $item))
        ->assertSessionHas('status', 'admin.weak-passwords.deleted');
    expect(WeakPassword::isWeak('mojetajne2026'))->toBeFalse();

    $this->delete(route('admin.weak-passwords.destroy', 999999))->assertNotFound();
});

it('works on the site\'s model', function () {
    config(['y-site-kit.weak_passwords.model' => AdminAreasTestWeakPassword::class]);
    expect(WeakPasswordsController::model())->toBe(AdminAreasTestWeakPassword::class);

    $item = WeakPassword::create(['password' => 'mojetajne2026']);
    $this->delete(route('admin.weak-passwords.destroy', $item));

    expect(AdminAreasTestWeakPassword::$deleted)->toBe(1);

    config(['y-site-kit.weak_passwords.model' => null]);
    expect(WeakPasswordsController::model())->toBe(WeakPassword::class);
});

// Systém > Hrozby (threat-patterns)

function adminAreasThreats(): void
{
    Schema::create('page_views', function (Blueprint $table) {
        $table->id();
        $table->string('page_key')->nullable();
        $table->text('url')->nullable();
        $table->text('attempted_url')->nullable();
        $table->boolean('is_suspicious')->default(false);
        $table->timestamps();
    });
    SuspiciousPattern::query()->delete();
    Route::middleware('web')->prefix('admin/system')->name('admin.')->group(fn () => Route::ySiteKitArea(AdminAreas::THREAT_PATTERNS));
    app('router')->getRoutes()->refreshNameLookups();
}

function adminAreasVisit(string $url, string $pageKey = 'web.error.index'): int
{
    return DB::table('page_views')->insertGetId(['page_key' => $pageKey, 'url' => $url]);
}

it('adds the threats routes inside the site\'s group, under /threats', function () {
    adminAreasThreats();

    expect(route('admin.threat-patterns.index', absolute: false))->toBe('/admin/system/threats')
        ->and(route('admin.threat-patterns.store', absolute: false))->toBe('/admin/system/threats')
        ->and(route('admin.threat-patterns.update', 5, absolute: false))->toBe('/admin/system/threats/5')
        ->and(route('admin.threat-patterns.destroy', 5, absolute: false))->toBe('/admin/system/threats/5')
        ->and(Route::getRoutes()->getByName('admin.threat-patterns.update')->uri())->toBe('admin/system/threats/{suspiciousPattern}');
});

it('lists the patterns in order with how many missing-page visits each matched', function () {
    adminAreasThreats();
    $env = SuspiciousPattern::create(['pattern' => '.env', 'note' => 'Secrets']);
    SuspiciousPattern::create(['pattern' => 'wp-admin', 'is_active' => false]);
    adminAreasVisit('https://site.test/.env');
    adminAreasVisit('https://site.test/x/.ENV');
    adminAreasVisit('https://site.test/?.env', 'web.home.index');

    $this->get(route('admin.threat-patterns.index'))
        ->assertOk()
        ->assertJsonPath('page', 'admin.threat-patterns.index')
        ->assertJsonPath('props.items.0', [
            'id' => $env->id, 'pattern' => '.env', 'note' => 'Secrets', 'isActive' => true, 'hits' => 2,
            'updateUrl' => route('admin.threat-patterns.update', $env), 'destroyUrl' => route('admin.threat-patterns.destroy', $env),
        ])
        ->assertJsonPath('props.items.1.isActive', false)
        // No list of the probes on this site.
        ->assertJsonPath('urls', []);

    Route::get('admin/system/traffic/{type?}', fn () => null)->name('admin.traffic.index');
    app('router')->getRoutes()->refreshNameLookups();
    $this->get(route('admin.threat-patterns.index'))
        ->assertJsonPath('urls.traffic', route('admin.traffic.index', ['type' => 'threats']));
});

it('marks the stored visits again on every change', function () {
    adminAreasThreats();
    $visit = adminAreasVisit('https://site.test/stary-skener.cgi');
    $suspicious = fn () => (bool) DB::table('page_views')->where('id', $visit)->value('is_suspicious');

    $this->post(route('admin.threat-patterns.store'), ['pattern' => ' skener.cgi ', 'note' => 'Nový sken'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'admin.threat-patterns.created');
    expect($suspicious())->toBeTrue();

    $pattern = SuspiciousPattern::where('pattern', 'skener.cgi')->sole();
    $this->put(route('admin.threat-patterns.update', $pattern), ['pattern' => 'skener.cgi', 'is_active' => false])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'admin.threat-patterns.updated');
    expect($suspicious())->toBeFalse();

    $this->put(route('admin.threat-patterns.update', $pattern), ['pattern' => 'skener.cgi', 'is_active' => true]);
    expect($suspicious())->toBeTrue();

    $this->delete(route('admin.threat-patterns.destroy', $pattern))
        ->assertSessionHas('status', 'admin.threat-patterns.deleted');
    expect($suspicious())->toBeFalse()
        ->and(SuspiciousPattern::count())->toBe(0);

    $this->delete(route('admin.threat-patterns.destroy', 999999))->assertNotFound();
});

it('refuses a fragment too short or already listed, but keeps a pattern\'s own', function () {
    adminAreasThreats();
    $env = SuspiciousPattern::create(['pattern' => '.env']);

    $this->post(route('admin.threat-patterns.store'), ['pattern' => ' / '])->assertSessionHasErrors('pattern');
    $this->post(route('admin.threat-patterns.store'), ['pattern' => '.env'])->assertSessionHasErrors('pattern');
    $this->put(route('admin.threat-patterns.update', $env), ['pattern' => '.env', 'note' => 'Secrets'])->assertSessionHasNoErrors();

    expect($env->fresh()->note)->toBe('Secrets')
        ->and((new SuspiciousPatternRequest)->attributes())->toBe(['pattern' => 'časť adresy', 'note' => 'poznámka']);

    app()->setLocale('en');
    expect((new SuspiciousPatternRequest)->attributes())->toBe(['pattern' => 'address part', 'note' => 'note']);
});

it('works on the site\'s threat model', function () {
    adminAreasThreats();
    config(['y-site-kit.threats.model' => AdminAreasTestSuspiciousPattern::class]);
    expect(SuspiciousPatternsController::model())->toBe(AdminAreasTestSuspiciousPattern::class);

    $this->post(route('admin.threat-patterns.store'), ['pattern' => 'evil.php']);
    expect(AdminAreasTestSuspiciousPattern::$created)->toBe(1);

    config(['y-site-kit.threats.model' => null]);
    expect(SuspiciousPatternsController::model())->toBe(SuspiciousPattern::class);
});

// Systém > Odoslané e-maily (sent-emails)

function adminAreasSentEmails(): void
{
    test()->loadLaravelMigrations();
    // The site's lists: lang/sk/sent-emails.php > types, then its own in site.php > sent_emails.
    app('translator')->addLines(['sent-emails.types.AdminAreasTestEmail' => 'Testovací e-mail', 'sent-emails.types.PasswordChanged' => 'Heslo zmenené'], 'sk');
    app('translator')->addLines(['site.sent_emails.AdminAreasTestEmail' => 'E-mail tohto webu'], 'sk');
    Route::middleware('web')->prefix('admin/system')->name('admin.')->group(fn () => Route::ySiteKitArea(AdminAreas::SENT_EMAILS));
    app('router')->getRoutes()->refreshNameLookups();
}

function adminAreasEmail(string $to, string $class): EmailLog
{
    return EmailLog::create(['to' => $to, 'notification_class' => $class, 'channel' => 'mail', 'subject' => "Pre {$to}", 'sent_at' => now()]);
}

it('adds the sent e-mails route inside the site\'s group', function () {
    adminAreasSentEmails();

    expect(route('admin.sent-emails.index', absolute: false))->toBe('/admin/system/sent-emails');
});

it('names the e-mails from the site\'s lists, the site\'s own last', function () {
    adminAreasSentEmails();

    expect(SentEmailsController::types())->toBe(['AdminAreasTestEmail' => 'E-mail tohto webu', 'PasswordChanged' => 'Heslo zmenené'])
        ->and(SentEmailsController::label('App\\Notifications\\PasswordChanged'))->toBe('Heslo zmenené')
        ->and(SentEmailsController::label('App\\Mail\\Unnamed'))->toBe('Unnamed');

    config(['y-site-kit.sent_emails.types' => ['sent-emails.types', 'missing.list']]);
    expect(SentEmailsController::types())->toBe(['AdminAreasTestEmail' => 'Testovací e-mail', 'PasswordChanged' => 'Heslo zmenené']);
});

it('lists the sent e-mails newest first, as a paginated resource, filtered by type and search', function () {
    adminAreasSentEmails();
    adminAreasEmail('jana@example.com', 'App\\Notifications\\PasswordChanged');
    adminAreasEmail('peter@example.com', 'App\\Mail\\AdminAreasTestEmail');

    $this->get(route('admin.sent-emails.index'))
        ->assertOk()
        ->assertJsonPath('page', 'admin.sent-emails.index')
        ->assertJsonCount(2, 'props.items.data')
        // The shape the site's pager reads (a resource collection, not a bare paginator).
        ->assertJsonPath('props.items.meta.per_page', 50)
        ->assertJsonPath('props.items.data.0.to', 'peter@example.com')
        ->assertJsonPath('props.items.data.0.type', 'E-mail tohto webu')
        ->assertJsonPath('props.items.data.1.subject', 'Pre jana@example.com')
        ->assertJsonPath('props.filters', ['type' => null, 'search' => null])
        ->assertJsonPath('props.typeOptions.0', ['value' => 'AdminAreasTestEmail', 'label' => 'E-mail tohto webu']);

    // A site's Mailable by its basename, as a notification.
    $this->get(route('admin.sent-emails.index', ['type' => 'AdminAreasTestEmail']))
        ->assertJsonCount(1, 'props.items.data')
        ->assertJsonPath('props.items.data.0.to', 'peter@example.com')
        ->assertJsonPath('props.filters.type', 'AdminAreasTestEmail');

    $this->get(route('admin.sent-emails.index', ['search' => 'jana']))
        ->assertJsonCount(1, 'props.items.data')
        ->assertJsonPath('props.items.data.0.to', 'jana@example.com')
        ->assertJsonPath('props.items.meta.links.0.url', null);
});

it('shows the e-mails waiting in the queue and the failed ones, but not other jobs', function () {
    adminAreasSentEmails();
    $payload = fn (string $class) => json_encode(['displayName' => $class]);
    DB::table('jobs')->insert([
        ['queue' => 'default', 'payload' => $payload(AdminAreasTestEmail::class), 'attempts' => 0, 'available_at' => time(), 'created_at' => now()->setDate(2026, 12, 31)->setTime(9, 5)->getTimestamp()],
        ['queue' => 'default', 'payload' => $payload('App\\Jobs\\GenerateMediaVariantsJob'), 'attempts' => 0, 'available_at' => time(), 'created_at' => time()],
    ]);
    DB::table('failed_jobs')->insert(['uuid' => (string) str()->uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => $payload(AdminAreasTestEmail::class), 'exception' => "Swift_TransportException: Connection refused\n#0 trace", 'failed_at' => now()]);

    $this->get(route('admin.sent-emails.index'))
        ->assertJsonPath('props.waiting', [['type' => 'E-mail tohto webu', 'since' => '31. 12. 2026 09:05', 'error' => null]])
        ->assertJsonCount(1, 'props.failed')
        ->assertJsonPath('props.failed.0.error', 'Swift_TransportException: Connection refused');
});

it('shows sent-e-mail times in the configured date format', function () {
    adminAreasSentEmails();
    config(['y-site-kit.sent_emails.date_format' => 'Y-m-d H:i']);
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => json_encode(['displayName' => AdminAreasTestEmail::class]), 'attempts' => 0, 'available_at' => time(), 'created_at' => now()->setDate(2026, 12, 31)->setTime(9, 5)->getTimestamp()]);

    $this->get(route('admin.sent-emails.index'))
        ->assertJsonPath('props.waiting.0.since', '2026-12-31 09:05');
});
