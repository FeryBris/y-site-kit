<?php

namespace YSiteKit\Health;

use Closure;
use Composer\InstalledVersions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;
use YSiteKit\SiteFeatures;

/**
 * The answer of GET /health/status, as the hub reads it (skeleton-inertia's
 * docs/HEALTH_STATUS.md): the envelope - version, features, status,
 * generatedAt, durationMs, checks - around the site's own parts.
 *
 * A site fills it through its SiteStatus (App\Support\SystemStatus);
 * HealthStatusController sends it.
 *
 * A part that throws is reported, becomes null and its check "error" - the
 * rest still comes.
 */
final class StatusResponse
{
    /** The format of the answer - raised only when a field is renamed or removed. */
    public const VERSION = 1;

    private const RANK = ['ok' => 0, 'warning' => 1, 'error' => 2];

    /** @var list<array{key: string, status: string, detail: ?string}> */
    private array $checks = [];

    /** @var array<string, mixed> */
    private array $parts = [];

    /** @param 'ok'|'warning'|'error' $status */
    public function check(string $key, string $status, ?string $detail = null): self
    {
        $this->checks[] = ['key' => $key, 'status' => $status, 'detail' => $detail];

        return $this;
    }

    /** A part of the answer under $name; a failure becomes the $check check, not a 500. */
    public function part(string $name, string $check, Closure $read): self
    {
        try {
            $this->parts[$name] = $read($this);
        } catch (Throwable $exception) {
            report($exception);
            $this->check($check, 'error', class_basename($exception));
            $this->parts[$name] = null;
        }

        return $this;
    }

    /** The worst check: error > warning > ok. */
    public function status(): string
    {
        return collect($this->checks)->pluck('status')
            ->sortByDesc(fn (string $status) => self::RANK[$status] ?? 0)
            ->first() ?? 'ok';
    }

    /** @return list<array{key: string, status: string, detail: ?string}> */
    public function checks(): array
    {
        return $this->checks;
    }

    /** @return array<string, mixed> the parts by name, a failed one null */
    public function parts(): array
    {
        return $this->parts;
    }

    /** "0.24.0" from Composer's installed versions, or null (a path install). */
    public static function kitVersion(): ?string
    {
        try {
            $version = InstalledVersions::getPrettyVersion('ferybris/y-site-kit');
        } catch (\OutOfBoundsException) {
            return null;
        }

        return $version !== null && preg_match('/^v?(\d+\.\d+\.\d+)$/', $version, $match) ? $match[1] : null;
    }

    public function toResponse(Request $request): JsonResponse
    {
        return response()->json([
            'version' => self::VERSION,
            // The shared features (the hub's Projects & rules table).
            'features' => SiteFeatures::list(),
            // The kit's version the site runs - the hub flags a site behind.
            'kitVersion' => self::kitVersion(),
            'status' => $this->status(),
            'generatedAt' => now()->toIso8601String(),
            'durationMs' => self::durationMs($request),
            'checks' => $this->checks,
            ...$this->parts,
        ], headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * The request's time inside PHP so far - booting the app included (from
     * public/index.php), the network and the hosting's wait for a free PHP
     * process not.
     */
    public static function durationMs(Request $request): int
    {
        $start = defined('LARAVEL_START') ? LARAVEL_START : (float) $request->server('REQUEST_TIME_FLOAT', microtime(true));

        return (int) round((microtime(true) - $start) * 1000);
    }
}
