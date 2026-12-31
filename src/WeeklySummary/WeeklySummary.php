<?php

namespace YSiteKit\WeeklySummary;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Route;
use Throwable;
use YSiteKit\Superadmin;
use YSiteKit\WeeklySummary\Sections\PageViewsSection;
use YSiteKit\WeeklySummary\Sections\SearchStatsSection;

/**
 * The summary e-mail for the client's admins (the weekly-summary module):
 * Monday morning the week that ended, or - `weekly_summary.period` 'month' -
 * on the 1st the month that ended (SummaryPeriod) - the site's sections
 * (`weekly_summary.providers`, WeeklySummary::add()) then the kit's for its
 * enabled modules (page views, search stats). Nothing from the admin's
 * Systém (errors, logs, checks) - the summary goes to clients (owner, 2026-12-31). One e-mail
 * per recipient - the users whose role holds `permission`; none when every
 * section is empty. weekly-summary:send, the preview route
 * (WeeklySummaryPreviewController) and `--preview` show it first.
 */
final class WeeklySummary
{
    /** The kit's sections by their `builtin` name. */
    public const BUILTIN = [
        'page-views' => PageViewsSection::class,
        'search-stats' => SearchStatsSection::class,
    ];

    /** @var list<class-string<SummaryProvider>|SummaryProvider> */
    private static array $added = [];

    /** A site's section (a service provider's boot()). */
    public static function add(string|SummaryProvider $provider): void
    {
        self::$added[] = $provider;
    }

    public static function flush(): void
    {
        self::$added = [];
    }

    /** @return list<SummaryProvider> The site's sections first, then the kit's. */
    public static function providers(): array
    {
        $builtin = array_map(fn (string $name) => self::BUILTIN[$name] ?? null, (array) config('y-site-kit.weekly_summary.builtin', array_keys(self::BUILTIN)));

        return array_values(array_map(
            fn ($provider) => is_string($provider) ? app($provider) : $provider,
            array_filter([...(array) config('y-site-kit.weekly_summary.providers', []), ...self::$added, ...$builtin]),
        ));
    }

    /**
     * The recipient's sections, empty ones left out. A section that fails
     * is reported and left out - one broken provider doesn't stop the e-mail.
     *
     * @return list<SummarySection>
     */
    public static function sections(SummaryPeriod $period, Model $recipient): array
    {
        $sections = [];

        foreach (self::providers() as $provider) {
            try {
                $section = $provider->section($period, $recipient);
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            if ($section && ! $section->isEmpty()) {
                $sections[] = $section;
            }
        }

        return $sections;
    }

    /**
     * Who gets it: `weekly_summary.recipients` (a callable returning users)
     * when set; else the users whose role holds `permission` (the access
     * module's roles.permissions). Superadmins (Superadmin::is) are left
     * out - also when they hold a receiving role - unless
     * `include_superadmins`. Each needs an e-mail address.
     *
     * @return Collection<int, Model>
     */
    public static function recipients(): Collection
    {
        $callable = config('y-site-kit.weekly_summary.recipients');

        if ($callable) {
            $users = collect(is_string($callable) && class_exists($callable) ? app($callable)() : call_user_func($callable));
        } else {
            /** @var class-string<Model> $model */
            $model = config('y-site-kit.weekly_summary.user_model') ?: config('auth.providers.users.model');
            if (! $model || ! method_exists($model, 'roles')) {
                return collect();
            }

            $permission = (string) config('y-site-kit.weekly_summary.permission', 'receive-weekly-summary');
            $users = $model::query()
                ->where(fn (Builder $query) => $query
                    ->whereHas('roles.permissions', fn (Builder $query) => $query->where('name', $permission))
                    ->when(config('y-site-kit.weekly_summary.include_superadmins', false), fn (Builder $query) => $query->orWhere('is_superadmin', true)))
                ->get();
        }

        $superadmins = (bool) config('y-site-kit.weekly_summary.include_superadmins', false);

        return $users->filter(fn ($user) => $user instanceof Model && filled($user->getAttribute('email'))
            && ($superadmins || ! ($user instanceof Authenticatable && Superadmin::is($user))))->values();
    }

    /** The kit's text - the site's own (`weekly-summary.*` in its lang files) first. */
    public static function text(string $key, array $replace = []): string
    {
        $own = "weekly-summary.{$key}";

        return Lang::has($own) ? __($own, $replace) : __("y-site-kit::weekly-summary.{$key}", $replace);
    }

    /** A built-in section's admin page (`weekly_summary.links`: name => route), null without one. */
    public static function link(string $name): ?string
    {
        $route = config("y-site-kit.weekly_summary.links.{$name}");

        return is_string($route) && Route::has($route) ? route($route) : null;
    }

    /** "+12 %" / "-5 %" / "" against the week (or month - the site's period, or $period's) before. */
    public static function change(int $now, int $before, ?SummaryPeriod $period = null): string
    {
        if ($before === 0) {
            return '';
        }

        $percent = (int) round(($now - $before) / $before * 100);

        return ' ('.($percent > 0 ? '+' : '').$percent.' % '.self::text('vs_before.'.($period->unit ?? SummaryPeriod::configured())).')';
    }

    /**
     * A text for the Markdown e-mail with Markdown's characters escaped - a
     * visitor's search ("[click](https://...)") stays plain text.
     */
    public static function markdown(string $text): string
    {
        return (string) preg_replace('/([\\`*_{}\[\]()#+\-.!<>|~])/', '\\\\$1', $text);
    }
}
