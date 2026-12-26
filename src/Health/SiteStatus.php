<?php

namespace YSiteKit\Health;

use Closure;
use LogicException;

/**
 * The site's state, read in one place for everything that shows it: GET
 * /health/status for the monitoring hub, the admin's system page, the site
 * check. A site extends it as App\Support\SystemStatus and adds its checks and
 * parts in collect():
 *
 *     protected function collect(): void
 *     {
 *         $this->check('debug', config('app.debug') ? 'warning' : 'ok');
 *         $this->part('app', 'app', fn () => $this->app());
 *     }
 *
 * Each part is read on its own: one that fails is null with its check
 * "error", the rest still comes.
 */
abstract class SiteStatus
{
    private ?StatusResponse $response = null;

    /** Adds the site's checks and parts, in the order the answer lists them. */
    abstract protected function collect(): void;

    /** A fresh reading, as /health/status sends it. */
    public function response(): StatusResponse
    {
        $this->response = $response = new StatusResponse;

        try {
            $this->collect();
        } finally {
            $this->response = null;
        }

        return $response;
    }

    /**
     * A fresh reading for pages of the site's own (the admin's system page).
     *
     * @return array{status: string, checks: list<array{key: string, status: string, detail: ?string}>, parts: array<string, mixed>}
     */
    public function read(): array
    {
        $response = $this->response();

        return ['status' => $response->status(), 'checks' => $response->checks(), 'parts' => $response->parts()];
    }

    /** @param 'ok'|'warning'|'error' $status */
    protected function check(string $key, string $status, ?string $detail = null): void
    {
        $this->reading()->check($key, $status, $detail);
    }

    /** A part of the answer under $name; a failure becomes the $check check, not a 500. */
    protected function part(string $name, string $check, Closure $read): void
    {
        $this->reading()->part($name, $check, $read);
    }

    private function reading(): StatusResponse
    {
        return $this->response ?? throw new LogicException('check() and part() belong in collect().');
    }
}
