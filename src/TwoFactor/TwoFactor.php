<?php

namespace YSiteKit\TwoFactor;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use YSiteKit\Superadmin;

/**
 * Two-factor login: after the password a code from an authenticator app
 * (Totp) or one sent by e-mail. Turned on in Profil > Moje údaje - "Zapnúť"
 * stores a secret (for e-mail too: the browser trust below is tied to it), the
 * first code confirms it, and 8 single-use backup codes are shown once. A
 * browser can be trusted for 30 days (a cookie tied to the secret, so turning
 * it off or a reset ends the trust). Secret and codes are encrypted (the site's User
 * casts); the code e-mail is the site's (two_factor.notification). Superadmins must have it, with the app: an e-mail code is only as
 * safe as the mailbox.
 */
class TwoFactor
{
    public const TRUST_COOKIE = 'two_factor_trusted';

    public const TRUST_DAYS = 30;

    public const METHOD_APP = 'app';

    public const METHOD_EMAIL = 'email';

    public const EMAIL_CODE_MINUTES = 10;

    private const RECOVERY_CODES = 8;

    /** E-mail codes per user in EMAIL_LIMIT_SECONDS - a login and a few resends. */
    private const EMAIL_LIMIT = 5;

    private const EMAIL_LIMIT_SECONDS = 600;

    /** Two-factor login for the site at all (y-site-kit.two_factor.enabled, TWO_FACTOR_ENABLED). */
    public static function isOn(): bool
    {
        return (bool) config('y-site-kit.two_factor.enabled', true);
    }

    public static function isEnabled(Model $user): bool
    {
        return $user->two_factor_confirmed_at !== null && filled($user->two_factor_secret);
    }

    /** @return list<string> */
    public static function methodsFor(Model $user): array
    {
        return Superadmin::is($user) ? [self::METHOD_APP] : [self::METHOD_APP, self::METHOD_EMAIL];
    }

    /** What AdminMiddleware asks of a superadmin. */
    public static function isEnoughForSuperadmin(Model $user): bool
    {
        return self::isEnabled($user) && $user->two_factor_method !== self::METHOD_EMAIL;
    }

    /**
     * "Zapnúť": a new secret, not in use until confirmed with a code - from
     * the app, or the one this sends by e-mail.
     */
    public function start(Model $user, string $method = self::METHOD_APP): void
    {
        $user->forceFill([
            'two_factor_secret' => Totp::generateSecret(),
            'two_factor_method' => $method,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
        ])->save();

        if ($method === self::METHOD_EMAIL) {
            $this->sendEmailCode($user);
        }
    }

    /**
     * A new code by e-mail, replacing the last one. Only its hash is kept.
     *
     * @throws ValidationException when too many were asked for
     */
    public function sendEmailCode(Model $user): void
    {
        $limitKey = "two-factor-email:{$user->id}";

        if (RateLimiter::tooManyAttempts($limitKey, self::EMAIL_LIMIT)) {
            throw ValidationException::withMessages([
                'code' => __('y-site-kit::two-factor.code_wait', ['minutes' => max(1, (int) ceil(RateLimiter::availableIn($limitKey) / 60))]),
            ]);
        }

        RateLimiter::hit($limitKey, self::EMAIL_LIMIT_SECONDS);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put($this->emailCodeKey($user), $this->emailCodeHash($user, $code), now()->addMinutes(self::EMAIL_CODE_MINUTES));

        $notification = config('y-site-kit.two_factor.notification');
        $user->notifyNow(new $notification($code));
    }

    /**
     * The first code turns it on.
     *
     * @return list<string>|null the backup codes, or null for a wrong code
     */
    public function confirm(Model $user, string $code): ?array
    {
        if (! $user->two_factor_secret || self::isEnabled($user) || ! $this->acceptCode($user, $code)) {
            return null;
        }

        $codes = $this->newRecoveryCodes();
        $user->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => $codes])->save();

        return $codes;
    }

    public function disable(Model $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_method' => self::METHOD_APP,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();
    }

    /** @return list<string> */
    public function regenerateRecoveryCodes(Model $user): array
    {
        $codes = $this->newRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $codes])->save();

        return $codes;
    }

    /**
     * The code by the user's method, at most once each: an e-mail code is
     * forgotten, for the app's the step is remembered.
     */
    public function acceptCode(Model $user, string $code): bool
    {
        $code = (string) preg_replace('/\s+/', '', $code);

        if ($user->two_factor_method === self::METHOD_EMAIL) {
            $stored = Cache::get($this->emailCodeKey($user));

            if (! is_string($stored) || ! hash_equals($stored, $this->emailCodeHash($user, $code))) {
                return false;
            }

            Cache::forget($this->emailCodeKey($user));

            return true;
        }

        $secret = (string) $user->two_factor_secret;
        $now = intdiv(time(), Totp::PERIOD);

        foreach ([0, -1, 1] as $offset) {
            $step = $now + $offset;

            if ($step <= (int) $user->two_factor_last_step) {
                continue;
            }

            if (hash_equals(Totp::at($secret, $step), $code)) {
                $user->forceFill(['two_factor_last_step' => $step])->save();

                return true;
            }
        }

        return false;
    }

    /** A backup code - used up by using it. */
    public function acceptRecoveryCode(Model $user, string $code): bool
    {
        $code = Str::lower(trim($code));
        $codes = $user->two_factor_recovery_codes ?? [];

        foreach ($codes as $index => $stored) {
            if (hash_equals($stored, $code)) {
                unset($codes[$index]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

                return true;
            }
        }

        return false;
    }

    /** The QR code the app scans, as inline SVG. */
    public function qrSvg(Model $user): string
    {
        $uri = Totp::uri((string) $user->two_factor_secret, $user->email, (string) config('app.name'));

        // endroid/qr-code 6 takes the options in the constructor; 5 (PHP 8.3 hosts) is fluent.
        $builder = method_exists(Builder::class, 'create')
            ? Builder::create()->writer(new SvgWriter)->data($uri)->size(200)->margin(0)
            : new Builder(writer: new SvgWriter, data: $uri, size: 200, margin: 0);

        return $builder->build()->getString();
    }

    public function trustBrowser(Model $user): void
    {
        $expires = now()->addDays(self::TRUST_DAYS)->getTimestamp();

        Cookie::queue(Cookie::make(
            self::TRUST_COOKIE,
            "{$user->id}|{$expires}|{$this->trustSignature($user, $expires)}",
            self::TRUST_DAYS * 24 * 60,
            httpOnly: true,
        ));
    }

    public function isTrustedBrowser(Request $request, Model $user): bool
    {
        $parts = explode('|', (string) $request->cookie(self::TRUST_COOKIE));

        if (count($parts) !== 3 || (int) $parts[0] !== $user->id || (int) $parts[1] < time()) {
            return false;
        }

        return hash_equals($this->trustSignature($user, (int) $parts[1]), $parts[2]);
    }

    private function emailCodeKey(Model $user): string
    {
        return "two-factor-email-code:{$user->id}";
    }

    private function emailCodeHash(Model $user, string $code): string
    {
        return hash_hmac('sha256', "{$user->id}|{$code}", (string) config('app.key'));
    }

    private function trustSignature(Model $user, int $expires): string
    {
        return hash_hmac('sha256', "{$user->id}|{$expires}|".$user->two_factor_secret, (string) config('app.key'));
    }

    /** @return list<string> e.g. "k4m2-9xqp" */
    private function newRecoveryCodes(): array
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';

        return array_map(function () use ($alphabet) {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }

            return substr($code, 0, 4).'-'.substr($code, 4);
        }, range(1, self::RECOVERY_CODES));
    }
}
