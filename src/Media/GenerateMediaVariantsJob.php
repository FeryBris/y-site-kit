<?php

namespace YSiteKit\Media;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Throwable;
use YSiteKit\Queue\RunQueueController;

/**
 * Makes an image's variants (ImagePreset) from the stored original, around
 * its focal point, and merges them into `variants` - a job may make only
 * some (the sharing picture), the rest stay. An image narrower than
 * `media.variants_min_width` gets none of the default sizes. On the `media`
 * queue: /run-schedule starts one only with time to spare.
 */
class GenerateMediaVariantsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    /** @param  array<string, array<string, mixed>>  $variants  name => options */
    public function __construct(
        public MediaFile $media,
        public array $variants,
        public string $extension = 'webp',
    ) {
        $this->onQueue(RunQueueController::MEDIA_QUEUE);
    }

    /**
     * The uniqueness lock's limit: without one a dispatch rolled back after
     * taking it, or a worker dying mid-job, would swallow every later one
     * for this file. Well over $timeout, so a running job isn't doubled.
     */
    public function uniqueFor(): int
    {
        return 300;
    }

    /** Per file and set of variants: the sharing copy mustn't wait out the thumbnails' job. */
    public function uniqueId(): string
    {
        return 'media-variants-'.$this->media->id.'-'.implode(',', array_keys($this->variants));
    }

    public function handle(ImageProcessor $processor, MediaHasher $hasher): void
    {
        $this->media->refresh();

        // Too small for the default sizes: only the other variants, if any.
        $this->variants = ImagePreset::forWidth($this->variants, $this->media->width);

        if ($this->variants === []) {
            $this->media->update(['status' => MediaStatus::Completed, 'processed_at' => now(), 'processing_error' => null]);

            return;
        }

        try {
            $this->media->update(['status' => MediaStatus::Processing, 'processing_error' => null]);

            $originalHash = $this->media->original_sha256;

            if (! $originalHash) {
                throw new \RuntimeException("Media missing original_sha256: {$this->media->id}");
            }

            $source = Storage::disk(Media::disk())->path($this->media->path);
            $folder = Media::folder('variants').'/'.pathinfo($this->media->filename, PATHINFO_FILENAME);
            $generated = [];

            foreach ($this->variants as $name => $options) {
                // The focal point lives on the row: it reaches the crop and is
                // part of the file name, so a moved one makes a new file
                // instead of overwriting the old crop under a cached name.
                $options = array_merge($options, ['focal_x' => $this->media->focal_x, 'focal_y' => $this->media->focal_y]);

                $path = $folder.'/'.$hasher->variantFilename($originalHash, array_merge($options, ['name' => $name]), $this->extension);

                // The AVIF copy (`media.avif`, when the server writes AVIF): the same picture, encoded twice.
                $avif = Avif::appliesTo($name, $this->extension)
                    ? $folder.'/'.$hasher->variantFilename($originalHash, array_merge($options, ['name' => $name]), 'avif')
                    : null;

                $dimensions = $processor->process(
                    source: $source,
                    destination: $path,
                    options: array_merge($options, ['extension' => $this->extension]),
                    encoder: $processor->encoderFromExtension($this->extension, $options['quality'] ?? 85),
                    alsoAs: $avif ? [$avif => $processor->encoderFromExtension('avif', Avif::quality($options))] : [],
                );

                $generated[$name] = [
                    'path' => $path,
                    'width' => $dimensions['width'],
                    'height' => $dimensions['height'],
                    'sha256' => $hasher->storage($path),
                ];

                if ($avif) {
                    $generated[$name]['avif'] = ['path' => $avif, 'sha256' => $hasher->storage($avif)];
                }
            }

            // Read again: another job may have saved its own meanwhile.
            $this->media->refresh();
            $this->media->update([
                'variants' => array_merge($this->media->variants ?? [], $generated),
                'status' => MediaStatus::Completed,
                'processed_at' => now(),
            ]);
        } catch (Throwable $e) {
            $this->media->update(['status' => MediaStatus::Failed, 'processing_error' => $e->getMessage()]);

            throw $e;
        }
    }
}
