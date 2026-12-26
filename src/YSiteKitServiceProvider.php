<?php

namespace YSiteKit;

use Illuminate\Support\ServiceProvider;
use YSiteKit\Console\GenerateHealthStatusToken;

/** Registers `health:token`. The rest is plain classes the site calls. */
class YSiteKitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([GenerateHealthStatusToken::class]);
        }
    }
}
