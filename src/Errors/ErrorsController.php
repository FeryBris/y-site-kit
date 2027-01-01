<?php

namespace YSiteKit\Errors;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use YSiteKit\Admin\AdminAreas;
use YSiteKit\Admin\SiteTexts;
use YSiteKit\Audit\AuditLog;
use YSiteKit\Mail\EmailLog;
use YSiteKit\Modules;
use YSiteKit\Performance\HttpCalls;
use YSiteKit\Performance\SlowLog;

/**
 * Systém > Chyby (the errors admin area, AdminAreas) - what ErrorReporter
 * recorded: open errors first, newest on top; mark them resolved once
 * fixed (they reopen if they happen again). Beside them the slow requests
 * and queries, the other services the site calls and the broken links in
 * its content (the site's link model, `y-site-kit.errors.link_model`).
 */
class ErrorsController
{
    public const RESOURCE = 'admin.errors';

    /**
     * The site's checked links (LinkChecker) with a `broken()` scope: the
     * config's, else App\Models\LinkCheck; null - the site has none.
     *
     * @return class-string<Model>|null
     */
    public static function linkModel(): ?string
    {
        $model = config('y-site-kit.errors.link_model') ?: 'App\\Models\\LinkCheck';

        return class_exists($model) ? $model : null;
    }

    public function index(Request $request): mixed
    {
        $filters = ['status' => $request->query('status', 'open')];

        return AdminAreas::pages()->render(self::RESOURCE, 'index', [
            'items' => fn () => $this->items($filters),
            'filters' => $filters,
            // Who gets the error e-mails (superadmins who want them) - none: the page warns.
            'mailTo' => fn () => ErrorReporter::recipients(),
            // Slow requests and queries of the last days (SlowLog).
            'slow' => fn () => [
                'requests' => $this->slow(SlowLog::REQUEST),
                'queries' => $this->slow(SlowLog::QUERY),
            ],
            // Other services this site calls (HttpCalls), last 3 days.
            'services' => fn () => HttpCalls::byHost()->take(30)
                ->map(fn (array $row) => [
                    ...$row,
                    'lastAt' => $row['lastAt']->format('d.m. H:i'),
                    'isFailing' => $row['failingInRow'] >= max(1, (int) config('y-site-kit.http.alert_failures', 5)),
                ])->all(),
            // LinkChecker - links in the content that stopped working.
            'brokenLinks' => fn () => $this->brokenLinks(),
            'counts' => fn () => [
                'open' => ErrorLog::whereNull('resolved_at')->count(),
                'resolved' => ErrorLog::whereNotNull('resolved_at')->count(),
            ],
        ]);
    }

    public function resolve(ErrorLog $errorLog): RedirectResponse
    {
        $errorLog->update(['resolved_at' => $errorLog->resolved_at ? null : now()]);

        return back();
    }

    /** Deletes every resolved error at once ("Zmazať vyriešené"). */
    public function destroyResolved(): RedirectResponse
    {
        $deleted = ErrorLog::whereNotNull('resolved_at')->delete();
        AdminAreas::pages()->notify('success', __('errors.deleted_resolved', ['count' => $deleted]));

        return back();
    }

    /** @return Collection<int, array{id: mixed, url: mixed, problem: string, sources: mixed, checkedAt: ?string}> */
    private function brokenLinks(): Collection
    {
        $model = self::linkModel();

        if ($model === null) {
            return collect();
        }

        return $model::query()->scopes(['broken'])->orderBy('url')->get()
            ->map(fn (Model $link) => [
                'id' => $link->getAttribute('id'),
                'url' => $link->getAttribute('url'),
                'problem' => $link->getAttribute('status') ? "HTTP {$link->getAttribute('status')}" : ($link->getAttribute('error') ?? __('links.not_checked')),
                'sources' => $link->getAttribute('sources'),
                'checkedAt' => $link->getAttribute('checked_at')?->format('d.m.Y H:i'),
            ]);
    }

    /**
     * @param  array{status: mixed}  $filters
     * @return array<int, array<string, mixed>>
     */
    private function items(array $filters): array
    {
        $logs = ErrorLog::query()
            ->when($filters['status'] === 'open', fn (Builder $q) => $q->whereNull('resolved_at'))
            ->when($filters['status'] === 'resolved', fn (Builder $q) => $q->whereNotNull('resolved_at'))
            ->latest('last_seen_at')
            ->limit(200)
            ->get();
        $during = $this->duringRequests($logs->pluck('request_id')->filter()->unique()->values()->all());

        return $logs->map(fn (ErrorLog $log) => [
            'id' => $log->id,
            'class' => $log->class,
            'message' => $log->message,
            'location' => "{$log->file}:{$log->line}",
            'url' => $log->url,
            'method' => $log->method,
            'trace' => $log->trace,
            'occurrences' => $log->occurrences,
            'firstSeenAt' => $log->first_seen_at->format('d.m.Y H:i'),
            'lastSeenAt' => $log->last_seen_at->format('d.m.Y H:i'),
            'isResolved' => $log->resolved_at !== null,
            'resolveUrl' => route('admin.errors.resolve', $log),
            // What else the last occurrence's request did: e-mails sent and
            // records changed (the kit stores the request id on each).
            'during' => $during[$log->request_id] ?? [],
        ])->all();
    }

    /**
     * The e-mails and audit entries of these requests, by request id; the
     * audit entries named as in Záznam zmien (the site's audit.actions /
     * audit.types, with its own in site.php > audit_actions / audit_types).
     *
     * @param  list<string>  $ids
     * @return array<string, list<array{kind: string, text: string, at: string}>>
     */
    private function duringRequests(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = collect();
        if (Modules::enabled(Modules::MAIL_LOG)) {
            $rows = $rows->concat(EmailLog::query()->whereIn('request_id', $ids)->get()->map(fn (EmailLog $mail) => [
                'requestId' => $mail->request_id,
                'kind' => 'E-mail',
                'text' => trim(($mail->subject ?? class_basename((string) $mail->notification_class)).($mail->to ? " → {$mail->to}" : '')),
                'time' => $mail->sent_at,
            ]));
        }
        if (Modules::enabled(Modules::AUDIT)) {
            $actions = SiteTexts::list('audit.actions', 'audit_actions');
            $types = SiteTexts::list('audit.types', 'audit_types');
            $rows = $rows->concat(AuditLog::query()->whereIn('request_id', $ids)->get()->map(fn (AuditLog $entry) => [
                'requestId' => $entry->request_id,
                'kind' => $actions[$entry->action] ?? $entry->action,
                'text' => trim(($types[$entry->subject_type] ?? $entry->subject_type).' '.($entry->subject_label ?? "#{$entry->subject_id}").' · '.$entry->user_name),
                'time' => $entry->created_at,
            ]));
        }

        return $rows->sortBy('time')->groupBy('requestId')
            ->map(fn ($group) => $group->map(fn (array $row) => [
                'kind' => $row['kind'],
                'text' => $row['text'],
                'at' => $row['time']?->format('H:i:s') ?? '',
            ])->values()->all())
            ->all();
    }

    /** @return array<array-key, array<string, mixed>> */
    private function slow(string $type): array
    {
        return SlowLog::byKey($type)->take(20)
            ->map(fn (array $row) => [...$row, 'lastAt' => $row['lastAt']->format('d.m. H:i')])
            ->all();
    }
}
