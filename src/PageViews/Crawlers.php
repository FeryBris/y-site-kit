<?php

namespace YSiteKit\PageViews;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Crawlers that pass for a browser: one address opening `crawler_pages`
 * different pages within `crawler_seconds` (a person clicks through a few;
 * a crawler takes every link of all the site's hosts in seconds). Its
 * visits from then on are robots ("Crawler"), and the address stays marked
 * for a day, so Návštevnosť counts people only.
 */
final class Crawlers
{
    public const ROBOT = 'Crawler';

    public static function isKnown(?string $ip): bool
    {
        return $ip !== null && Cache::has(self::key($ip));
    }

    /** After a visit is stored: marks its address when it has just crawled. */
    public static function check(PageView $view): void
    {
        if (! $view->ip || $view->robot) {
            return;
        }

        $from = now()->subSeconds(self::seconds());
        $pages = self::query($view)->where('ip', $view->ip)->where('created_at', '>=', $from)
            ->whereNull('robot')->distinct()->count('page_key');

        if ($pages >= self::pages()) {
            self::mark($view, $view->ip, $from);
        }
    }

    /**
     * The stored visits again (page-views:mark-bots): each address's visits
     * from its first burst on. Returns how many visits were marked.
     */
    public static function markStored(string $model): int
    {
        $marked = 0;
        $ips = $model::query()->whereNull('robot')->whereNotNull('ip')
            ->select('ip')->groupBy('ip')->havingRaw('COUNT(DISTINCT page_key) >= ?', [self::pages()])->pluck('ip');

        foreach ($ips as $ip) {
            $visits = $model::query()->where('ip', $ip)->whereNull('robot')->orderBy('created_at')->get(['id', 'page_key', 'created_at']);
            $start = 0;
            foreach ($visits as $i => $visit) {
                while ($visits[$start]->created_at->lt($visit->created_at->copy()->subSeconds(self::seconds()))) {
                    $start++;
                }
                if ($visits->slice($start, $i - $start + 1)->pluck('page_key')->unique()->count() >= self::pages()) {
                    $marked += $model::query()->where('ip', $ip)->whereNull('robot')
                        ->where('created_at', '>=', $visits[$start]->created_at)->update(['robot' => self::ROBOT]);
                    break;
                }
            }
        }

        return $marked;
    }

    private static function mark(PageView $view, string $ip, Carbon $from): void
    {
        self::query($view)->where('ip', $ip)->where('created_at', '>=', $from)->whereNull('robot')->update(['robot' => self::ROBOT]);
        Cache::put(self::key($ip), true, now()->addDay());
    }

    private static function query(PageView $view): Builder
    {
        return $view->newQuery();
    }

    private static function pages(): int
    {
        return max(2, (int) config('y-site-kit.page_views.crawler_pages', 8));
    }

    private static function seconds(): int
    {
        return max(1, (int) config('y-site-kit.page_views.crawler_seconds', 60));
    }

    private static function key(string $ip): string
    {
        return 'page-views:crawler:'.sha1($ip);
    }
}
