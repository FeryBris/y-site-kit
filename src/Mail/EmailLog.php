<?php

namespace YSiteKit\Mail;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One sent e-mail (Odoslané e-maily): a mail notification, with whom it went
 * to, or a Mailable. `notification_class` is the notification's or the
 * Mailable's class. Written by MailLogger.
 */
class EmailLog extends Model
{
    use MassPrunable;

    protected $table = 'email_logs';

    protected $fillable = [
        'notifiable_type',
        'notifiable_id',
        'to',
        'notification_class',
        'channel',
        'subject',
        'request_id',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
        ];
    }

    public function notifiable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Whether $notificationClass went to $notifiable in the last $minutes -
     * for a "don't send the same e-mail too often" cooldown.
     */
    public static function sentRecently(object $notifiable, string $notificationClass, int $minutes): bool
    {
        return static::query()
            ->where('notifiable_type', $notifiable->getMorphClass())
            ->where('notifiable_id', $notifiable->getKey())
            ->where('notification_class', $notificationClass)
            ->where('sent_at', '>=', now()->subMinutes($minutes))
            ->exists();
    }

    /** What's old (y-site-kit:prune): entries older than `mail_log.retention_months`. */
    public function prunable(): Builder
    {
        return static::query()->where('sent_at', '<', now()->subMonths((int) config('y-site-kit.mail_log.retention_months', 12)));
    }

    /** Deletes what prunable() selects; returns how many. */
    public static function pruneOld(): int
    {
        return (new static)->pruneAll();
    }
}
