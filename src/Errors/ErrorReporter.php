<?php

namespace YSiteKit\Errors;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Error monitoring without a third-party service. Every exception Laravel
 * reports - the site's bootstrap/app.php:
 *
 *     $exceptions->report(fn (Throwable $exception) => ErrorReporter::record($exception));
 *
 * server errors, failed queued jobs and e-mails - is stored once per distinct
 * error (class + file + line) with a count (ErrorLog), and e-mailed at most
 * once per error per hour: config y-site-kit.errors.notification to the
 * addresses the site gives in its AppServiceProvider:
 *
 *     ErrorReporter::recipientsUsing(fn () => [...]);
 *
 * Recording must never cause an error of its own.
 */
final class ErrorReporter
{
    private static bool $recording = false;

    private static ?Closure $recipients = null;

    /** @param Closure(): iterable<string> $recipients the e-mail addresses */
    public static function recipientsUsing(?Closure $recipients): void
    {
        self::$recipients = $recipients;
    }

    /** @return list<string> who gets the mail (the Errors page can show it) */
    public static function recipients(): array
    {
        return self::$recipients ? collect((self::$recipients)())->filter()->unique()->values()->all() : [];
    }

    public static function record(Throwable $exception): void
    {
        if (self::$recording || ! config('y-site-kit.errors.enabled', true)) {
            return;
        }

        self::$recording = true;

        try {
            $log = self::store($exception);

            // After the response (always - also in console and queue): the
            // visitor whose request failed doesn't wait for the mail server.
            if (config('y-site-kit.errors.mail', true) && config('y-site-kit.errors.notification')
                && Cache::add("error-mail:{$log->fingerprint}", true, now()->addHour())) {
                defer(fn () => self::notify($log), always: true);
            }
        } catch (Throwable) {
            // The database or mail may be what's broken - stay silent.
        } finally {
            self::$recording = false;
        }
    }

    private static function store(Throwable $exception): ErrorLog
    {
        $file = Str::after($exception->getFile(), base_path().DIRECTORY_SEPARATOR);
        $fingerprint = sha1($exception::class.'|'.$file.'|'.$exception->getLine());
        // A routed request also under the console runner (the tests); a
        // command or queued job has none.
        $request = ! app()->runningInConsole() || request()->route() ? request() : null;

        $log = ErrorLog::firstOrNew(['fingerprint' => $fingerprint]);
        $log->fill([
            'class' => $exception::class,
            'message' => Str::limit($exception->getMessage(), 2000),
            'file' => $file,
            'line' => $exception->getLine(),
            // Without secrets in the query (the cron's key...).
            'url' => $request ? Str::limit($request->fullUrlWithoutQuery((array) config('y-site-kit.errors.hidden_query', ['key'])), 2000, '') : 'console',
            'method' => $request?->method(),
            'user_id' => $request?->user()?->getKey(),
            // The last occurrence's request - its e-mails and audit entries.
            'request_id' => RequestContext::id(),
            'trace' => Str::limit($exception->getTraceAsString(), 8000),
            'last_seen_at' => now(),
            // A resolved error that comes back is open again.
            'resolved_at' => null,
        ]);
        $log->occurrences = $log->exists ? $log->occurrences + 1 : 1;
        $log->first_seen_at ??= now();
        $log->save();

        return $log;
    }

    private static function notify(ErrorLog $log): void
    {
        try {
            $notification = config('y-site-kit.errors.notification');

            foreach (self::recipients() as $email) {
                Notification::route('mail', $email)->notifyNow(new $notification($log));
            }
        } catch (Throwable) {
            // The mail server may be what's broken - the error is stored anyway.
        }
    }
}
