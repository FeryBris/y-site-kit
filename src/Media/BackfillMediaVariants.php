<?php

namespace YSiteKit\Media;

use Illuminate\Console\Command;
use YSiteKit\Modules;

/**
 * Makes the default variants an image is missing - after a new size joins
 * `media.variants`, images uploaded before have only the older ones. Only
 * the missing sizes are made; the existing ones stay. An image narrower
 * than `media.variants_min_width` is left out (it gets no default sizes).
 * With `media.avif` on (and a server writing AVIF), a size without its AVIF
 * copy counts as missing too: it's made again, with the copy.
 */
class BackfillMediaVariants extends Command
{
    protected $signature = 'media:backfill-variants
        {--queue : Put the work on the media queue instead of doing it now}
        {--dry-run : List the images and their missing sizes without making anything}';

    protected $description = 'Make the default image variants existing images are missing';

    public function handle(): int
    {
        if (! Modules::enabled(Modules::MEDIA)) {
            $this->components->warn('The media module is off (config/y-site-kit.php).');

            return self::FAILURE;
        }

        $defaults = ImagePreset::defaults();

        $targets = Media::model()::query()
            ->where('mime_type', 'like', 'image/%')
            ->whereNotNull('original_sha256')
            ->get()
            ->filter(fn (MediaFile $media) => ImagePreset::wantsDefaults($media->width))
            ->map(fn (MediaFile $media) => [$media, static::missing($media, $defaults)])
            ->filter(fn (array $target) => $target[1] !== []);

        if ($targets->isEmpty()) {
            $this->info('Nothing to do - every image has all its variants.');

            return self::SUCCESS;
        }

        $this->info($targets->count().' image(s) to process'.($this->option('dry-run') ? ' (dry run):' : '.'));

        foreach ($targets as [$media, $missing]) {
            $this->line("  [{$media->id}] {$media->filename}: ".implode(', ', array_keys($missing)));

            if ($this->option('dry-run')) {
                continue;
            }

            try {
                $this->option('queue')
                    ? GenerateMediaVariantsJob::dispatch($media, $missing, Media::imageExtension())
                    : GenerateMediaVariantsJob::dispatchSync($media, $missing, Media::imageExtension());
            } catch (\Throwable $e) {
                $this->error("    failed: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, array<string, mixed>>  $defaults
     * @return array<string, array<string, mixed>> The default sizes this image lacks.
     */
    public static function missing(MediaFile $media, array $defaults): array
    {
        $variants = $media->variants ?? [];

        return array_filter($defaults, fn (array $options, string $name) => ! isset($variants[$name])
            || (! isset($variants[$name]['avif']) && Avif::appliesTo($name, Media::imageExtension())), ARRAY_FILTER_USE_BOTH);
    }
}
