<?php

namespace YSiteKit\WebVitals;

/**
 * The three Core Web Vitals and how a value is kept: in a bucket of a
 * fixed histogram (the thresholds are bucket edges), so a day's p75 can be
 * worked out from counts alone - no single visit is stored.
 */
final class Metric
{
    public const LCP = 'LCP';

    public const CLS = 'CLS';

    public const INP = 'INP';

    public const GOOD = 'good';

    public const NEEDS_IMPROVEMENT = 'needs-improvement';

    public const POOR = 'poor';

    /** Bucket edges (LCP and INP in ms, CLS unitless); the last bucket is open-ended. */
    private const EDGES = [
        self::LCP => [0, 250, 500, 750, 1000, 1250, 1500, 1750, 2000, 2250, 2500, 2750, 3000, 3500, 4000, 5000, 6000, 8000, 10000, 15000, 20000, 30000],
        self::INP => [0, 25, 50, 75, 100, 125, 150, 175, 200, 250, 300, 350, 400, 450, 500, 600, 700, 800, 1000, 1500, 2000, 3000, 5000],
        self::CLS => [0, 0.01, 0.02, 0.03, 0.05, 0.075, 0.1, 0.125, 0.15, 0.2, 0.25, 0.3, 0.4, 0.5, 0.75, 1, 1.5, 2],
    ];

    /** Good up to the first, poor above the second (web.dev). */
    private const THRESHOLDS = [
        self::LCP => [2500, 4000],
        self::INP => [200, 500],
        self::CLS => [0.1, 0.25],
    ];

    /** The largest value taken; anything above is a broken measurement. */
    private const MAX = [self::LCP => 120000, self::INP => 60000, self::CLS => 100];

    /** @return list<string> */
    public static function all(): array
    {
        return [self::LCP, self::CLS, self::INP];
    }

    public static function isValid(string $metric, mixed $value): bool
    {
        return in_array($metric, self::all(), true) && is_numeric($value) && $value >= 0 && $value <= self::MAX[$metric];
    }

    public static function bucket(string $metric, float $value): int
    {
        $edges = self::EDGES[$metric];
        for ($i = count($edges) - 1; $i > 0; $i--) {
            if ($value >= $edges[$i]) {
                return $i;
            }
        }

        return 0;
    }

    /**
     * The p-th percentile (0.75 = p75) from bucket => count, read linearly
     * inside its bucket; the open last bucket gives its lower edge.
     *
     * @param  array<int, int>  $buckets
     */
    public static function percentile(string $metric, array $buckets, float $p = 0.75): ?float
    {
        $total = array_sum($buckets);
        if ($total <= 0) {
            return null;
        }

        ksort($buckets);
        $edges = self::EDGES[$metric];
        $target = $p * $total;
        $seen = 0;
        foreach ($buckets as $bucket => $count) {
            if ($count <= 0) {
                continue;
            }
            if ($seen + $count >= $target) {
                $lower = $edges[$bucket] ?? end($edges);
                $upper = $edges[$bucket + 1] ?? null;
                $value = $upper === null ? $lower : $lower + ($upper - $lower) * (($target - $seen) / $count);

                return round($value, $metric === self::CLS ? 3 : 0);
            }
            $seen += $count;
        }

        return (float) end($edges);
    }

    public static function rating(string $metric, ?float $value): ?string
    {
        if ($value === null) {
            return null;
        }
        [$good, $poor] = self::THRESHOLDS[$metric];

        return $value <= $good ? self::GOOD : ($value <= $poor ? self::NEEDS_IMPROVEMENT : self::POOR);
    }
}
