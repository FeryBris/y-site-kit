<?php

namespace YSiteKit\Tests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase as Orchestra;
use YSiteKit\Health\StatusGate;
use YSiteKit\Health\StatusResponse;
use YSiteKit\YSiteKitServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [YSiteKitServiceProvider::class];
    }

    protected function defineRoutes($router): void
    {
        // A site's /health/status built on the kit, as the projects do.
        Route::get('/health/status', function (Request $request) {
            StatusGate::authorize($request);

            return (new StatusResponse)
                ->check('debug', 'ok')
                ->part('app', 'app', fn () => ['name' => 'Test'])
                ->part('queue', 'queue', fn (StatusResponse $status) => tap(['failed' => 1], fn () => $status->check('failedJobs', 'warning', '1 failed')))
                ->part('broken', 'disk', fn () => throw new \RuntimeException('no disk'))
                ->toResponse($request);
        })->name('health.status');
    }
}
