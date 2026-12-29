<?php

namespace YSiteKit\Media;

/**
 * The image sizes. The defaults every upload gets are `media.variants`
 * (these constants unless the site changes them), the sharing picture
 * `media.share`, the srcset's sizes `media.srcset`.
 */
class ImagePreset
{
    // The same options as the sites had (`responsive` too): a variant's file
    // name is hashed from them, so a regenerated one keeps its name.

    /** Small square thumbnail (admin lists, cards). */
    public const THUMBNAIL = ['width' => 200, 'height' => 200, 'fit' => true, 'quality' => 80, 'responsive' => false];

    /** A card or tile around 400 px wide on the screen. */
    public const SMALL = ['width' => 400, 'quality' => 82, 'responsive' => true];

    public const MEDIUM = ['width' => 800, 'quality' => 85, 'responsive' => true];

    public const LARGE = ['width' => 1600, 'quality' => 90, 'responsive' => true];

    /** Tiny blurred placeholder, shown while a photo loads. */
    public const BLURRED_PREVIEW = ['width' => 50, 'blur' => 15, 'quality' => 40, 'responsive' => false];

    /**
     * The picture a shared link shows (og:image) - 1200 x 630, cut around
     * the focal point, as JPEG: not every network reads WebP.
     */
    public const SHARE = ['width' => 1200, 'height' => 630, 'fit' => true, 'quality' => 85, 'allow_upscale' => false];

    /** The proportional sizes for `srcset`, smallest first. */
    public const SRCSET = ['small', 'medium', 'large'];

    /** @return array<string, array<string, mixed>> The variants every image upload gets. */
    public static function defaults(): array
    {
        return config('y-site-kit.media.variants') ?: [
            'thumbnail' => self::THUMBNAIL,
            'small' => self::SMALL,
            'medium' => self::MEDIUM,
            'large' => self::LARGE,
            'preview' => self::BLURRED_PREVIEW,
        ];
    }

    /**
     * Whether an image this wide gets the default variants: not when it is
     * narrower than `media.variants_min_width` (null = every image does, as
     * does one whose width isn't known). A site storing many tiny icons sets
     * it - they would only get copies of themselves.
     */
    public static function wantsDefaults(int|string|null $width): bool
    {
        $min = config('y-site-kit.media.variants_min_width');

        return $min === null || $width === null || (int) $width >= (int) $min;
    }

    /**
     * The variants to make of an image this wide: the given ones without the
     * default sizes when it is too small for them (wantsDefaults()); other
     * variants (a site's crops, the sharing picture) stay.
     *
     * @param  array<string, array<string, mixed>>  $variants
     * @return array<string, array<string, mixed>>
     */
    public static function forWidth(array $variants, int|string|null $width): array
    {
        return self::wantsDefaults($width) ? $variants : array_diff_key($variants, self::defaults());
    }

    /** @return array<string, mixed> */
    public static function share(): array
    {
        return config('y-site-kit.media.share') ?: self::SHARE;
    }

    /** @return list<string> */
    public static function srcset(): array
    {
        return config('y-site-kit.media.srcset') ?: self::SRCSET;
    }
}
