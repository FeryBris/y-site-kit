<?php

namespace YSiteKit\Tests;

use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase as Orchestra;
use YSiteKit\Health\HealthStatusController;
use YSiteKit\Tests\Fixtures\TestSystemStatus;
use YSiteKit\YSiteKitServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [YSiteKitServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('services.health_status.class', TestSystemStatus::class);
    }

    protected function defineRoutes($router): void
    {
        Route::get('/health/status', HealthStatusController::class)->name('health.status');
    }
}
