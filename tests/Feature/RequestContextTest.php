<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use YSiteKit\Audit\AuditLog;
use YSiteKit\Errors\ErrorLog;
use YSiteKit\Errors\ErrorReporter;
use YSiteKit\Mail\EmailLog;

beforeEach(function () {
    $this->loadLaravelMigrations();
    Route::middleware('web')->get('/context', fn () => response()->json(Context::all()))->name('web.context');
});

it('puts a request id, the route and the user into Laravel\'s Context', function () {
    config(['y-site-kit.modules' => ['errors']]);
    $user = User::forceCreate(['name' => 'X', 'email' => 'x@example.test', 'password' => 'x']);

    $context = $this->actingAs($user)->get('/context')->assertOk()->json();

    expect($context['request_id'])->toMatch('/^[0-9a-f-]{36}$/')
        ->and($context['route'])->toBe('web.context')
        ->and($context['method'])->toBe('GET')
        ->and($context['user_id'])->toBe($user->id);
});

it('keeps a request id the proxy sent, and adds nothing without the errors module', function () {
    config(['y-site-kit.modules' => ['errors']]);
    expect($this->withHeaders(['X-Request-Id' => 'abc-123'])->get('/context')->json('request_id'))->toBe('abc-123');

    Context::flush();
    config(['y-site-kit.modules' => []]);
    expect($this->get('/context')->json())->toBe([]);
});

it('stores the request id on the request\'s errors, e-mails and audit entries', function () {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    $this->withoutDefer();
    config(['y-site-kit.modules' => ['errors', 'mail-log', 'audit'], 'mail.default' => 'array', 'y-site-kit.errors.mail' => false]);
    $user = User::forceCreate(['name' => 'X', 'email' => 'x@example.test', 'password' => 'x']);
    $this->actingAs($user);
    Context::add('request_id', 'req-1');

    ErrorReporter::record(new RuntimeException('Broken'));
    Mail::raw('Hi', fn ($message) => $message->to('a@example.test')->subject('Hi'));
    AuditLog::record('updated', $user);

    expect(ErrorLog::sole()->request_id)->toBe('req-1')
        ->and(EmailLog::sole()->request_id)->toBe('req-1')
        ->and(AuditLog::sole()->request_id)->toBe('req-1');
});
