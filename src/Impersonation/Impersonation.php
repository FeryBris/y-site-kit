<?php

namespace YSiteKit\Impersonation;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use YSiteKit\Modules;
use YSiteKit\Superadmin;

/**
 * "Prihlásiť sa ako" - a superadmin sees the site as another user without
 * knowing the password. The session keeps who started it; stop() signs the
 * superadmin back in. Never into another superadmin, never while already
 * on. ImpersonationStarted / ImpersonationStopped let the site log it.
 */
final class Impersonation
{
    private const SESSION_KEY = 'impersonator_id';

    private static bool $isSwitching = false;

    public static function allows(?Authenticatable $actor, Authenticatable $target): bool
    {
        return Modules::enabled(Modules::IMPERSONATION)
            && $actor !== null
            && Superadmin::is($actor)
            && ! Superadmin::is($target)
            && ! self::isActive()
            && ! (in_array(SoftDeletes::class, class_uses_recursive($target), true) && $target->trashed())
            && $actor->getAuthIdentifier() !== $target->getAuthIdentifier();
    }

    public static function start(Authenticatable $actor, Authenticatable $target): void
    {
        // Still as the superadmin: the site's log entry is theirs.
        Event::dispatch(new ImpersonationStarted($actor, $target));

        self::switchTo($target);
        request()->session()->put(self::SESSION_KEY, $actor->getAuthIdentifier());
    }

    /** Back to the superadmin - returns them, or null when nothing was going on. */
    public static function stop(): ?Authenticatable
    {
        $actor = self::impersonator();
        $target = Auth::guard('web')->user();
        request()->session()->forget(self::SESSION_KEY);

        if ($actor) {
            self::switchTo($actor);
            Event::dispatch(new ImpersonationStopped($actor, $target));
        }

        return $actor;
    }

    public static function isActive(): bool
    {
        // No request or session in commands and queue jobs.
        return app()->bound('request') && request()->hasSession() && request()->session()->has(self::SESSION_KEY);
    }

    /** The superadmin behind the current session, if any - still a superadmin. */
    public static function impersonator(): ?Authenticatable
    {
        $id = self::isActive() ? request()->session()->get(self::SESSION_KEY) : null;
        if (! $id) {
            return null;
        }

        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');
        $user = $model::query()->find($id);

        return $user && Superadmin::is($user) ? $user : null;
    }

    /** True while start() / stop() log the user in - not a login of its own (the site's Login listener). */
    public static function isSwitching(): bool
    {
        return self::$isSwitching;
    }

    private static function switchTo(Authenticatable $user): void
    {
        self::$isSwitching = true;
        try {
            Auth::guard('web')->login($user);
        } finally {
            self::$isSwitching = false;
        }
    }
}
