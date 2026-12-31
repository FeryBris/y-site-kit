<?php

namespace YSiteKit\WeeklySummary;

use Illuminate\Database\Eloquent\Model;

/**
 * One section of the weekly summary e-mail: the site's registrations,
 * reservations, comments... (a class in `weekly_summary.providers`, or
 * WeeklySummary::add()). Null or a section without lines leaves it out; a
 * recipient who may not see it (their permissions) gets null too.
 */
interface SummaryProvider
{
    public function section(SummaryPeriod $period, Model $recipient): ?SummarySection;
}
