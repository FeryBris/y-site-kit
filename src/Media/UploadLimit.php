<?php

namespace YSiteKit\Media;

/**
 * What the server lets one request upload: PHP's post_max_size (the whole
 * form) and upload_max_filesize (one file) - the media limits
 * (MediaUploadSize) only speak when PHP allows that much.
 * HandleTooLargeUploads, Kontrola webu, Systém > Prostredie.
 */
final class UploadLimit
{
    /** The whole request, in bytes (0 = no limit). */
    public static function postMaxBytes(): int
    {
        return self::bytes((string) ini_get('post_max_size'));
    }

    /** The biggest file that gets through, in bytes (0 = no limit). */
    public static function fileMaxBytes(): int
    {
        $limits = array_filter([self::postMaxBytes(), self::bytes((string) ini_get('upload_max_filesize'))]);

        return $limits ? min($limits) : 0;
    }

    /** "8 MB", "1,5 MB" (the language's decimal mark), or "bez limitu". */
    public static function fileMaxLabel(): string
    {
        $bytes = self::fileMaxBytes();

        if (! $bytes) {
            return __('y-site-kit::media.no_limit');
        }

        $decimal = __('y-site-kit::media.decimal');

        return rtrim(rtrim(number_format($bytes / 1048576, 1, $decimal, ''), '0'), $decimal).' MB';
    }

    /** Whether PHP lets through a file as big as the media library takes (Kontrola webu). */
    public static function allowsMediaUploads(): bool
    {
        return self::fileMaxBytes() === 0 || self::fileMaxBytes() >= MediaUploadSize::maxKb() * 1024;
    }

    /** "8M" / "512K" / "1G" / "1048576" -> bytes. */
    public static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || (int) $value <= 0) {
            return 0;
        }

        return (int) $value * match (strtolower(substr($value, -1))) {
            'g' => 1073741824,
            'm' => 1048576,
            'k' => 1024,
            default => 1,
        };
    }
}
