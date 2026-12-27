<?php

use Illuminate\Auth\Events\Login;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Impersonation\Impersonation;
use YSiteKit\Impersonation\ImpersonationStarted;
use YSiteKit\Impersonation\ImpersonationStopped;

beforeEach(function () {
    $this->loadLaravelMigrations();
    Schema::table('users', fn (Blueprint $table) => $table->boolean('is_superadmin')->default(false));
    config(['y-site-kit.modules' => ['impersonation'], 'auth.providers.users.model' => User::class]);

    Route::middleware('web')->group(function () {
        Route::post('/as/{id}', function (int $id) {
            $target = User::findOrFail($id);
            abort_unless(Impersonation::allows(Auth::user(), $target), 403);
            Impersonation::start(Auth::user(), $target);

            return response()->json(['user' => Auth::id(), 'by' => Impersonation::impersonator()?->getAuthIdentifier()]);
        });
        Route::post('/back', function () {
            $actor = Impersonation::stop() ?? abort(403);

            return response()->json(['user' => Auth::id(), 'actor' => $actor->getAuthIdentifier(), 'active' => Impersonation::isActive()]);
        });
    });

    $this->super = User::forceCreate(['name' => 'S', 'email' => 's@example.test', 'password' => 'x', 'is_superadmin' => true]);
    $this->member = User::forceCreate(['name' => 'M', 'email' => 'm@example.test', 'password' => 'x']);
});

it('lets a superadmin see the site as a member and come back', function () {
    Event::fake([ImpersonationStarted::class, ImpersonationStopped::class]);

    $this->actingAs($this->super)->post("/as/{$this->member->id}")
        ->assertOk()->assertJson(['user' => $this->member->id, 'by' => $this->super->id]);
    Event::assertDispatched(ImpersonationStarted::class, fn ($e) => $e->actor->is($this->super) && $e->target->is($this->member));

    $this->post('/back')->assertOk()->assertJson(['user' => $this->super->id, 'actor' => $this->super->id, 'active' => false]);
    Event::assertDispatched(ImpersonationStopped::class, fn ($e) => $e->actor->is($this->super) && $e->target->is($this->member));
});

it('never into another superadmin, never for a member, never twice', function () {
    $other = User::forceCreate(['name' => 'S2', 'email' => 's2@example.test', 'password' => 'x', 'is_superadmin' => true]);

    expect(Impersonation::allows($this->super, $other))->toBeFalse()
        ->and(Impersonation::allows($this->member, $this->super))->toBeFalse()
        ->and(Impersonation::allows($this->super, $this->super))->toBeFalse()
        ->and(Impersonation::allows(null, $this->member))->toBeFalse()
        ->and(Impersonation::allows($this->super, $this->member))->toBeTrue();

    $this->actingAs($this->super)->post("/as/{$this->member->id}")->assertOk();
    $this->post("/as/{$other->id}")->assertForbidden();
});

it('has nothing to stop when nothing is going on', function () {
    $this->actingAs($this->member)->post('/back')->assertForbidden();
    expect(Impersonation::isActive())->toBeFalse();
});

it('does nothing without the module', function () {
    config(['y-site-kit.modules' => []]);

    expect(Impersonation::allows($this->super, $this->member))->toBeFalse();
});

it('marks the switch, so a login listener can skip it', function () {
    $seen = [];
    Event::listen(Login::class, function () use (&$seen) {
        $seen[] = Impersonation::isSwitching();
    });

    $this->actingAs($this->super)->post("/as/{$this->member->id}")->assertOk();
    $this->post('/back')->assertOk();

    expect($seen)->toBe([true, true])->and(Impersonation::isSwitching())->toBeFalse();
});
