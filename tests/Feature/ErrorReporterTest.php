<?php

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Errors\ErrorLog;
use YSiteKit\Errors\ErrorReporter;
use YSiteKit\Tests\Fixtures\TestErrorOccurred;

beforeEach(function () {
    $this->loadLaravelMigrations();
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    $this->withoutDefer();
    config(['y-site-kit.modules' => ['errors'], 'y-site-kit.errors.notification' => TestErrorOccurred::class, 'y-site-kit.errors.mail' => true]);
    ErrorReporter::recipientsUsing(fn () => ['owner@example.test']);
    Notification::fake();
});

afterEach(fn () => ErrorReporter::recipientsUsing(null));

function failure(): RuntimeException
{
    return new RuntimeException('Broken');
}

it('stores one row per distinct error and counts repeats', function () {
    $exception = failure();

    ErrorReporter::record($exception);
    ErrorReporter::record($exception);

    $log = ErrorLog::sole();
    expect($log->class)->toBe(RuntimeException::class)
        ->and($log->message)->toBe('Broken')
        ->and($log->occurrences)->toBe(2)
        ->and($log->url)->toBe('console')
        ->and($log->file)->not->toStartWith(base_path());
});

it('opens a resolved error again when it comes back', function () {
    $exception = failure();
    ErrorReporter::record($exception);
    ErrorLog::query()->update(['resolved_at' => now()]);

    ErrorReporter::record($exception);

    expect(ErrorLog::sole()->resolved_at)->toBeNull();
});

it('mails the recipients once per error per hour', function () {
    $exception = failure();

    ErrorReporter::record($exception);
    ErrorReporter::record($exception);

    Notification::assertSentOnDemandTimes(TestErrorOccurred::class, 1);
    Notification::assertSentOnDemand(TestErrorOccurred::class,
        fn ($n, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'owner@example.test');
});

it('mails the same error again once the hour has passed', function () {
    $exception = failure();
    ErrorReporter::record($exception);

    $this->travel(61)->minutes();
    ErrorReporter::record($exception);

    Notification::assertSentOnDemandTimes(TestErrorOccurred::class, 2);
});

it('sends the mail after the response, not while the visitor waits', function () {
    $this->withDefer();

    ErrorReporter::record(failure());

    expect(ErrorLog::count())->toBe(1);
    Notification::assertNothingSent();

    app(DeferredCallbackCollection::class)->invoke();

    Notification::assertSentOnDemandTimes(TestErrorOccurred::class, 1);
});

it('stores without mailing when mail is off or no notification is set', function (array $config) {
    config($config);

    ErrorReporter::record(failure());

    expect(ErrorLog::count())->toBe(1);
    Notification::assertNothingSent();
})->with([
    'mail off' => [['y-site-kit.errors.mail' => false]],
    'no notification' => [['y-site-kit.errors.notification' => null]],
]);

it('records nothing when switched off', function () {
    config(['y-site-kit.errors.enabled' => false]);

    ErrorReporter::record(failure());

    expect(ErrorLog::count())->toBe(0);
});

it('leaves the secret query parameters out of the stored URL', function () {
    // What the site's bootstrap/app.php report hook does.
    Route::get('/cron', fn () => ErrorReporter::record(new RuntimeException('Cron failed')));

    $this->get('/cron?key=secret&page=2');

    expect(ErrorLog::sole()->url)->toContain('page=2')->not->toContain('secret');
});

it('stays silent when the table is missing', function () {
    Schema::rename('error_logs', 'error_logs_away');

    try {
        ErrorReporter::record(failure());
    } finally {
        Schema::rename('error_logs_away', 'error_logs');
    }

    expect(ErrorLog::count())->toBe(0);
});

it('lists the recipients without blanks or repeats', function () {
    ErrorReporter::recipientsUsing(fn () => ['a@example.test', '', null, 'a@example.test', 'b@example.test']);

    expect(ErrorReporter::recipients())->toBe(['a@example.test', 'b@example.test']);
});

it('has no recipients until the site gives them', function () {
    ErrorReporter::recipientsUsing(null);

    expect(ErrorReporter::recipients())->toBe([]);
});

it('prunes resolved errors after 30 days and quiet ones after 90', function () {
    // Three lines - one row per place the error comes from.
    ErrorReporter::record(new RuntimeException('Broken 1'));
    ErrorReporter::record(new RuntimeException('Broken 2'));
    ErrorReporter::record(new RuntimeException('Broken 3'));
    [$resolvedLongAgo, $quiet, $fresh] = ErrorLog::orderBy('id')->get()->all();
    $resolvedLongAgo->forceFill(['resolved_at' => now()->subDays(31)])->save();
    $quiet->forceFill(['last_seen_at' => now()->subDays(91)])->save();
    $fresh->forceFill(['resolved_at' => now()->subDays(29)])->save();

    expect(ErrorLog::pruneOld())->toBe(2)
        ->and(ErrorLog::pluck('id')->all())->toBe([$fresh->id]);
});

it('mails nothing outside production unless the site says so', function () {
    config(['y-site-kit.errors.mail' => (require __DIR__.'/../../config/y-site-kit.php')['errors']['mail']]);

    ErrorReporter::record(failure());

    Notification::assertNothingSent();
    expect(ErrorLog::count())->toBe(1);
});
