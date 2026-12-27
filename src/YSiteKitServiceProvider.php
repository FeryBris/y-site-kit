<?php

namespace YSiteKit;

use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance as FrameworkMaintenance;
use Illuminate\Support\ServiceProvider;
use YSiteKit\Console\GenerateHealthStatusToken;
use YSiteKit\Health\SiteStatus;
use YSiteKit\Maintenance\PreventRequestsDuringMaintenance;

/**
 * Registers `health:token`, the kit's config (y-site-kit.php: the modules
 * the site uses) and SiteStatus as the site's own class:
 * App\Support\SystemStatus, or `services.health_status.class`.
 */
class YSiteKitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/y-site-kit.php', 'y-site-kit');

        $this->app->bind(SiteStatus::class, fn ($app) => $app->make(
            config('services.health_status.class') ?: 'App\\Support\\SystemStatus'
        ));

        // With the maintenance module, the kit's middleware in Laravel's place.
        $this->app->bind(FrameworkMaintenance::class, fn ($app) => Modules::enabled(Modules::MAINTENANCE)
            ? $app->make(PreventRequestsDuringMaintenance::class)
            : $app->build(FrameworkMaintenance::class));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'y-site-kit');

        if ($this->app->runningInConsole()) {
            $this->commands([GenerateHealthStatusToken::class]);
            $this->publishes([__DIR__.'/../config/y-site-kit.php' => config_path('y-site-kit.php')], 'y-site-kit-config');
            // For a new site; one that has the table keeps its own migration.
            $this->publishesMigrations([__DIR__.'/../database/migrations' => database_path('migrations')], 'y-site-kit-migrations');
        }
    }
}
