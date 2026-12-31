<?php

namespace YSiteKit\WebVitals;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * A day's count of one page's values in one bucket of a metric (Metric):
 * date, page, device (mobile / desktop), metric, bucket, hits. Nothing about
 * the visitor. Pruned after `web_vitals.keep_days` (y-site-kit:prune).
 */
class WebVital extends Model
{
    use MassPrunable;

    protected $table = 'web_vitals';

    public $timestamps = false;

    protected $guarded = [];

    public function prunable(): Builder
    {
        return static::query()->where('date', '<', now()->subDays((int) config('y-site-kit.web_vitals.keep_days', 90))->toDateString());
    }
}
