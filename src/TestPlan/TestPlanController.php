<?php

namespace YSiteKit\TestPlan;

use Illuminate\Http\RedirectResponse;
use YSiteKit\Admin\AdminAreas;

/**
 * Nastavenia > Testovací plán (the test-plan admin area, AdminAreas) - the
 * manual test cases from the site's config/test-plan.php with each one's
 * outcome, note, who and when (TestPlan), so whoever tests the live site
 * can tick them off and others see how far it got. A case's e-mails are
 * named as the site's mail templates (config/mail-templates.php > name).
 */
class TestPlanController
{
    public const RESOURCE = 'admin.test-plan';

    public function index(): mixed
    {
        return AdminAreas::pages()->render(self::RESOURCE, 'index', [
            'sections' => fn () => TestPlan::sections(fn (string $key) => config('mail-templates', [])[$key]['name'] ?? $key),
            'results' => fn () => TestPlan::results(),
        ]);
    }

    public function update(TestPlanResultRequest $request, string $case): RedirectResponse
    {
        abort_unless(TestPlan::has($case), 404);

        TestPlan::record($case, $request->validated('status'), $request->validated('note'), $request->user());

        return back();
    }

    public function reset(): RedirectResponse
    {
        TestPlan::reset();

        return AdminAreas::pages()->back(self::RESOURCE, 'reset');
    }
}
