<?php

namespace YSiteKit\Media;

use Intervention\Image\Encoders\AvifEncoder;
use Throwable;

/**
 * AVIF copies beside the variants (`media.avif`, off by default): each
 * srcset size (or `media.avif_variants`) gets a smaller AVIF file next to
 * its WebP one, kept in the variant as `avif` => [path, sha256]. Only when
 * the server's image library can write AVIF (supported(), asked once per
 * process): without it nothing is made and nothing breaks - the site check
 * says so.
 */
final class Avif
{
    private static ?bool $supported = null;

    /** The site wants AVIF copies (`media.avif`). */
    public static function wanted(): bool
    {
        return (bool) config('y-site-kit.media.avif', false);
    }

    /** Wanted and possible on this server. */
    public static function enabled(): bool
    {
        return self::wanted() && self::supported();
    }

    /**
     * Whether GD / Imagick (the driver the media module uses) writes AVIF:
     * a 2 x 2 image really encodes - asking the driver isn't enough, a GD
     * built without an AV1 encoder lists the format but fails to write it.
     */
    public static function supported(): bool
    {
        if (self::$supported !== null) {
            return self::$supported;
        }

        try {
            $image = app(ImageProcessor::class)->manager()->createImage(2, 2);

            return self::$supported = strlen((string) $image->encode(new AvifEncoder(quality: 50))) > 0;
        } catch (Throwable) {
            return self::$supported = false;
        }
    }

    /** Forgets the answer (tests, a long-running worker after a change). */
    public static function flush(?bool $supported = null): void
    {
        self::$supported = $supported;
    }

    /** @return list<string> The variants that get an AVIF copy (null = the srcset sizes). */
    public static function variants(): array
    {
        $names = config('y-site-kit.media.avif_variants');

        return is_array($names) && $names !== [] ? array_values($names) : ImagePreset::srcset();
    }

    /** Whether this variant, made in this format, gets an AVIF copy. */
    public static function appliesTo(string $variant, string $extension): bool
    {
        return strtolower($extension) !== 'avif' && in_array($variant, self::variants(), true) && self::enabled();
    }

    /** The AVIF copy's quality: `media.avif_quality`, else the variant's own. */
    public static function quality(array $options): int
    {
        return (int) (config('y-site-kit.media.avif_quality') ?? $options['quality'] ?? 85);
    }

    /**
     * The paths of a stored `variants` value's files - each variant's and
     * its AVIF copy's (deleting, the orphan check).
     *
     * @return list<string>
     */
    public static function paths(mixed $variants): array
    {
        $paths = [];

        foreach (is_array($variants) ? $variants : [] as $variant) {
            foreach ([$variant['path'] ?? null, $variant['avif']['path'] ?? null] as $path) {
                if (is_string($path) && $path !== '') {
                    $paths[] = $path;
                }
            }
        }

        return $paths;
    }
}
