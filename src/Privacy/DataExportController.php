<?php

namespace YSiteKit\Privacy;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use YSiteKit\Modules;

/**
 * "Download my data" - routes the site adds:
 *
 *     // Profil (signed in): the person's own export.
 *     Route::post('/moje-udaje', [DataExportController::class, 'store'])->name('profile.data-export');
 *     // The admin's Používatelia, guarded by the site's permission middleware.
 *     Route::post('/users/{user}/data-export', [DataExportController::class, 'storeFor'])->name('admin.users.data-export');
 *     // The download (signed in, a valid signature).
 *     Route::get('/data-export/{token}', [DataExportController::class, 'download'])->middleware(['auth', 'signed'])->name('data-export.download');
 *
 * store() / storeFor() answer JSON {url, expires_at} when asked, else go
 * back with the `data_export` flash ({url, expires_at}). The person may
 * ask `privacy.export_limit` times a day.
 */
class DataExportController
{
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless(Modules::enabled(Modules::DATA_EXPORT) && $request->user() instanceof Model, 404);

        $key = 'data-export:'.$request->user()->getKey();
        $limit = max(1, (int) config('y-site-kit.privacy.export_limit', 3));

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            throw ValidationException::withMessages(['data_export' => __('y-site-kit::privacy.export_wait', ['hours' => max(1, (int) ceil(RateLimiter::availableIn($key) / 3600))])]);
        }

        RateLimiter::hit($key, 86400);

        return $this->answer($request, DataExporter::build($request->user()));
    }

    /** The admin's export of another account. */
    public function storeFor(Request $request, string $user): JsonResponse|RedirectResponse
    {
        abort_unless(Modules::enabled(Modules::DATA_EXPORT) && $request->user() instanceof Model, 404);

        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');
        $query = $model::query();
        if (method_exists($model, 'bootSoftDeletes')) {
            $query->withTrashed();
        }

        return $this->answer($request, DataExporter::build($query->findOrFail($user), by: $request->user()));
    }

    public function download(Request $request, string $token): StreamedResponse
    {
        abort_unless(Modules::enabled(Modules::DATA_EXPORT) && $request->hasValidSignature(), 404);
        abort_unless(DataExporter::mayDownload($token, $request->user()), 403);

        return DataExporter::disk()->download(DataExporter::path($token), DataExporter::meta($token)['name'] ?? 'data.zip');
    }

    private function answer(Request $request, string $token): JsonResponse|RedirectResponse
    {
        $export = ['url' => DataExporter::url($token), 'expires_at' => DataExporter::expiresAt($token)->toIso8601String()];

        return $request->expectsJson()
            ? response()->json($export)
            : back()->with('data_export', $export)->with('status', __('y-site-kit::privacy.export_ready'));
    }
}
