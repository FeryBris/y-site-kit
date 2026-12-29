<?php

namespace YSiteKit\Media;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Lang;

/**
 * A media library upload's size: videos up to `media.max_video_kb`
 * (500 MB), anything else up to `media.max_kb` (20 MB). The message is the
 * site's `validation.media_size` when it has one, else the kit's.
 */
class MediaUploadSize implements ValidationRule
{
    public const MAX_KB = 20000;

    public const MAX_VIDEO_KB = 512000;

    public static function maxKb(): int
    {
        return (int) config('y-site-kit.media.max_kb', self::MAX_KB);
    }

    public static function maxVideoKb(): int
    {
        return (int) config('y-site-kit.media.max_video_kb', self::MAX_VIDEO_KB);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }

        $maxKb = str_starts_with((string) $value->getMimeType(), 'video/') ? self::maxVideoKb() : self::maxKb();

        if ($value->getSize() / 1024 > $maxKb) {
            $fail(Lang::has('validation.media_size') ? 'validation.media_size' : 'y-site-kit::media.too_large')->translate([
                'max' => self::megabytes(self::maxKb()),
                'video' => self::megabytes(self::maxVideoKb()),
            ]);
        }
    }

    private static function megabytes(int $kb): string
    {
        return round($kb / 1024).' MB';
    }
}
