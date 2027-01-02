<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Privacy\DataEraser;
use YSiteKit\Privacy\DataErasure;
use YSiteKit\Privacy\ErasureScope;

class PrivacyTestErased extends BaseNotification
{
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Vymazané');
    }
}

beforeEach(function () {
    $this->loadLaravelMigrations();
    foreach (['email_logs', 'audit_logs', 'data_erasures'] as $table) {
        (require __DIR__."/../../database/migrations/create_{$table}_table.php")->up();
    }
    Schema::create('bookings', function (Blueprint $table) {
        $table->id();
        $table->foreignId('user_id')->nullable();
        $table->string('name');
        $table->string('email')->nullable();
    });
    config(['auth.providers.users.model' => User::class, 'y-site-kit.privacy.notification' => PrivacyTestErased::class]);
    app()->setLocale('sk');
    DataEraser::forgetParts();

    $this->user = User::forceCreate(['name' => 'Jana', 'email' => 'Jana@Example.test', 'password' => 'x']);
    $this->admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'x']);
    DB::table('email_logs')->insert([
        ['to' => 'jana@example.test', 'subject' => 'A', 'notification_class' => 'x', 'channel' => 'mail', 'sent_at' => now()],
        ['to' => 'iny@example.test', 'subject' => 'B', 'notification_class' => 'x', 'channel' => 'mail', 'sent_at' => now()],
    ]);
    DB::table('audit_logs')->insert([
        ['action' => 'updated', 'subject_type' => 'User', 'subject_id' => $this->user->id, 'user_id' => $this->admin->id, 'user_name' => 'Admin', 'created_at' => now()],
        ['action' => 'created', 'subject_type' => 'Page', 'subject_id' => 1, 'user_id' => $this->user->id, 'user_name' => 'Jana', 'created_at' => now()],
    ]);
    DB::table('bookings')->insert([
        ['user_id' => $this->user->id, 'name' => 'Jana', 'email' => null],
        ['user_id' => null, 'name' => 'Jana', 'email' => 'JANA@example.test'],
        ['user_id' => null, 'name' => 'Iný', 'email' => 'iny@example.test'],
    ]);

    DataEraser::part('bookings',
        count: fn (ErasureScope $scope) => $scope->rows('bookings')->count(),
        erase: fn (ErasureScope $scope) => $scope->rows('bookings')->update(['user_id' => null, 'name' => DataEraser::anonymousName(), 'email' => null]),
    );
    $this->afterRan = false;
    DataEraser::part('profile', null, fn () => null, after: fn () => $this->afterRan = true);
});

it('previews and erases the kit\'s data and the site\'s parts, and records it', function () {
    Notification::fake();

    expect(DataEraser::preview($this->user))->toBe(['account' => 1, 'emailLogs' => 1, 'bookings' => 2]);

    $summary = DataEraser::erase($this->user, null, DataErasure::REASON_ADMIN, $this->admin, 'jana@example.test');

    expect($summary)->toBe(['account' => 1, 'emailLogs' => 1, 'bookings' => 2])
        ->and(DB::table('users')->where('id', $this->user->id)->exists())->toBeFalse()
        ->and(DB::table('email_logs')->pluck('to')->all())->toBe(['iny@example.test'])
        ->and(DB::table('audit_logs')->where('subject_type', 'User')->exists())->toBeFalse()
        ->and(DB::table('audit_logs')->first())->user_id->toBeNull()->user_name->toBe('Vymazané')
        ->and(DB::table('bookings')->where('name', 'Vymazané')->count())->toBe(2)
        ->and(DB::table('bookings')->where('email', 'iny@example.test')->exists())->toBeTrue();

    $record = DataErasure::sole();
    expect($record->reason)->toBe('admin')
        ->and($record->summary)->toBe($summary)
        ->and($record->erased_by)->toBe($this->admin->id);

    Notification::assertSentOnDemand(PrivacyTestErased::class);
    expect($this->afterRan)->toBeTrue();
});

it('counts and erases the e-mails sent to the site\'s other records of the person', function () {
    Notification::fake();
    DB::table('email_logs')->insert(['to' => 'stara@example.test', 'subject' => 'C', 'notification_class' => 'x', 'channel' => 'mail', 'sent_at' => now(), 'notifiable_type' => 'Booking', 'notifiable_id' => 7]);
    DataEraser::notifiablesUsing(fn (ErasureScope $scope) => ['Booking' => [7]]);

    expect(DataEraser::preview($this->user)['emailLogs'])->toBe(2);

    DataEraser::erase($this->user, null, DataErasure::REASON_ADMIN);

    expect(DB::table('email_logs')->pluck('to')->all())->toBe(['iny@example.test']);
});

it('erases by e-mail alone, without an account', function () {
    Notification::fake();

    expect(DataEraser::preview(null, ' JANA@example.test '))->toBe(['account' => 0, 'emailLogs' => 1, 'bookings' => 1]);

    DataEraser::erase(null, 'jana@example.test', DataErasure::REASON_EMAIL_REQUEST);

    expect(DB::table('users')->count())->toBe(2)
        ->and(DB::table('bookings')->whereNull('email')->where('name', 'Jana')->count())->toBe(1);
    Notification::assertNothingSent();
});

it('also erases the log row of its own confirmation e-mail', function () {
    config(['y-site-kit.modules' => ['mail-log'], 'mail.default' => 'array']);

    DataEraser::erase($this->user, null, DataErasure::REASON_ADMIN, notifyEmail: 'Jana@Example.test');

    expect(DB::table('email_logs')->pluck('to')->all())->toBe(['iny@example.test']);
});

it('counts nothing when nothing matches', function () {
    expect(DataEraser::preview(null, 'nobody@example.test'))->toBe(['account' => 0, 'emailLogs' => 0, 'bookings' => 0]);
});
