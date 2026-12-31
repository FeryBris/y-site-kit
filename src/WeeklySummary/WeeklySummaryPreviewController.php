<?php

namespace YSiteKit\WeeklySummary;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use YSiteKit\Modules;

/**
 * The summary e-mail as the signed-in admin would get it for the week (or
 * month, `weekly_summary.period`) that ended - a route in the site's admin group:
 *
 *     Route::get('/tyzdenny-prehlad', WeeklySummaryPreviewController::class)->name('admin.weekly-summary.preview');
 *
 * Every section shows, even when empty ones would leave the e-mail unsent
 * (a line says so). The page's title is the summary's ("Mesačný prehľad").
 */
class WeeklySummaryPreviewController
{
    public function __invoke(Request $request): Response
    {
        abort_unless(Modules::enabled(Modules::WEEKLY_SUMMARY) && $request->user(), 404);

        $period = SummaryPeriod::last();
        $sections = WeeklySummary::sections($period, $request->user());

        if ($sections === []) {
            $sections = [new SummarySection(WeeklySummary::text("preview_empty_title.{$period->unit}"), [WeeklySummary::text('preview_empty')])];
        }

        $html = (string) (new WeeklySummaryMail($period, $sections))->toMail($request->user())->render();
        $html = (string) preg_replace('~<title>.*?</title>~s', '<title>'.e($period->title()).'</title>', $html, 1);

        return response($html)->header('Content-Type', 'text/html; charset=UTF-8');
    }
}
