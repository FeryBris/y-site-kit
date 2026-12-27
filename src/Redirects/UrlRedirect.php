<?php

namespace YSiteKit\Redirects;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An old address that leads to a new one (301) - tried only when the
 * address would otherwise be a 404 (Redirects::respond), so it never hides
 * a real page. from_path "/o-nas/nas-tim/*" covers the page and everything
 * under it; the query string doesn't count.
 */
class UrlRedirect extends Model
{
    protected $table = 'url_redirects';

    private const CACHE_KEY = 'url-redirects';

    protected $fillable = ['from_path', 'to_url', 'note'];

    protected function casts(): array
    {
        return ['last_hit_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    /** "/O-nas/nas-tim/" => "/o-nas/nas-tim" - how paths are stored and compared. */
    public static function normalize(string $path): string
    {
        $path = '/'.trim(mb_strtolower(rawurldecode($path)), '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    /** The redirect for this path: an exact one first, else the longest "/*" one that covers it. */
    public static function findFor(string $path): ?self
    {
        $path = self::normalize($path);
        $all = Cache::rememberForever(self::CACHE_KEY, fn () => self::query()->get(['id', 'from_path', 'to_url'])->all());

        $exact = collect($all)->first(fn (self $redirect) => $redirect->from_path === $path);
        if ($exact) {
            return $exact;
        }

        return collect($all)
            ->filter(fn (self $redirect) => str_ends_with($redirect->from_path, '/*')
                && str_starts_with($path.'/', substr($redirect->from_path, 0, -1)))
            ->sortByDesc(fn (self $redirect) => strlen($redirect->from_path))
            ->first();
    }

    /** findFor() for the 404 handler - never an error of its own (e.g. mid-deploy, before the table exists). */
    public static function lookup(string $path): ?self
    {
        try {
            return self::findFor($path);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Counts a use - which old addresses people still come by. */
    public function recordHit(): void
    {
        self::query()->whereKey($this->id)->update(['hits' => DB::raw('hits + 1'), 'last_hit_at' => now()]);
    }
}
