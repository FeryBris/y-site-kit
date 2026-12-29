<?php

namespace YSiteKit\Media;

use Illuminate\Support\Facades\Lang;

/**
 * The media module's settings in one place (config y-site-kit.media): the
 * site's model, the disk, the folders, the image sizes.
 */
final class Media
{
    /** @return class-string<MediaFile> The site's model (`media.model`, else App\Models\MediaFile when it exists). */
    public static function model(): string
    {
        $model = config('y-site-kit.media.model');

        if (is_string($model) && $model !== '') {
            return $model;
        }

        return class_exists('App\\Models\\MediaFile') ? 'App\\Models\\MediaFile' : MediaFile::class;
    }

    /** The public disk images, their variants and the media library's files go to. */
    public static function disk(): string
    {
        return (string) config('y-site-kit.media.disk', 'public');
    }

    /** 'images', 'files' or 'variants' - the folder on the disk. */
    public static function folder(string $kind): string
    {
        return trim((string) config("y-site-kit.media.folders.{$kind}", "media/{$kind}"), '/');
    }

    /** The format images are stored in (re-encoded on upload). */
    public static function imageExtension(): string
    {
        return strtolower((string) config('y-site-kit.media.image_extension', 'webp'));
    }

    /** The site's own text when it has one (editable as a site text), else the kit's. */
    public static function text(string $own, string $key, array $replace = []): string
    {
        return Lang::has($own) ? __($own, $replace) : __('y-site-kit::media.'.$key, $replace);
    }
}
