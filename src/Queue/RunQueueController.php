<?php

namespace YSiteKit\Queue;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use YSiteKit\Scheduler\SchedulerHeartbeat;

/**
 * /run-schedule, which the host's cron calls every minute (with
 * ?key=CRON_SECRET, optionally only from CRON_IP): the tasks due, then the
 * queue in what is left of CRON_TIME_BUDGET. Each site routes it.
 */
class RunQueueController extends Controller
{
    /** Image variants - heavy, so worked last and only with time to spare. */
    public const MEDIA_QUEUE = 'media';

    private float $startedAt;

    public function __invoke(Request $request)
    {
        $this->startedAt = microtime(true);

        $this->validateSecretKey($request);
        $this->validateIp($request);

        // Tasks and the queue wait for the end of maintenance (ScheduleCatchUp
        // runs what came due). The heartbeat goes on: the cron itself is fine.
        if (app()->isDownForMaintenance()) {
            SchedulerHeartbeat::beat();
            $this->logRun($request, 'maintenance');

            return response()->json(['status' => 'maintenance', 'time' => now()]);
        }

        return $this->runQueue($request);
    }

    /**
     * Validate the secret key passed via query string.
     */
    protected function validateSecretKey(Request $request): void
    {
        $key = $request->query('key');
        $secret = config('y-site-kit.queue.secret');

        if (! $key || ! hash_equals((string) $secret, (string) $key)) {
            abort(403, 'Unauthorized');
        }
    }

    /**
     * Validate that the request comes from allowed IP(s), if configured.
     */
    protected function validateIp(Request $request): void
    {
        $allowedIps = config('y-site-kit.queue.ip');
        $requestIp = $request->ip();

        if (! $allowedIps) {
            return; // no restriction
        }

        $allowedIpsArray = array_map('trim', explode(',', $allowedIps));

        if (! in_array($requestIp, $allowedIpsArray)) {
            abort(403, 'Forbidden');
        }
    }

    /**
     * Run the tasks due now (routes/console.php), then work the queue in what
     * is left of the time budget (y-site-kit.queue.time_budget), and return a JSON
     * response. E-mails and page views first; then image variants, one at a
     * time and each only while half the budget is left - a job can't be
     * stopped once started inside a web request, so a late one could run
     * past the hosting's limit (502).
     *
     * One run at a time: a run still busy (e.g. a batch of photos) when the
     * next cron call comes would otherwise run beside it, and on shared
     * hosting every run holds one of the few PHP processes visitors need.
     * What's left in the queue goes in the next run.
     */
    protected function runQueue(Request $request)
    {
        $budget = max(1, (int) config('y-site-kit.queue.time_budget'));
        $lock = Cache::lock('run-schedule', $budget + 60);

        if (! $lock->get()) {
            $this->logRun($request, 'skipped');
            QueueRunStats::runSkipped();

            return response()->json(['status' => 'busy', 'time' => now()], 202);
        }

        $marker = $this->beginRun($request);

        try {
            Artisan::call('schedule:run');
            $output = '';

            // A worker daemon works the queue - here only the scheduler.
            if (WorkerHeartbeat::isWorkerMode()) {
                $this->logRun($request, 'success', null, []);
                QueueRunStats::runFinished((int) round($this->elapsedSeconds() * 1000), round(memory_get_peak_usage(true) / 1048576, 1));

                return response()->json(['status' => 'success', 'time' => now(), 'schedule_output' => trim(Artisan::output())]);
            }

            // --sleep=0: with nothing to do the worker would first sleep its
            // default 3 s and only then stop - 3 s of a PHP process every
            // minute, for an empty queue (seen in slow-requests.log).
            if (($left = $this->secondsLeft($budget)) >= 1) {
                Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--max-time' => $left]);
                $output .= Artisan::output();
            }

            while ($this->secondsLeft($budget) >= $budget / 2 && Queue::size(self::MEDIA_QUEUE) > 0) {
                Artisan::call('queue:work', ['--queue' => self::MEDIA_QUEUE, '--max-jobs' => 1, '--stop-when-empty' => true, '--sleep' => 0]);
                $output .= Artisan::output();
            }

            $jobsOutput = $this->parseJobsOutput($output);

            $this->logRun($request, 'success', null, $jobsOutput);
            QueueRunStats::runFinished((int) round($this->elapsedSeconds() * 1000), round(memory_get_peak_usage(true) / 1048576, 1));

            return response()->json([
                'status' => 'success',
                'time' => now(),
                'jobs_output' => $jobsOutput,
            ]);
        } catch (\Throwable $e) {
            $this->logRun($request, 'error', $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 500);
        } finally {
            $marker->finish();
            $lock->release();
        }
    }

    private function secondsLeft(int $budget): int
    {
        return $budget - (int) ceil($this->elapsedSeconds());
    }

    private function elapsedSeconds(): float
    {
        return microtime(true) - $this->startedAt;
    }

    /**
     * Parse raw Artisan queue output into structured array.
     */
    protected function parseJobsOutput(string $output): array
    {
        return collect(explode("\n", $output))
            ->filter()
            ->map(function ($line) {
                // timestamp, job class, optional duration, status
                if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\s+([\w\\\\]+)\s+[\.\s]*(?:(\d+\.\d+ms)\s+)?(\w+)$/', $line, $matches)) {
                    return [
                        'timestamp' => $matches[1],
                        'job' => $matches[2],
                        'duration' => $matches[3] ?? null,
                        'status' => $matches[4],
                    ];
                }

                // fallback raw line
                return trim($line);
            })
            ->values()
            ->toArray();
    }

    /**
     * Log the queue run result.
     */
    protected function logRun(Request $request, string $status, ?string $errorMessage = null, ?array $output = null): void
    {
        $context = [
            'ip' => $request->ip(),
            'time' => now(),
        ];

        if ($status === 'error' && $errorMessage) {
            $context['error'] = $errorMessage;
            Log::error('Queue run failed.', $context);
        } elseif ($status === 'skipped') {
            Log::info('Queue run skipped - the previous one is still running.', $context);
        } elseif ($status === 'maintenance') {
            Log::info('Queue run skipped - the site is in maintenance mode (php artisan up ends it).', $context);
        } elseif ($this->hasWorked($output ?? [])) {
            $context['output'] = $output;
            // How long and how heavy - a run near the hosting's time or memory
            // limit is the one that gets killed (502; see beginRun).
            $context['duration_ms'] = (int) round($this->elapsedSeconds() * 1000);
            $context['peak_memory_mb'] = round(memory_get_peak_usage(true) / 1048576, 1);
            Log::info('Queue run via controller finished.', $context);
        }
    }

    /** Did the worker take any job? An idle run every minute would fill the log - and hide its errors. */
    private function hasWorked(array $output): bool
    {
        return preg_match('/\b(RUNNING|DONE|FAIL)\b/', (string) json_encode($output)) === 1;
    }

    /** The previous run was killed (the hosting's time or memory limit) - it couldn't say so itself. */
    private function beginRun(Request $request): QueueRunMarker
    {
        $marker = new QueueRunMarker;

        if ($since = $marker->begin()) {
            Log::warning('The previous queue run did not finish - stopped by the hosting?', [
                'ip' => $request->ip(),
                'started' => $since->toDateTimeString(),
            ]);
        }

        return $marker;
    }
}
