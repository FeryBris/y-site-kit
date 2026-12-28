<?php

namespace YSiteKit\Queue;

use Illuminate\Queue\Failed\PrunableFailedJobProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Old failed queue jobs (failed_jobs) - kept `queue.failed_days` days, so the
 * table doesn't grow forever while the other logs are pruned. The site
 * schedules pruneOld() daily, beside its other prune tasks.
 */
final class FailedJobs
{
    /** Deletes failed jobs older than `queue.failed_days` (0 = keep all); returns how many. */
    public static function pruneOld(): int
    {
        $days = (int) config('y-site-kit.queue.failed_days', 30);
        if ($days <= 0) {
            return 0;
        }
        $before = now()->subDays($days);

        $failer = app('queue.failer');
        if ($failer instanceof PrunableFailedJobProvider) {
            return $failer->prune($before);
        }

        $table = (string) config('queue.failed.table', 'failed_jobs');
        if (! Schema::hasTable($table)) {
            return 0;
        }

        return DB::table($table)->where('failed_at', '<', $before)->delete();
    }
}
