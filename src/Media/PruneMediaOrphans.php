<?php

namespace YSiteKit\Media;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use YSiteKit\Modules;

/**
 * Files in the media folders no media_files row points to - an upload
 * whose request died before its row was saved, variants left behind by an
 * old crop. Only those untouched for `media.orphan_hours` (an upload in
 * progress has no row yet). Rows are never touched: a file nothing on the
 * site uses still belongs to the library (MediaFile::unused()).
 */
class PruneMediaOrphans extends Command
{
    protected $signature = 'media:prune-orphans {--dry-run : List the files without deleting them}';

    protected $description = 'Delete files in the media folders that no media file row points to';

    public function handle(): int
    {
        if (! Modules::enabled(Modules::MEDIA)) {
            $this->components->warn('The media module is off (config/y-site-kit.php).');

            return self::FAILURE;
        }

        $orphans = self::find();
        $dryRun = (bool) $this->option('dry-run');

        foreach ($orphans as [$disk, $path]) {
            $this->line("  {$disk}: {$path}");

            if (! $dryRun) {
                Storage::disk($disk)->delete($path);
            }
        }

        $this->info(count($orphans).' file(s) '.($dryRun ? 'nothing points to (dry run).' : 'deleted.'));

        return self::SUCCESS;
    }

    /**
     * Every orphan as [disk, path], in the media folders (images, files,
     * variants) of the media disk and of each other disk the rows use.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function find(): array
    {
        $model = Media::model();
        $known = [];

        foreach ($model::query()->select(['id', 'disk', 'path', 'variants'])->lazyById() as $media) {
            $known[($media->disk ?: Media::disk()).':'.$media->path] = true;

            foreach (is_array($media->variants) ? $media->variants : [] as $variant) {
                if (isset($variant['path'])) {
                    $known[Media::disk().':'.$variant['path']] = true;
                }
            }
        }

        $folders = [Media::folder('images'), Media::folder('files'), Media::folder('variants')];
        $disks = array_unique([Media::disk(), ...$model::query()->whereNotNull('disk')->distinct()->pluck('disk')->all()]);

        $before = now()->subHours((int) config('y-site-kit.media.orphan_hours', 24))->getTimestamp();
        $orphans = [];

        foreach ($disks as $disk) {
            $storage = Storage::disk($disk);

            foreach (array_unique($folders) as $folder) {
                foreach ($storage->allFiles($folder) as $path) {
                    if (! isset($known["{$disk}:{$path}"]) && $storage->lastModified($path) < $before) {
                        $orphans[] = [$disk, $path];
                    }
                }
            }
        }

        return $orphans;
    }
}
