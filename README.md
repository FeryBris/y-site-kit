# y-site-kit

The code the owner's Laravel sites share, so a fix is one release instead of a copy in every project:

- `YSiteKit\Health\StatusGate` - who may read `GET /health/status`: the `HEALTH_STATUS_TOKEN` bearer token, only from `HEALTH_STATUS_IPS` when it's set (404 without a token or from another IP, 401 for a wrong token).
- `YSiteKit\Health\StatusResponse` - the answer's envelope the monitoring hub reads (`version`, `features`, `status`, `generatedAt`, `durationMs`, `checks`) around the site's own parts; a failing part becomes an error check, not a 500.
- `YSiteKit\SiteFeatures` - the shared features the site has, as the hub's acronyms, from its routes and a few files.
- `YSiteKit\DeployedCommit` - the commit the site runs, read from `.git` without running git.
- `php artisan health:token` - sets `HEALTH_STATUS_TOKEN` in `.env`.

The answer's shape is documented in skeleton-inertia's `docs/HEALTH_STATUS.md`.

## Install

```json
"repositories": [{ "type": "vcs", "url": "https://github.com/FeryBris/y-site-kit" }],
"require": { "ferybris/y-site-kit": "^0.1" }
```

The site keeps `services.health_status.token` / `.ips` in `config/services.php` and its own route:

```php
public function __invoke(Request $request): JsonResponse
{
    StatusGate::authorize($request);

    return (new StatusResponse)
        ->part('app', 'app', fn (StatusResponse $status) => $this->app($status))
        // ...
        ->toResponse($request);
}
```

## Release

Run `vendor/bin/pest`, then tag (`git tag v0.1.1`) and push the tag; the sites pick it up with `composer update ferybris/y-site-kit`. Within `StatusResponse::VERSION` only add fields.
