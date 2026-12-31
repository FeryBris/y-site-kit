<?php

namespace YSiteKit\SearchStats;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One normalised search query on one day (the search-stats module): how
 * many times it was searched, how many of those found nothing, and the
 * last number of results. Nothing about who searched. Pruned after
 * `search_stats.keep_days` (y-site-kit:prune).
 */
class SearchStat extends Model
{
    use MassPrunable;

    protected $table = 'search_stats';

    public $timestamps = false;

    protected $guarded = [];

    public function prunable(): Builder
    {
        return static::query()->where('date', '<', now()->subDays((int) config('y-site-kit.search_stats.keep_days', 365))->toDateString());
    }
}
