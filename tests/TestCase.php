<?php

namespace YSiteKit\Tests;

use hisorange\BrowserDetect\ServiceProvider;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase as Orchestra;
use YSiteKit\Health\HealthStatusController;
use YSiteKit\Tests\Fixtures\TestSystemStatus;
use YSiteKit\YSiteKitServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [YSiteKitServiceProvider::class, ServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('services.health_status.class', TestSystemStatus::class);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function defineRoutes($router): void
    {
        Route::get('/health/status', HealthStatusController::class)->name('health.status');
    }
}
