<?php

namespace YSiteKit\WeeklySummary;

use Carbon\CarbonImmutable;

/** The week a summary covers: Monday 00:00 to Sunday 23:59:59 in the app's time zone. */
final class SummaryPeriod
{
    public function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
    ) {}

    /** The last full week before $now (on a Monday morning: the week that just ended). */
    public static function lastWeek(?CarbonImmutable $now = null): self
    {
        $start = ($now ?? CarbonImmutable::now())->startOfWeek(CarbonImmutable::MONDAY)->subWeek();

        return new self($start, $start->endOfWeek(CarbonImmutable::SUNDAY));
    }

    /** The week before this one (for comparisons). */
    public function previous(): self
    {
        return new self($this->from->subWeek(), $this->to->subWeek());
    }

    /** "21. 12. - 27. 12. 2026" */
    public function label(): string
    {
        return $this->from->format('j. n.').' - '.$this->to->format('j. n. Y');
    }

    /** A key for "already sent for this week". */
    public function key(): string
    {
        return $this->from->toDateString();
    }
}
