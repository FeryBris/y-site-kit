<?php

namespace YSiteKit\Passwords;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Lang;
use YSiteKit\Modules;

/**
 * Refuses a password from the weak-password list - when enforced, for
 * accounts with admin access. Others may keep it; hint() says it's weak.
 */
class NotWeakPassword implements ValidationRule
{
    public function __construct(private readonly bool $isEnforced = true) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->isEnforced && Modules::enabled(Modules::WEAK_PASSWORDS) && WeakPassword::isWeak((string) $value)) {
            $fail(self::text('weak'));
        }
    }

    /** The advice for an account it isn't enforced for, or null. */
    public static function hint(?string $password): ?string
    {
        return Modules::enabled(Modules::WEAK_PASSWORDS) && WeakPassword::isWeak($password)
            ? self::text('weak_hint')
            : null;
    }

    /** The site's own text (messages.auth.weak_password[_hint], editable where the site edits its texts), else the kit's. */
    private static function text(string $key): string
    {
        $own = 'messages.auth.'.($key === 'weak' ? 'weak_password' : 'weak_password_hint');

        return Lang::has($own) ? __($own) : __('y-site-kit::passwords.'.$key);
    }
}
