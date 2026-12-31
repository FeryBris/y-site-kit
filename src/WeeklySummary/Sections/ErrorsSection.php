<?php

namespace YSiteKit\WeeklySummary\Sections;

use Illuminate\Database\Eloquent\Model;
use YSiteKit\Errors\ErrorLog;
use YSiteKit\Modules;
use YSiteKit\WeeklySummary\SummaryPeriod;
use YSiteKit\WeeklySummary\SummaryProvider;
use YSiteKit\WeeklySummary\SummarySection;
use YSiteKit\WeeklySummary\WeeklySummary;

/** The errors module's week: new errors, those still open that occurred. Nothing in a quiet week. */
class ErrorsSection implements SummaryProvider
{
    public function section(SummaryPeriod $period, Model $recipient): ?SummarySection
    {
        if (! Modules::enabled(Modules::ERRORS)) {
            return null;
        }

        $new = ErrorLog::query()->whereBetween('first_seen_at', [$period->from, $period->to])->count();
        $open = ErrorLog::query()->whereNull('resolved_at')->whereBetween('last_seen_at', [$period->from, $period->to])->count();

        if ($new === 0 && $open === 0) {
            return null;
        }

        return new SummarySection(WeeklySummary::text('errors.title'), [
            WeeklySummary::text('errors.new', ['count' => $new]),
            WeeklySummary::text('errors.open', ['count' => $open]),
        ], WeeklySummary::link('errors'), WeeklySummary::text('open'));
    }
}
