<?php

namespace YSiteKit\Mail;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\SentMessage;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use YSiteKit\Errors\RequestContext;

/**
 * Records every e-mail sent (the mail-log module): a mail notification when
 * it's sent (NotificationSent, so the row knows whom it went to), any other
 * e-mail - a Mailable - from MessageSent. To and subject are read off the
 * message actually sent; toMail() is never called again (it has side
 * effects: a new password-reset token would break the link just sent).
 * A failure is only logged - it never stops the e-mail.
 */
final class MailLogger
{
    public static function notificationSent(NotificationSent $event): void
    {
        if ($event->channel !== 'mail') {
            return;
        }

        self::safely(fn () => self::write(
            $event->response instanceof SentMessage ? $event->response->getOriginalMessage() : null,
            get_class($event->notification),
            $event->notifiable instanceof Model ? $event->notifiable : null,
        ));
    }

    public static function messageSent(MessageSent $event): void
    {
        // A notification's e-mail: notificationSent() records it.
        if (isset($event->data['__laravel_notification'])) {
            return;
        }

        self::safely(fn () => self::write(
            $event->sent->getOriginalMessage(),
            $event->data['__laravel_mailable'] ?? 'mail',
            null,
        ));
    }

    private static function write(mixed $message, string $class, ?Model $notifiable): void
    {
        $email = $message instanceof Email ? $message : null;

        EmailLog::create([
            'notifiable_type' => $notifiable?->getMorphClass(),
            'notifiable_id' => $notifiable?->getKey(),
            'to' => $email ? (mb_substr(collect($email->getTo())->map(fn (Address $address) => $address->getAddress())->implode(', '), 0, 255) ?: null) : null,
            'notification_class' => $class,
            'channel' => 'mail',
            'subject' => $email ? (mb_substr((string) $email->getSubject(), 0, 255) ?: null) : null,
            'request_id' => RequestContext::id(),
            'sent_at' => now(),
        ]);
    }

    private static function safely(callable $write): void
    {
        try {
            $write();
        } catch (\Throwable $exception) {
            Log::warning('Failed to record an email_logs entry', ['message' => $exception->getMessage()]);
        }
    }
}
