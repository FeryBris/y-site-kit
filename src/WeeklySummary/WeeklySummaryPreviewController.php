<?php

namespace YSiteKit\WeeklySummary;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use YSiteKit\Modules;

/**
 * The weekly summary e-mail as the signed-in admin would get it for the
 * week that ended - a route in the site's admin group:
 *
 *     Route::get('/tyzdenny-prehlad', WeeklySummaryPreviewController::class)->name('admin.weekly-summary.preview');
 *
 * Every section shows, even when empty ones would leave the e-mail unsent
 * (a line says so).
 */
class WeeklySummaryPreviewController
{
    public function __invoke(Request $request): Response
    {
        abort_unless(Modules::enabled(Modules::WEEKLY_SUMMARY) && $request->user(), 404);

        $period = SummaryPeriod::lastWeek();
        $sections = WeeklySummary::sections($period, $request->user());

        if ($sections === []) {
            $sections = [new SummarySection(WeeklySummary::text('preview_empty_title'), [WeeklySummary::text('preview_empty')])];
        }

        $html = (new WeeklySummaryMail($period, $sections))->toMail($request->user())->render();

        return response((string) $html)->header('Content-Type', 'text/html; charset=UTF-8');
    }
}
