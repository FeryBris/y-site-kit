<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use YSiteKit\Mail\EmailLog;

class MailLogTestUser extends User
{
    use Notifiable;

    protected $table = 'users';
}

class MailLogTestNotification extends Notification
{
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Heslo zmenené')->line('Hi');
    }
}

class MailLogTestMail extends Mailable
{
    public function build(): static
    {
        return $this->subject('Nová prihláška')->html('<p>Hi</p>');
    }
}

beforeEach(function () {
    $this->loadLaravelMigrations();
    $migration = require __DIR__.'/../../database/migrations/create_email_logs_table.php';
    $migration->up();
    config(['y-site-kit.modules' => ['mail-log'], 'mail.default' => 'array']);
    $this->user = MailLogTestUser::forceCreate(['name' => 'M', 'email' => 'm@example.test', 'password' => 'x']);
});

it('records a mail notification once, with whom it went to', function () {
    $this->user->notify(new MailLogTestNotification);

    expect(EmailLog::count())->toBe(1);
    $log = EmailLog::first();
    expect($log->notification_class)->toBe(MailLogTestNotification::class)
        ->and($log->to)->toBe('m@example.test')
        ->and($log->subject)->toBe('Heslo zmenené')
        ->and($log->notifiable_id)->toBe($this->user->id)
        ->and(EmailLog::sentRecently($this->user, MailLogTestNotification::class, 5))->toBeTrue()
        ->and(EmailLog::sentRecently($this->user, MailLogTestMail::class, 5))->toBeFalse();
});

it('records a Mailable', function () {
    Mail::to(['a@example.test', 'b@example.test'])->send(new MailLogTestMail);

    $log = EmailLog::sole();
    expect($log->notification_class)->toBe(MailLogTestMail::class)
        ->and($log->to)->toBe('a@example.test, b@example.test')
        ->and($log->subject)->toBe('Nová prihláška')
        ->and($log->notifiable_id)->toBeNull();
});

it('records nothing without the module', function () {
    config(['y-site-kit.modules' => []]);
    $this->user->notify(new MailLogTestNotification);
    Mail::to('a@example.test')->send(new MailLogTestMail);

    expect(EmailLog::count())->toBe(0);
});

it('prunes the entries older than the retention', function () {
    config(['y-site-kit.mail_log.retention_months' => 6]);
    EmailLog::create(['notification_class' => 'X', 'sent_at' => now()->subMonths(7)]);
    EmailLog::create(['notification_class' => 'X', 'sent_at' => now()->subMonths(5)]);

    expect(EmailLog::pruneOld())->toBe(1)->and(EmailLog::count())->toBe(1);
});
