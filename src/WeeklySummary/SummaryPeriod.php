<?php

namespace YSiteKit\WeeklySummary;

use Carbon\CarbonImmutable;

/**
 * The period a summary covers (`weekly_summary.period`): a week, Monday
 * 00:00 to Sunday 23:59:59, or a calendar month, in the app's time zone.
 */
final class SummaryPeriod
{
    public const WEEK = 'week';

    public const MONTH = 'month';

    public function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly string $unit = self::WEEK,
    ) {}

    /** The site's period: `weekly_summary.period` ('week' - the default - or 'month'). */
    public static function configured(): string
    {
        return config('y-site-kit.weekly_summary.period') === self::MONTH ? self::MONTH : self::WEEK;
    }

    /** The last full period before $now, of the site's unit (or the one given). */
    public static function last(?string $unit = null, ?CarbonImmutable $now = null): self
    {
        return ($unit ?? self::configured()) === self::MONTH ? self::lastMonth($now) : self::lastWeek($now);
    }

    /** The last full week before $now (on a Monday morning: the week that just ended). */
    public static function lastWeek(?CarbonImmutable $now = null): self
    {
        $start = ($now ?? CarbonImmutable::now())->startOfWeek(CarbonImmutable::MONDAY)->subWeek();

        return new self($start, $start->endOfWeek(CarbonImmutable::SUNDAY));
    }

    /** The last full calendar month before $now (on the 1st: the month that just ended). */
    public static function lastMonth(?CarbonImmutable $now = null): self
    {
        $start = ($now ?? CarbonImmutable::now())->startOfMonth()->subMonthNoOverflow();

        return new self($start, $start->endOfMonth(), self::MONTH);
    }

    public function isMonth(): bool
    {
        return $this->unit === self::MONTH;
    }

    /** The period before this one (for comparisons): the week or the month before. */
    public function previous(): self
    {
        if ($this->isMonth()) {
            $start = $this->from->subMonthNoOverflow()->startOfMonth();

            return new self($start, $start->endOfMonth(), self::MONTH);
        }

        return new self($this->from->subWeek(), $this->to->subWeek());
    }

    /** "21. 12. - 27. 12. 2026" for a week, "december 2026" (the app's language) for a month. */
    public function label(): string
    {
        if ($this->isMonth()) {
            return $this->from->locale(app()->getLocale())->isoFormat('MMMM YYYY');
        }

        return $this->from->format('j. n.').' - '.$this->to->format('j. n. Y');
    }

    /** "Týždenný prehľad" / "Mesačný prehľad" - the e-mail's heading and the preview's title. */
    public function title(): string
    {
        return WeeklySummary::text("title.{$this->unit}");
    }

    /** A key for "already sent for this period" (a week's stays its Monday's date). */
    public function key(): string
    {
        return $this->isMonth() ? 'month:'.$this->from->format('Y-m') : $this->from->toDateString();
    }
}
