<?php

namespace YSiteKit\Scheduler;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;

/**
 * Laravel runs a task only when the scheduler runs on its exact minute -
 * with the host's cron calling /run-schedule hourly (or a call missed), a
 * task at 04:15 or every 5 minutes would never or rarely run. apply() turns
 * each task into "check on every run": it runs when the last time it was
 * due (its own schedule, kept in the cron expression) is later than its
 * last run. So a late or missed run only delays tasks. Last runs are kept
 * in a file, so a cache:clear on deploy doesn't run everything again.
 * docs/COMMANDS.md > How scheduled tasks run on production.
 */
final class ScheduleCatchUp
{
    /** @var array<string, string> task name => its own cron expression */
    private static array $expressions = [];

    /** @param  iterable<Event>  $events */
    public static function apply(iterable $events): void
    {
        foreach ($events as $event) {
            $expression = $event->expression;
            $name = (string) $event->description;
            self::$expressions[$name] = $expression;

            $event->cron('* * * * *')
                ->when(fn () => self::isDue($name, $expression, $event->timezone))
                // Before the run: a task that gets the process killed waits
                // for its next time instead of killing every run after it.
                ->before(fn () => self::markRan($name));
        }
    }

    public static function isDue(string $name, string $expression, mixed $timezone = null): bool
    {
        $lastDue = Carbon::instance((new CronExpression($expression))
            ->getPreviousRunDate(now($timezone ?: config('app.timezone')), 0, true));
        $lastRun = self::lastRuns()[$name] ?? null;

        return $lastRun === null || $lastRun < $lastDue->getTimestamp();
    }

    /**
     * The scheduled tasks - routes/console.php is loaded with the console
     * kernel, not in a web request, hence Artisan::all().
     *
     * @return Collection<int, Event>
     */
    public static function events(): Collection
    {
        Artisan::all();

        return collect(app(Schedule::class)->events());
    }

    /** The task's own schedule - its event says "every minute" after apply(). */
    public static function expression(string $name): ?string
    {
        return self::$expressions[$name] ?? null;
    }

    public static function lastRun(string $name): ?Carbon
    {
        $timestamp = self::lastRuns()[$name] ?? null;

        return $timestamp ? Carbon::createFromTimestamp($timestamp, config('app.timezone')) : null;
    }

    public static function markRan(string $name): void
    {
        $runs = self::lastRuns();
        $runs[$name] = now()->getTimestamp();

        file_put_contents(self::path(), json_encode($runs), LOCK_EX);
    }

    /** @return array<string, int> task name => unix time */
    private static function lastRuns(): array
    {
        $runs = is_file(self::path()) ? json_decode((string) file_get_contents(self::path()), true) : null;

        return is_array($runs) ? $runs : [];
    }

    private static function path(): string
    {
        return config('y-site-kit.scheduler.state_path').'/scheduler-last-runs.json';
    }
}
