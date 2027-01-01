<?php

namespace YSiteKit\Scheduler;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Carbon;

/**
 * A site that records its scheduled tasks' runs itself (e.g. from the
 * scheduler's events) instead of ScheduleCatchUp - the site's class in
 * `y-site-kit.scheduler.runs` (else config/site.php > scheduler.runs).
 * Plánovač (SchedulerController) then shows each task's last run, its
 * result and runtime.
 */
interface RecordsTaskRuns
{
    /** @return array{at: Carbon, status: 'ok'|'failed', runtime: ?float}|null */
    public function last(Event $event): ?array;

    /** "Spustiť teraz" ran it (status 'ok' or 'failed', runtime in seconds). */
    public function record(Event $event, string $status, ?float $runtime = null): void;
}
