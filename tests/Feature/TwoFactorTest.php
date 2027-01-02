<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use YSiteKit\TwoFactor\Totp;
use YSiteKit\TwoFactor\TwoFactor;

class TwoFactorTestCode extends BaseNotification
{
    public function __construct(public string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->line($this->code);
    }
}

class TwoFactorTestUser extends User
{
    use Notifiable;

    protected $table = 'users';

    protected $casts = ['two_factor_recovery_codes' => 'array', 'two_factor_confirmed_at' => 'datetime'];
}

beforeEach(function () {
    $this->loadLaravelMigrations();
    Schema::table('users', function (Blueprint $table) {
        $table->boolean('is_superadmin')->default(false);
        $table->text('two_factor_secret')->nullable();
        $table->string('two_factor_method')->default('app');
        $table->text('two_factor_recovery_codes')->nullable();
        $table->timestamp('two_factor_confirmed_at')->nullable();
        $table->unsignedBigInteger('two_factor_last_step')->nullable();
    });
    config(['y-site-kit.two_factor.notification' => TwoFactorTestCode::class]);
    app()->setLocale('sk');

    $this->user = TwoFactorTestUser::forceCreate(['name' => 'Jana', 'email' => 'jana@example.test', 'password' => 'x']);
    $this->twoFactor = app(TwoFactor::class);
});

it('turns on with the first code from the app and accepts each code once', function () {
    $this->twoFactor->start($this->user);
    expect(TwoFactor::isEnabled($this->user))->toBeFalse()
        ->and($this->twoFactor->confirm($this->user, '000000'))->toBeNull();

    $codes = $this->twoFactor->confirm($this->user, Totp::at($this->user->two_factor_secret, intdiv(time(), Totp::PERIOD) - 1));

    expect($codes)->toHaveCount(8)
        ->and(TwoFactor::isEnabled($this->user->fresh()))->toBeTrue();

    // The same step again - refused (no replay); the current one passes once.
    $now = Totp::at($this->user->two_factor_secret, intdiv(time(), Totp::PERIOD));
    expect($this->twoFactor->acceptCode($this->user, $now))->toBeTrue()
        ->and($this->twoFactor->acceptCode($this->user, $now))->toBeFalse();
});

it('uses a backup code up', function () {
    $this->twoFactor->start($this->user);
    $codes = $this->twoFactor->confirm($this->user, Totp::at($this->user->two_factor_secret, intdiv(time(), Totp::PERIOD)));

    expect($this->twoFactor->acceptRecoveryCode($this->user, strtoupper($codes[0])))->toBeTrue()
        ->and($this->twoFactor->acceptRecoveryCode($this->user, $codes[0]))->toBeFalse()
        ->and($this->user->fresh()->two_factor_recovery_codes)->toHaveCount(7);
});

it('sends an e-mail code that works once, and stops after five', function () {
    Notification::fake();
    $this->twoFactor->start($this->user, TwoFactor::METHOD_EMAIL);

    $code = null;
    Notification::assertSentTo($this->user, TwoFactorTestCode::class, function ($n) use (&$code) {
        $code = $n->code;

        return true;
    });

    expect($this->twoFactor->confirm($this->user, $code))->toHaveCount(8)
        ->and($this->twoFactor->acceptCode($this->user, $code))->toBeFalse();

    foreach (range(1, 4) as $i) {
        $this->twoFactor->sendEmailCode($this->user);
    }
    expect(fn () => $this->twoFactor->sendEmailCode($this->user))
        ->toThrow(ValidationException::class, 'Kódov sme poslali príliš veľa');
});

/** Two-factor by e-mail on, then the codes of $count more e-mails. */
function twoFactorEmailCodes(object $test, int $count): array
{
    Notification::fake();
    $test->twoFactor->start($test->user, TwoFactor::METHOD_EMAIL);
    $codes = [];
    Notification::assertSentTo($test->user, TwoFactorTestCode::class, function ($n) use (&$codes) {
        $codes[] = $n->code;

        return true;
    });
    $test->twoFactor->confirm($test->user, $codes[0]);

    foreach (range(1, $count) as $i) {
        $test->twoFactor->sendEmailCode($test->user);
    }

    $codes = [];
    Notification::assertSentTo($test->user, TwoFactorTestCode::class, function ($n) use (&$codes) {
        $codes[] = $n->code;

        return true;
    });

    return array_slice($codes, 1);
}

it('lets an e-mailed code expire after 10 minutes', function () {
    [$code] = twoFactorEmailCodes($this, 1);

    $this->travel(TwoFactor::EMAIL_CODE_MINUTES + 1)->minutes();

    expect($this->twoFactor->acceptCode($this->user, $code))->toBeFalse();
});

it('takes an e-mailed code until it expires', function () {
    [$code] = twoFactorEmailCodes($this, 1);

    $this->travel(TwoFactor::EMAIL_CODE_MINUTES - 1)->minutes();

    expect($this->twoFactor->acceptCode($this->user, $code))->toBeTrue();
});

it('takes only the newest e-mailed code', function () {
    [$old, $new] = twoFactorEmailCodes($this, 2);

    expect($old)->not->toBe($new)
        ->and($this->twoFactor->acceptCode($this->user, $old))->toBeFalse()
        ->and($this->twoFactor->acceptCode($this->user, $new))->toBeTrue();
});

it('offers superadmins the app only', function () {
    expect(TwoFactor::methodsFor($this->user))->toBe([TwoFactor::METHOD_APP, TwoFactor::METHOD_EMAIL]);

    $this->user->forceFill(['is_superadmin' => true])->save();
    expect(TwoFactor::methodsFor($this->user))->toBe([TwoFactor::METHOD_APP])
        ->and(TwoFactor::isEnoughForSuperadmin($this->user))->toBeFalse();
});

it('trusts a browser until the secret changes', function () {
    $this->twoFactor->start($this->user);
    $this->twoFactor->trustBrowser($this->user);
    $value = collect(Cookie::getQueuedCookies())->firstWhere(fn ($c) => $c->getName() === TwoFactor::TRUST_COOKIE)->getValue();
    $request = Request::create('/', cookies: [TwoFactor::TRUST_COOKIE => $value]);

    expect($this->twoFactor->isTrustedBrowser($request, $this->user))->toBeTrue();

    $this->twoFactor->start($this->user);
    expect($this->twoFactor->isTrustedBrowser($request, $this->user))->toBeFalse();
});

it('is switched by TWO_FACTOR_ENABLED', function () {
    expect(TwoFactor::isOn())->toBeTrue();

    config(['y-site-kit.two_factor.enabled' => false]);
    expect(TwoFactor::isOn())->toBeFalse();
});

it('draws the QR code', function () {
    $this->twoFactor->start($this->user);

    expect($this->twoFactor->qrSvg($this->user))->toStartWith('<?xml')->toContain('<svg');
});
