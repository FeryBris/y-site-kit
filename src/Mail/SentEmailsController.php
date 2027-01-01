<?php

namespace YSiteKit\Mail;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use YSiteKit\Admin\AdminAreas;
use YSiteKit\Queue\QueuedEmails;

/**
 * Systém > Odoslané e-maily (the sent-emails admin area, AdminAreas) - what
 * the app handed to the mail server (email_logs), and the e-mails still
 * waiting in the queue or failed there. Whether one reached the inbox is in
 * the host's mail logs.
 */
class SentEmailsController
{
    public const RESOURCE = 'admin.sent-emails';

    /** The site's translation lists naming the e-mails, later ones win (`y-site-kit.sent_emails.types`). */
    public const TYPES = ['sent-emails.types', 'site.sent_emails'];

    /**
     * Notification / Mailable class basename => what admins call it: the
     * site's lists (`y-site-kit.sent_emails.types` - translation keys, by
     * default lang/{locale}/sent-emails.php > types, then site.php >
     * sent_emails), merged in order.
     *
     * @return array<string, string>
     */
    public static function types(): array
    {
        $keys = config('y-site-kit.sent_emails.types') ?: self::TYPES;
        $types = [];

        foreach ((array) $keys as $key) {
            $list = Lang::has($key) ? __($key) : null;
            $types = [...$types, ...(is_array($list) ? $list : [])];
        }

        return $types;
    }

    public static function label(?string $class): string
    {
        $name = class_basename((string) $class);

        return self::types()[$name] ?? $name;
    }

    public function index(Request $request): mixed
    {
        $filters = [
            'type' => $request->query('type'),
            'search' => $request->query('search'),
        ];

        return AdminAreas::pages()->render(self::RESOURCE, 'index', [
            'items' => fn () => SentEmailResource::collection(EmailLog::query()
                ->when($filters['type'], fn (Builder $q, string $type) => $q->whereIn('notification_class', self::classesNamed($type)))
                ->when($filters['search'], fn (Builder $q, string $search) => $q->where(
                    fn (Builder $q) => $q->where('to', 'like', "%{$search}%")->orWhere('subject', 'like', "%{$search}%")
                ))
                ->latest('id')
                ->paginate(50)
                ->appends($request->query())),
            'waiting' => fn () => self::present(QueuedEmails::waiting()),
            'failed' => fn () => self::present(QueuedEmails::failed()),
            'filters' => $filters,
            'typeOptions' => fn () => collect(self::types())
                ->map(fn ($label, $value) => compact('value', 'label'))
                ->values(),
        ]);
    }

    /**
     * The logged classes of a type: a notification (App\\Notifications\\X) or a
     * site's Mailable (App\\Mail\\X) - the filter goes by the class basename.
     *
     * @return list<string>
     */
    private static function classesNamed(string $type): array
    {
        return EmailLog::query()->distinct()->pluck('notification_class')
            ->filter(fn (?string $class) => class_basename((string) $class) === $type)
            ->values()
            ->all();
    }

    /** The page's date format (y-site-kit.sent_emails.date_format). */
    public static function dateFormat(): string
    {
        $format = config('y-site-kit.sent_emails.date_format');

        return is_string($format) && $format !== '' ? $format : 'j. n. Y H:i';
    }

    /**
     * @param  Collection<int, array{class: string, since: Carbon, error: ?string}>  $jobs
     * @return list<array{type: string, since: string, error: ?string}>
     */
    private static function present(Collection $jobs): array
    {
        return $jobs->map(fn (array $job) => [
            'type' => self::label($job['class']),
            'since' => $job['since']->format(self::dateFormat()),
            'error' => $job['error'],
        ])->values()->all();
    }
}
