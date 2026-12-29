<?php

namespace YSiteKit\Media;

use Illuminate\Console\Command;
use YSiteKit\Modules;

/**
 * Makes the default variants an image is missing - after a new size joins
 * `media.variants`, images uploaded before have only the older ones. Only
 * the missing sizes are made; the existing ones stay. An image narrower
 * than `media.variants_min_width` is left out (it gets no default sizes).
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
            ->map(fn (MediaFile $media) => [$media, array_diff_key($defaults, $media->variants ?? [])])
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
}
