<?php

namespace YSiteKit\Passwords;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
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
            $fail(__('y-site-kit::passwords.weak'));
        }
    }

    /** The advice for an account it isn't enforced for, or null. */
    public static function hint(?string $password): ?string
    {
        return Modules::enabled(Modules::WEAK_PASSWORDS) && WeakPassword::isWeak($password)
            ? __('y-site-kit::passwords.weak_hint')
            : null;
    }
}
