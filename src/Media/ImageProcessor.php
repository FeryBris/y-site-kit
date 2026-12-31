<?php

namespace YSiteKit\Media;

use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Encoders\AvifEncoder;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\EncoderInterface;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Interfaces\ImageManagerInterface;

/**
 * One image in, one encoded image on the media disk out: the phone's
 * rotation applied, resized (never up, unless `allow_upscale`) or cut to
 * `fit` around the focal point, effects (blur, greyscale, brightness,
 * contrast, gamma). Intervention Image 4 - the site's ImageManager when
 * intervention/image-laravel binds one (its driver setting), else GD.
 */
class ImageProcessor
{
    /**
     * @param  array<string, mixed>  $options  width, height, fit, allow_upscale, focal_x, focal_y, blur, greyscale, brightness, contrast, gamma, extension, quality
     * @param  array<string, EncoderInterface>  $alsoAs  more copies of the same picture: destination => encoder (an AVIF beside the WebP)
     * @return array{width: int, height: int}
     */
    public function process(string $source, string $destination, array $options = [], ?EncoderInterface $encoder = null, ?string $disk = null, array $alsoAs = []): array
    {
        $image = $this->manager()->decode($source);

        $image->orient();

        $this->applyResize($image, $options);
        $this->applyEffects($image, $options);

        $encoder ??= $this->encoderFromExtension($options['extension'] ?? Media::imageExtension(), $options['quality'] ?? 85);

        Storage::disk($disk ?? Media::disk())->put($destination, (string) $image->encode($encoder));

        foreach ($alsoAs as $path => $extra) {
            Storage::disk($disk ?? Media::disk())->put($path, (string) $image->encode($extra));
        }

        return ['width' => $image->width(), 'height' => $image->height()];
    }

    public function encoderFromExtension(string $extension, int $quality = 85): EncoderInterface
    {
        return match (strtolower($extension)) {
            'png' => new PngEncoder,
            'jpg', 'jpeg' => new JpegEncoder(quality: $quality),
            'avif' => new AvifEncoder(quality: $quality),
            default => new WebpEncoder(quality: $quality),
        };
    }

    public function manager(): ImageManagerInterface
    {
        if (app()->bound(ImageManagerInterface::class)) {
            return app(ImageManagerInterface::class);
        }

        return ImageManager::usingDriver(extension_loaded('gd') || ! extension_loaded('imagick') ? GdDriver::class : ImagickDriver::class);
    }

    protected function applyResize(ImageInterface $image, array $options): void
    {
        $width = $options['width'] ?? null;
        $height = $options['height'] ?? null;

        if (! $width && ! $height) {
            return;
        }

        if (($options['allow_upscale'] ?? false) === false) {
            if ($width && $width > $image->width()) {
                $width = $image->width();
            }

            if ($height && $height > $image->height()) {
                $height = $image->height();
            }
        }

        if ($options['fit'] ?? false) {
            $this->coverAroundFocalPoint($image, $width, $height, $options['focal_x'] ?? null, $options['focal_y'] ?? null);

            return;
        }

        $image->scale(width: $width, height: $height);
    }

    protected function applyEffects(ImageInterface $image, array $options): void
    {
        if (isset($options['blur']) && $options['blur'] > 0) {
            $image->blur($options['blur']);
        }

        if ($options['greyscale'] ?? false) {
            $image->grayscale();
        }

        if (isset($options['brightness'])) {
            $image->brightness($options['brightness']);
        }

        if (isset($options['contrast'])) {
            $image->contrast($options['contrast']);
        }

        if (isset($options['gamma'])) {
            $image->gamma($options['gamma']);
        }
    }

    /**
     * Fills width x height, keeping the focal point (0-100 % of the image)
     * where CSS object-position would put it - so a square thumbnail shows
     * what the picker's preview and the pages show. Centred without one.
     */
    protected function coverAroundFocalPoint(ImageInterface $image, ?int $width, ?int $height, ?int $focalX, ?int $focalY): void
    {
        if ($focalX === null || $focalY === null || ! $width || ! $height) {
            $image->cover(width: $width ?? $image->width(), height: $height ?? $image->height());

            return;
        }

        $scale = max($width / $image->width(), $height / $image->height());
        $image->resize(
            width: max($width, (int) ceil($image->width() * $scale)),
            height: max($height, (int) ceil($image->height() * $scale)),
        );

        $image->crop(
            width: $width,
            height: $height,
            x: (int) round(($image->width() - $width) * $focalX / 100),
            y: (int) round(($image->height() - $height) * $focalY / 100),
        );
    }
}
