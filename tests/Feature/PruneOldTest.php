<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use YSiteKit\Audit\AuditLog;
use YSiteKit\Errors\ErrorLog;
use YSiteKit\Mail\EmailLog;
use YSiteKit\Pruning\PruneOld;

beforeEach(function () {
    $this->loadLaravelMigrations();
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
});

it('prunes the old entries of the modules that are on, in one task', function () {
    config(['y-site-kit.modules' => ['errors', 'mail-log', 'audit'], 'queue.failed.driver' => null]);
    $old = ['fingerprint' => 'a', 'class' => 'E', 'message' => 'm', 'occurrences' => 1, 'first_seen_at' => now()->subDays(100), 'last_seen_at' => now()->subDays(100)];
    ErrorLog::create($old);
    ErrorLog::create([...$old, 'fingerprint' => 'b', 'last_seen_at' => now()]);
    EmailLog::create(['notification_class' => 'mail', 'channel' => 'mail', 'sent_at' => now()->subMonths(13)]);
    EmailLog::create(['notification_class' => 'mail', 'channel' => 'mail', 'sent_at' => now()]);
    $user = User::forceCreate(['name' => 'X', 'email' => 'x@example.test', 'password' => 'x']);
    $this->actingAs($user);
    AuditLog::record('updated', $user)->forceFill(['created_at' => now()->subMonths(13)])->save();
    AuditLog::record('updated', $user);

    expect(PruneOld::models())->toBe([ErrorLog::class, EmailLog::class, AuditLog::class]);
    Artisan::call('y-site-kit:prune');

    expect(ErrorLog::pluck('fingerprint')->all())->toBe(['b'])
        ->and(EmailLog::count())->toBe(1)
        ->and(AuditLog::count())->toBe(1);
});

it('leaves out the logs of modules that are off', function () {
    config(['y-site-kit.modules' => ['errors']]);

    expect(PruneOld::models())->toBe([ErrorLog::class]);
});
