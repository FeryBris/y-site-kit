<?php

namespace YSiteKit\TestPlan;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use YSiteKit\Audit\AuditLog;

/**
 * The manual test plan: the cases in the site's config/test-plan.php (a list
 * of sections, each with `key`, `title`, `description` and `cases` keyed by a
 * stable case key: `title`, `steps`, `expect`, `emails`, `cleanup`,
 * `warning`) and their outcomes in test_plan_results. Renaming a case key
 * drops its result.
 */
final class TestPlan
{
    /**
     * The sections for the page. $emailName turns an `emails` key into the
     * name admins know the e-mail by (the site's mail templates).
     *
     * @return list<array<string, mixed>>
     */
    public static function sections(?Closure $emailName = null): array
    {
        $update = Route::has('admin.test-plan.update');

        return array_map(fn (array $section) => [
            'key' => $section['key'],
            'title' => $section['title'],
            'description' => $section['description'] ?? null,
            'cases' => collect($section['cases'])->map(fn (array $case, string $key) => [
                'key' => $key,
                'title' => $case['title'],
                'warning' => $case['warning'] ?? null,
                'steps' => $case['steps'],
                'expect' => $case['expect'],
                'emails' => array_map(fn (string $email) => $emailName ? $emailName($email) : $email, $case['emails'] ?? []),
                'cleanup' => $case['cleanup'] ?? null,
                'updateUrl' => $update ? route('admin.test-plan.update', $key) : null,
            ])->values()->all(),
        ], (array) config('test-plan', []));
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return collect((array) config('test-plan', []))->flatMap(fn (array $section) => array_keys($section['cases']))->values()->all();
    }

    public static function has(string $case): bool
    {
        return in_array($case, self::keys(), true);
    }

    /** The outcomes by case key: status, note, who and when. */
    public static function results(): Collection
    {
        return TestPlanResult::query()->with('user')->get()
            ->mapWithKeys(fn (TestPlanResult $result) => [$result->case_key => [
                'status' => $result->status,
                'note' => $result->note,
                'by' => $result->user ? AuditLog::nameOf($result->user) : null,
                'at' => $result->updated_at->format('j. n. Y H:i'),
            ]]);
    }

    /** A case's outcome; no status and no note clears it. */
    public static function record(string $case, ?string $status, ?string $note, Model $by): void
    {
        $note = trim((string) $note) ?: null;

        if ($status === null && $note === null) {
            TestPlanResult::where('case_key', $case)->delete();

            return;
        }

        TestPlanResult::updateOrCreate(['case_key' => $case], ['status' => $status, 'note' => $note, 'user_id' => $by->getKey()]);
    }

    /** Start over. */
    public static function reset(): void
    {
        TestPlanResult::query()->delete();
    }
}
