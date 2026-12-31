<?php

namespace YSiteKit\Audit;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use YSiteKit\Modules;

/**
 * Záznam zmien's "restore this version" - routes in the site's admin group
 * (its permission middleware decides who may):
 *
 *     Route::get('/audit-log/{entry}/restore', [AuditRestoreController::class, 'preview'])->name('admin.audit-log.restore.preview');
 *     Route::post('/audit-log/{entry}/restore', [AuditRestoreController::class, 'store'])->name('admin.audit-log.restore');
 *
 * preview() is JSON: per column the value to restore, the current one and
 * whether it changed since. store() takes an optional `only` (columns) and
 * goes back with the `status` flash (JSON when asked for); a refusal is a
 * validation error on `entry` (or the column).
 */
class AuditRestoreController
{
    public function preview(string $entry): JsonResponse
    {
        $log = $this->entry($entry);

        return response()->json(['attributes' => AuditRestorer::preview($log)]);
    }

    public function store(Request $request, string $entry): JsonResponse|RedirectResponse
    {
        $log = $this->entry($entry);
        $request->validate(['only' => ['nullable', 'array'], 'only.*' => ['string']]);

        $model = AuditRestorer::restore($log, $request->input('only'));
        $message = __('y-site-kit::audit.restore.done', ['label' => $log->subject_label ?? $log->subject_type.' #'.$log->subject_id]);

        return $request->expectsJson()
            ? response()->json(['message' => $message, 'id' => $model->getKey()])
            : back()->with('status', $message);
    }

    private function entry(string $id): AuditLog
    {
        abort_unless(Modules::enabled(Modules::AUDIT), 404);

        $log = AuditLog::query()->findOrFail($id);
        abort_unless(AuditRestorer::canRestore($log), 404);

        return $log;
    }
}
