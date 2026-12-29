<?php

namespace YSiteKit\Media;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * What the media library takes (`media.extensions`: images, PDFs, videos)
 * and WebVTT captions for the videos. The type is read from the content
 * (like `mimes:`); a .vtt file is plain text by content, so it also needs
 * the extension.
 */
class MediaUploadType implements ValidationRule
{
    public const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'mp4', 'mov', 'webm'];

    /** @return list<string> */
    public static function extensions(): array
    {
        return array_values((array) config('y-site-kit.media.extensions', self::EXTENSIONS));
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }

        if (in_array(strtolower((string) $value->guessExtension()), self::extensions(), true) || self::isCaptions($value)) {
            return;
        }

        $fail('validation.mimes')->translate(['values' => implode(', ', [...self::extensions(), 'vtt'])]);
    }

    public static function isCaptions(UploadedFile $file): bool
    {
        return strtolower($file->getClientOriginalExtension()) === 'vtt'
            && in_array($file->getMimeType(), ['text/plain', 'text/vtt'], true);
    }
}
