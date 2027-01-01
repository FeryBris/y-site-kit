<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use YSiteKit\Audit\AuditLog;
use YSiteKit\Sessions\Sessions;
use YSiteKit\Sessions\SessionsController;

class SessionsTestUser extends User
{
    protected $table = 'users';

    protected $guarded = [];
}

const SESSIONS_FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:121.0) Gecko/20100101 Firefox/121.0';
const SESSIONS_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.2 Mobile/15E148 Safari/604.1';

beforeEach(function () {
    $this->freezeSecond();
    $this->loadLaravelMigrations();
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    config([
        'y-site-kit.modules' => ['sessions', 'audit'],
        'session.driver' => 'database',
        // No garbage collection of the 3-day-old row mid-test.
        'session.lottery' => [0, 100],
        'auth.providers.users.model' => SessionsTestUser::class,
    ]);

    $this->user = SessionsTestUser::create(['name' => 'Eva', 'email' => 'eva@example.com', 'password' => Hash::make('tajne-heslo'), 'remember_token' => 'old-token']);
    $other = SessionsTestUser::create(['name' => 'Jan', 'email' => 'jan@example.com', 'password' => Hash::make('x')]);

    DB::table('sessions')->insert([
        ['id' => 'current-session', 'user_id' => $this->user->id, 'ip_address' => '127.0.0.1', 'user_agent' => SESSIONS_FIREFOX, 'payload' => '', 'last_activity' => now()->subMinutes(5)->getTimestamp()],
        ['id' => 'phone-session', 'user_id' => $this->user->id, 'ip_address' => '10.0.0.2', 'user_agent' => SESSIONS_IPHONE, 'payload' => '', 'last_activity' => now()->getTimestamp()],
        ['id' => 'old-session', 'user_id' => $this->user->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => now()->subDays(3)->getTimestamp()],
        ['id' => 'someone-else', 'user_id' => $other->id, 'ip_address' => null, 'user_agent' => SESSIONS_FIREFOX, 'payload' => '', 'last_activity' => now()->getTimestamp()],
    ]);

    Route::middleware('web')->group(function () {
        Route::get('/profil/zariadenia', [SessionsController::class, 'index']);
        Route::delete('/profil/zariadenia', [SessionsController::class, 'destroyOthers']);
    });
});

it('lists the user\'s sessions with the browser, the system and the last activity, the current one first', function () {
    $sessions = Sessions::forUser($this->user, 'current-session');

    expect($sessions)->toHaveCount(3)
        ->and($sessions[0])->toMatchArray(['is_current' => true, 'browser' => 'Firefox 121', 'platform' => 'Windows 10', 'device_type' => 'desktop', 'ip' => '127.0.0.1', 'country' => null])
        ->and($sessions[1])->toMatchArray(['is_current' => false, 'device_type' => 'mobile'])
        ->and($sessions[1]['platform'])->toStartWith('iOS')
        ->and($sessions[2])->toMatchArray(['browser' => null, 'platform' => null, 'is_current' => false])
        ->and($sessions[0]['last_active_at'])->toBe(now()->subMinutes(5)->toIso8601String())
        // The id stays on the server.
        ->and(json_encode($sessions))->not->toContain('current-session')->not->toContain('phone-session')
        ->and($sessions[0]['key'])->toBe(Sessions::keyOf('current-session'))->toHaveLength(16);
});

it('lists nothing without the database driver or without the module', function () {
    config(['session.driver' => 'file']);
    expect(Sessions::available())->toBeFalse()->and(Sessions::forUser($this->user))->toBe([]);

    config(['session.driver' => 'database', 'y-site-kit.modules' => []]);
    $this->actingAs($this->user)->getJson('/profil/zariadenia')->assertNotFound();
});

it('answers the list as JSON', function () {
    $this->actingAs($this->user)->getJson('/profil/zariadenia')
        ->assertOk()
        ->assertJsonPath('available', true)
        ->assertJsonCount(3, 'sessions');
});

it('signs out everywhere else after the password: other rows gone, password rehashed, new remember token, audited', function () {
    $oldHash = $this->user->password;

    $this->actingAs($this->user)
        ->deleteJson('/profil/zariadenia', ['password' => 'tajne-heslo'])
        ->assertOk()
        ->assertJsonPath('ended', 3);

    $user = $this->user->fresh();

    // Only this request's own session is left.
    expect(DB::table('sessions')->whereIn('id', ['current-session', 'phone-session', 'old-session'])->count())->toBe(0)
        ->and(DB::table('sessions')->where('id', 'someone-else')->exists())->toBeTrue()
        ->and($user->password)->not->toBe($oldHash)
        ->and(Hash::check('tajne-heslo', $user->password))->toBeTrue()
        ->and($user->remember_token)->not->toBe('old-token')->toHaveLength(60)
        ->and(AuditLog::query()->where('action', 'logged-out-other-devices')->first())
        ->subject_id->toBe($user->id)
        ->changes->toBe(['sessions' => ['new' => 3]]);
});

it('refuses a wrong password and limits the tries', function () {
    app()->setLocale('sk');

    for ($i = 0; $i < 5; $i++) {
        $this->actingAs($this->user)->deleteJson('/profil/zariadenia', ['password' => 'zle'])
            ->assertJsonValidationErrors(['password' => 'Heslo nie je správne.']);
    }

    $this->actingAs($this->user)->deleteJson('/profil/zariadenia', ['password' => 'tajne-heslo'])
        ->assertJsonValidationErrors(['password' => 'Príliš veľa pokusov.']);

    expect(DB::table('sessions')->whereIn('id', ['current-session', 'phone-session', 'old-session'])->count())->toBe(3)
        ->and($this->user->fresh()->remember_token)->toBe('old-token');
});

it('goes back with the status message for an Inertia form', function () {
    $this->actingAs($this->user)
        ->from('/profil')
        ->delete('/profil/zariadenia', ['password' => 'tajne-heslo'])
        ->assertRedirect('/profil')
        ->assertSessionHas('status', 'Signed out on the other devices (3).');
});
