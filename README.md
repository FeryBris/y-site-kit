# y-site-kit

The code the owner's Laravel sites share, so a fix is one release instead of a copy in every project:

- `YSiteKit\Health\SiteStatus` - the site's state read in one place: the site extends it as `App\Support\SystemStatus` and adds its checks and parts in `collect()`; `read()` gives them to the site's own pages (the admin's system page), `response()` to the hub.
- `YSiteKit\Health\HealthStatusController` - `GET /health/status`: `StatusGate`, then the site's `SystemStatus` as JSON.
- `YSiteKit\Health\StatusGate` - who may read it: the `HEALTH_STATUS_TOKEN` bearer token, only from `HEALTH_STATUS_IPS` when it's set (404 without a token or from another IP, 401 for a wrong token).
- `YSiteKit\Health\StatusResponse` - the answer's envelope the monitoring hub reads (`version`, `features`, `status`, `generatedAt`, `durationMs`, `checks`) around the site's parts; a failing part becomes an error check, not a 500.
- `YSiteKit\SiteFeatures` - the shared features the site has, as the hub's acronyms, from its routes and a few files.
- `YSiteKit\DeployedCommit` - the commit the site runs, read from `.git` without running git.
- `php artisan health:token` - sets `HEALTH_STATUS_TOKEN` in `.env`.

The answer's shape is documented in skeleton-inertia's `docs/HEALTH_STATUS.md`.

## Install

```json
"repositories": [{ "type": "vcs", "url": "https://github.com/FeryBris/y-site-kit" }],
"require": { "ferybris/y-site-kit": "^0.2" }
```

The site keeps `services.health_status.token` / `.ips` in `config/services.php`, writes `App\Support\SystemStatus` (another class: `services.health_status.class`) and routes to the package's controller:

```php
final class SystemStatus extends SiteStatus
{
    protected function collect(): void
    {
        $this->check('debug', config('app.debug') ? 'warning' : 'ok');
        $this->part('app', 'app', fn () => $this->app());
        // ...
    }
}
```

```php
Route::get('/health/status', HealthStatusController::class)
    ->withoutMiddleware('web')
    ->middleware('throttle:30,1,health-status')
    ->name('health.status');
```

with `health/status` in `preventRequestsDuringMaintenance(except: [...])`.

## Release

Run `vendor/bin/pest`, then tag (`git tag v0.1.1`) and push the tag; the sites pick it up with `composer update ferybris/y-site-kit`. Within `StatusResponse::VERSION` only add fields.
