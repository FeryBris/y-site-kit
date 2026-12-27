<?php

namespace YSiteKit\Threats;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use YSiteKit\PageViews\PageView;

/**
 * An address fragment that marks a visit as an attack probe (Systém > Hrozby,
 * the threats module) - e.g. ".env" or "wp-admin", matched anywhere in the
 * address, ignoring case. Only missing-page visits (the error page) are
 * matched: a real page's address can hold such a word by chance (owner,
 * 2026-12-27). A visit is marked as it's stored (PageViewRecorder); a
 * changed list marks the stored ones again (remark()).
 */
class SuspiciousPattern extends Model
{
    private const CACHE_KEY = 'suspicious-patterns';

    protected $table = 'suspicious_patterns';

    protected $fillable = ['pattern', 'note', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    /** @return list<string> the active fragments, lower-cased */
    public static function activePatterns(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn () => DB::table('suspicious_patterns')
            ->where('is_active', true)
            ->pluck('pattern')
            ->map(fn (string $pattern) => mb_strtolower($pattern))
            ->all());
    }

    /** Does any of these addresses contain an active fragment? */
    public static function matches(?string ...$urls): bool
    {
        $haystack = mb_strtolower(implode("\n", array_filter($urls)));

        if ($haystack === '') {
            return false;
        }

        foreach (self::activePatterns() as $pattern) {
            if (str_contains($haystack, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array{page_key: ?string, url: ?string, attempted_url: ?string}  $view a page_views row */
    public static function isProbe(array $view): bool
    {
        return ($view['page_key'] ?? null) === PageView::errorPage()
            && self::matches($view['url'] ?? null, $view['attempted_url'] ?? null);
    }

    /** Marks every stored visit again by the current list - after the list changed. */
    public static function remark(): void
    {
        $patterns = self::activePatterns();

        DB::transaction(function () use ($patterns) {
            self::visits()->where('is_suspicious', true)->update(['is_suspicious' => false]);

            if ($patterns !== []) {
                self::visits()
                    ->where('page_key', PageView::errorPage())
                    ->where(fn (QueryBuilder $query) => self::whereMatches($query, $patterns))
                    ->update(['is_suspicious' => true]);
            }
        });
    }

    /**
     * How many missing-page visits each of these fragments matched, by its
     * id. The visits are read once and compared here: a count per fragment
     * in SQL read the whole table for each of them (5 s on a live site).
     *
     * @param  iterable<self>  $patterns
     * @return array<int, int>
     */
    public static function hits(iterable $patterns): array
    {
        $fragments = [];
        foreach ($patterns as $pattern) {
            $fragments[$pattern->id] = mb_strtolower($pattern->pattern);
        }
        $hits = array_fill_keys(array_keys($fragments), 0);

        foreach (self::visits()->where('page_key', PageView::errorPage())->select('url', 'attempted_url')->cursor() as $visit) {
            // A line break between them, so a fragment can't match across both.
            $addresses = mb_strtolower($visit->url."\n".$visit->attempted_url);

            foreach ($fragments as $id => $fragment) {
                if (str_contains($addresses, $fragment)) {
                    $hits[$id]++;
                }
            }
        }

        return $hits;
    }

    /** @return list<array{pattern: string, note: ?string}> the kit's list */
    public static function defaults(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../data/suspicious_patterns.json'), true);
    }

    /** Adds the kit's patterns the table lacks (any case); returns how many. */
    public static function seedDefaults(): int
    {
        $have = DB::table('suspicious_patterns')->pluck('pattern')->map(fn (string $p) => mb_strtolower($p))->flip();
        $now = now();
        $rows = collect(self::defaults())
            ->reject(fn (array $row) => $have->has(mb_strtolower($row['pattern'])))
            ->map(fn (array $row) => [...$row, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now])
            ->values()
            ->all();

        DB::table('suspicious_patterns')->insertOrIgnore($rows);
        Cache::forget(self::CACHE_KEY);

        return count($rows);
    }

    private static function visits(): QueryBuilder
    {
        $model = config('y-site-kit.page_views.model') ?: PageView::class;

        return DB::table((new $model)->getTable());
    }

    /** @param  list<string>  $patterns */
    private static function whereMatches(QueryBuilder $query, array $patterns): void
    {
        foreach ($patterns as $pattern) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $pattern).'%';
            $query->orWhereRaw("LOWER(url) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(attempted_url) LIKE ? ESCAPE '!'", [$like]);
        }
    }
}
