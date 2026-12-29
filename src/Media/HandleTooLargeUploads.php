<?php

namespace YSiteKit\Media;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A form over PHP's post_max_size arrives empty (PHP drops the body), and
 * Laravel's ValidatePostSize answers with an error page - the form lost.
 * This sends the person back to the form with "Súbor je príliš veľký"
 * under every upload field (`media.upload_fields`) and, through the site's
 * notifyUsing() callback, as its notification. In the web group, after the
 * session and the language. The message is the site's
 * `messages.upload_too_large` when it has one, else the kit's.
 */
class HandleTooLargeUploads
{
    /** @var (Closure(string): void)|null */
    private static ?Closure $notify = null;

    /** How the site shows the message beside the field errors (Inertia flash, a session key...). */
    public static function notifyUsing(?Closure $notify): void
    {
        self::$notify = $notify;
    }

    public static function message(): string
    {
        return Media::text('messages.upload_too_large', 'upload_too_large', ['size' => UploadLimit::fileMaxLabel()]);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $max = UploadLimit::postMaxBytes();

        if ($max > 0 && (int) $request->server('CONTENT_LENGTH') > $max) {
            $message = self::message();

            if (self::$notify) {
                (self::$notify)($message);
            }

            $fields = (array) config('y-site-kit.media.upload_fields', ['file', 'files', 'photo', 'photos', 'image', 'images', 'snapshot', 'snapshots', 'avatar']);

            return back()->withErrors(array_fill_keys($fields, $message));
        }

        return $next($request);
    }
}
