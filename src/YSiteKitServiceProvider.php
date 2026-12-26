<?php

namespace YSiteKit;

use Illuminate\Support\ServiceProvider;
use YSiteKit\Console\GenerateHealthStatusToken;
use YSiteKit\Health\SiteStatus;

/**
 * Registers `health:token`, and SiteStatus as the site's own class:
 * App\Support\SystemStatus, or `services.health_status.class`.
 */
class YSiteKitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SiteStatus::class, fn ($app) => $app->make(
            config('services.health_status.class') ?: 'App\\Support\\SystemStatus'
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([GenerateHealthStatusToken::class]);
        }
    }
}
