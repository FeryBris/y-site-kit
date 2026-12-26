<?php

namespace YSiteKit\Health;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;
use YSiteKit\Modules;
use YSiteKit\Scheduler\SchedulerHeartbeat;

/**
 * What must work for the site to work: the database answers, the cache
 * stores, and with the scheduler module the cron isn't stale. GET /health
 * (HealthController) and the site's SystemStatus.
 */
final class HealthChecks
{
    /** @return array<string, bool> check => passed */
    public static function run(): array
    {
        $checks = [
            'database' => self::passes(fn () => DB::select('select 1')),
            'cache' => self::passes(function () {
                Cache::put('health-check', $value = (string) microtime(true), 60);

                return Cache::get('health-check') === $value;
            }),
        ];

        if (Modules::enabled(Modules::SCHEDULER)) {
            $checks['scheduler'] = ! SchedulerHeartbeat::isStale();
        }

        return $checks;
    }

    /** @return list<string> the checks that failed */
    public static function failed(): array
    {
        return array_keys(array_filter(self::run(), fn (bool $passed) => ! $passed));
    }

    private static function passes(callable $check): bool
    {
        try {
            return $check() !== false;
        } catch (Throwable) {
            return false;
        }
    }
}
