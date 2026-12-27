<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Audit\Auditable;
use YSiteKit\Audit\AuditLog;
use YSiteKit\Impersonation\Impersonation;

class AuditTestNote extends Model
{
    use Auditable;

    protected $table = 'notes';

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['pin' => 'hashed'];
    }
}

beforeEach(function () {
    $this->loadLaravelMigrations();
    Schema::table('users', fn (Blueprint $table) => $table->boolean('is_superadmin')->default(false));
    Schema::create('notes', function (Blueprint $table) {
        $table->id();
        $table->string('title')->nullable();
        $table->string('secret')->nullable();
        $table->string('pin')->nullable();
        $table->integer('sort_order')->default(0);
        $table->timestamps();
    });
    (require __DIR__.'/../../database/migrations/create_audit_logs_table.php')->up();
    config(['y-site-kit.modules' => ['audit', 'impersonation'], 'auth.providers.users.model' => User::class]);
    $this->admin = User::forceCreate(['name' => 'Jana', 'email' => 'jana@example.test', 'password' => 'x', 'is_superadmin' => true]);
});

it('records who created, changed and deleted, never secrets or noise', function () {
    $this->actingAs($this->admin);

    $note = AuditTestNote::create(['title' => 'Plán']);
    $note->update(['sort_order' => 5]);
    $note->update(['title' => 'Plán 2', 'secret' => 's', 'pin' => '1234']);
    $note->delete();

    $logs = AuditLog::orderBy('id')->get();
    expect($logs->pluck('action')->all())->toBe(['created', 'updated', 'deleted'])
        ->and($logs[0]->user_name)->toBe('Jana')
        ->and($logs[0]->subject_type)->toBe('AuditTestNote')
        ->and($logs[0]->subject_label)->toBe('Plán')
        ->and($logs[1]->changes['title'])->toBe(['old' => 'Plán', 'new' => 'Plán 2'])
        ->and($logs[1]->changes['secret'])->toBe(['old' => null, 'new' => null, 'redacted' => true])
        ->and($logs[1]->changes['pin']['redacted'])->toBeTrue();
});

it('records nothing without a user or without the module', function () {
    AuditTestNote::create(['title' => 'A']);

    $this->actingAs($this->admin);
    config(['y-site-kit.modules' => []]);
    AuditTestNote::create(['title' => 'B']);

    expect(AuditLog::count())->toBe(0);
});

it('puts a change made as someone else on the superadmin, and logs the switch', function () {
    app()->setLocale('sk');
    $member = User::forceCreate(['name' => 'Peter', 'email' => 'peter@example.test', 'password' => 'x']);
    Route::middleware('web')->post('/as', function () use ($member) {
        Impersonation::start(Auth::user(), $member);
        AuditTestNote::create(['title' => 'C']);
    });

    $this->actingAs($this->admin)->post('/as')->assertOk();

    $logs = AuditLog::orderBy('id')->get();
    expect($logs->pluck('action')->all())->toBe(['impersonated', 'created'])
        ->and($logs[0]->user_id)->toBe($this->admin->id)
        ->and($logs[0]->subject_label)->toBe('Peter')
        ->and($logs[1]->user_id)->toBe($this->admin->id)
        ->and($logs[1]->user_name)->toBe('Jana (ako Peter)');
});

it('keeps only the name when an account deletes itself', function () {
    $this->actingAs($this->admin);
    $this->admin->delete();
    AuditLog::record('deleted', $this->admin, 'Jana');

    expect(AuditLog::sole()->user_id)->toBeNull()->and(AuditLog::sole()->user_name)->toBe('Jana');
});

it('records a login and prunes the old entries', function () {
    AuditLog::recordLogin($this->admin);
    AuditLog::query()->forceCreate(['action' => 'created', 'subject_type' => 'X', 'created_at' => now()->subMonths(13)]);

    expect(AuditLog::pruneOld())->toBe(1)
        ->and(AuditLog::sole()->action)->toBe('login');
});

it('records every login, but not the switch to someone else', function () {
    $member = User::forceCreate(['name' => 'Peter', 'email' => 'peter@example.test', 'password' => 'x']);
    Route::middleware('web')->post('/in', fn () => Auth::login($this->admin));
    Route::middleware('web')->post('/as', fn () => Impersonation::start(Auth::user(), $member));

    $this->post('/in')->assertOk();
    $this->post('/as')->assertOk();

    expect(AuditLog::orderBy('id')->pluck('action')->all())->toBe(['login', 'impersonated'])
        ->and(AuditLog::first()->user_id)->toBe($this->admin->id);
});
