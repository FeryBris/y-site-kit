<?php

namespace YSiteKit\Threats;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use YSiteKit\Admin\AdminAreas;

/**
 * Systém > Hrozby (the threat-patterns admin area, AdminAreas) - the address
 * fragments that mark a visit as an attack probe. Every change marks the
 * stored visits again (SuspiciousPattern::remark()), so the site's visit
 * pages follow it. The records are the site's model
 * (`y-site-kit.threats.model`, else App\Models\SuspiciousPattern when the
 * site has one - e.g. for its audit log - else the kit's SuspiciousPattern).
 */
class SuspiciousPatternsController
{
    public const RESOURCE = 'admin.threat-patterns';

    /** @return class-string<SuspiciousPattern> */
    public static function model(): string
    {
        $model = config('y-site-kit.threats.model');

        return is_string($model) && $model !== '' ? $model
            : (class_exists('App\\Models\\SuspiciousPattern') ? 'App\\Models\\SuspiciousPattern' : SuspiciousPattern::class);
    }

    public function index(): mixed
    {
        $items = function () {
            $patterns = self::model()::query()->orderBy('pattern')->get();
            $hits = SuspiciousPattern::hits($patterns);

            return $patterns->map(fn (SuspiciousPattern $pattern) => [
                'id' => $pattern->id,
                'pattern' => $pattern->pattern,
                'note' => $pattern->note,
                'isActive' => $pattern->is_active,
                'hits' => $hits[$pattern->id],
                'updateUrl' => route('admin.threat-patterns.update', $pattern),
                'destroyUrl' => route('admin.threat-patterns.destroy', $pattern),
            ]);
        };

        // The site's list of the attack probes (admin.traffic.index), when it has one.
        $urls = Route::has('admin.traffic.index') ? ['traffic' => route('admin.traffic.index', ['type' => 'threats'])] : [];

        return AdminAreas::pages()->render(self::RESOURCE, 'index', ['items' => $items], $urls);
    }

    public function store(SuspiciousPatternRequest $request): RedirectResponse
    {
        self::model()::query()->create($request->validated());
        SuspiciousPattern::remark();

        return AdminAreas::pages()->back(self::RESOURCE, 'created');
    }

    public function update(SuspiciousPatternRequest $request, string $suspiciousPattern): RedirectResponse
    {
        self::model()::query()->findOrFail($suspiciousPattern)->update($request->validated());
        SuspiciousPattern::remark();

        return AdminAreas::pages()->back(self::RESOURCE, 'updated');
    }

    public function destroy(string $suspiciousPattern): RedirectResponse
    {
        self::model()::query()->findOrFail($suspiciousPattern)->delete();
        SuspiciousPattern::remark();

        return AdminAreas::pages()->back(self::RESOURCE, 'deleted');
    }
}
