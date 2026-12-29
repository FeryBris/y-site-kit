<?php

namespace YSiteKit\Media;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The media library's uploads: an image is re-encoded (`media.image_extension`,
 * WebP), hashed and stored, then its variants are made by
 * GenerateMediaVariantsJob after the transaction; any other file (PDF,
 * video, captions) is stored as it came. replace() / replaceFile() keep the
 * row, so every record using it shows the new version; delete() removes
 * the files too.
 *
 * Generic over the site's model (`media.model`), so static analysis sees it:
 * a site types its instance as `MediaFileService<\App\Models\MediaFile>`.
 *
 * @template TMedia of MediaFile
 */
class MediaFileService
{
    protected ?string $disk = null;

    public function __construct(
        protected ImageProcessor $processor,
        protected MediaHasher $hasher,
    ) {}

    /** Another disk for this instance's next calls - e.g. a private one for members' files. */
    public function onDisk(string $disk): static
    {
        $this->disk = $disk;

        return $this;
    }

    protected function disk(): string
    {
        return $this->disk ?? Media::disk();
    }

    /** The type of what is stored - images are re-encoded, so not the uploaded file's type. */
    public static function imageMimeType(string $extension): string
    {
        return match (strtolower($extension)) {
            'jpg', 'jpeg' => 'image/jpeg',
            default => 'image/'.strtolower($extension),
        };
    }

    /**
     * Any upload: an image goes through the image pipeline, anything else is stored.
     *
     * @return TMedia
     */
    public function upload(UploadedFile $file, ?string $note = null, ?Model $mediable = null, bool $queue = true, ?UploadedFile $snapshot = null): MediaFile
    {
        if ($this->isImage($file)) {
            // A browser-rendered snapshot is only for PDFs - an image gets its real thumbnail.
            return $this->uploadImage(file: $file, note: $note, mediable: $mediable, variants: ImagePreset::defaults(), queue: $queue);
        }

        return $this->uploadFile(file: $file, note: $note, mediable: $mediable, snapshot: $snapshot);
    }

    /**
     * @return TMedia
     */
    public function uploadImage(
        UploadedFile $file,
        ?string $note = null,
        ?Model $mediable = null,
        array $variants = [],
        ?string $extension = null,
        bool $queue = true,
        ?int $focalX = null,
        ?int $focalY = null,
    ): MediaFile {
        $extension ??= Media::imageExtension();

        return DB::transaction(function () use ($file, $note, $mediable, $variants, $extension, $queue, $focalX, $focalY) {
            $stored = $this->storeImageFile($file, $extension);

            // Kept as metadata, never to reuse an existing row: "I uploaded a
            // file" always means a new file (replace() is the deliberate swap).
            $originalHash = $this->hasher->sha256($stored['full_path']);

            $dimensions = $this->processor->process(
                source: $stored['full_path'],
                destination: $stored['path'],
                encoder: $this->processor->encoderFromExtension($extension),
                disk: $this->disk(),
            );

            /** @var TMedia $media */
            $media = Media::model()::create([
                'note' => $note,
                'filename' => $stored['filename'],
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => self::imageMimeType($extension),
                'extension' => $extension,
                'path' => $stored['path'],
                'disk' => $this->disk(),
                'size' => Storage::disk($this->disk())->size($stored['path']),
                'sha256' => $this->hasher->storage($stored['path'], $this->disk()),
                'original_sha256' => $originalHash,
                'width' => $dimensions['width'],
                'height' => $dimensions['height'],
                'focal_x' => $focalX,
                'focal_y' => $focalY,
                'status' => MediaStatus::Hashed,
            ]);

            // media() is a MorphMany (the columns on the media row): save() sets them.
            if ($mediable) {
                $mediable->media()->save($media);
            }

            $media->update(['status' => MediaStatus::Stored]);

            // After the commit, so the job finds the row.
            DB::afterCommit(function () use ($media, $variants, $extension, $queue) {
                $media->update(['status' => MediaStatus::Processing]);

                $queue
                    ? GenerateMediaVariantsJob::dispatch($media, $variants ?: ImagePreset::defaults(), $extension)
                    : GenerateMediaVariantsJob::dispatchSync($media, $variants ?: ImagePreset::defaults(), $extension);
            });

            return $media;
        });
    }

    /**
     * A PDF, video or captions file, stored as it came.
     *
     * @return TMedia
     */
    public function uploadFile(UploadedFile $file, ?string $note = null, ?Model $mediable = null, ?UploadedFile $snapshot = null): MediaFile
    {
        $folder = Media::folder('files');
        $extension = strtolower($file->getClientOriginalExtension());
        $filename = $this->uniqueFilename($file, $extension, $folder);
        $path = $file->storeAs($folder, $filename, $this->disk());
        $hash = $this->hasher->storage($path, $this->disk());

        return DB::transaction(function () use ($file, $note, $mediable, $path, $filename, $extension, $hash, $snapshot) {
            /** @var TMedia $media */
            $media = Media::model()::create([
                'note' => $note,
                'filename' => $filename,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getClientMimeType(),
                'extension' => $extension,
                'path' => $path,
                'disk' => $this->disk(),
                'size' => Storage::disk($this->disk())->size($path),
                'sha256' => $hash,
                'original_sha256' => $hash,
                'status' => MediaStatus::Completed,
                'processed_at' => now(),
            ]);

            if ($mediable) {
                $mediable->media()->save($media);
            }

            if ($snapshot) {
                $this->attachPdfSnapshot($media, $snapshot->getRealPath());
            }

            return $media;
        });
    }

    /**
     * A non-image file's (a PDF's) first page, rendered in the browser or by
     * a site's command, as its 'thumbnail' variant - the same crop as an
     * image's. On the media disk whatever the file's own. Never throws: a
     * bad snapshot means no thumbnail, never a failed upload.
     *
     * @param  TMedia  $media
     */
    public function attachPdfSnapshot(MediaFile $media, string $snapshotPath): bool
    {
        if (! @getimagesize($snapshotPath)) {
            return false;
        }

        try {
            $preset = ImagePreset::defaults()['thumbnail'] ?? ImagePreset::THUMBNAIL;
            $variantFilename = $this->hasher->variantFilename(
                originalHash: $media->original_sha256,
                options: array_merge($preset, ['name' => 'thumbnail']),
                extension: 'webp',
            );
            $variantPath = Media::folder('variants').'/'.pathinfo($media->filename, PATHINFO_FILENAME).'/'.$variantFilename;

            $dimensions = $this->processor->process(
                source: $snapshotPath,
                destination: $variantPath,
                options: $preset,
                encoder: $this->processor->encoderFromExtension('webp', $preset['quality'] ?? 80),
            );

            $media->update([
                'variants' => array_merge($media->variants ?? [], [
                    'thumbnail' => [
                        'path' => $variantPath,
                        'width' => $dimensions['width'],
                        'height' => $dimensions['height'],
                        'sha256' => $this->hasher->storage($variantPath),
                    ],
                ]),
            ]);

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * An image's new content in place - the same row, so every reference to
     * it (UI images, galleries, events...) shows the new picture. The old
     * files go only after the new ones are committed.
     *
     * @param  TMedia  $media
     * @return TMedia
     */
    public function replace(MediaFile $media, UploadedFile $file): MediaFile
    {
        if (! $this->isImage($file) || ! $media->is_image) {
            throw new \InvalidArgumentException('Both the existing record and the replacement file must be images.');
        }

        $extension = Media::imageExtension();
        $oldPath = $media->path;
        $oldVariants = is_array($media->variants) ? $media->variants : [];

        return DB::transaction(function () use ($media, $file, $extension, $oldPath, $oldVariants) {
            $stored = $this->storeImageFile($file, $extension);
            $originalHash = $this->hasher->sha256($stored['full_path']);

            $dimensions = $this->processor->process(
                source: $stored['full_path'],
                destination: $stored['path'],
                encoder: $this->processor->encoderFromExtension($extension),
                disk: $this->disk(),
            );

            $media->update([
                'filename' => $stored['filename'],
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => self::imageMimeType($extension),
                'extension' => $extension,
                'path' => $stored['path'],
                'size' => Storage::disk($this->disk())->size($stored['path']),
                'sha256' => $this->hasher->storage($stored['path'], $this->disk()),
                'original_sha256' => $originalHash,
                'width' => $dimensions['width'],
                'height' => $dimensions['height'],
                'variants' => null,
                'status' => MediaStatus::Stored,
                // A new picture (a crop too): the old focal point would point elsewhere.
                'focal_x' => null,
                'focal_y' => null,
            ]);

            DB::afterCommit(function () use ($media, $oldPath, $oldVariants, $extension) {
                if ($oldPath !== $media->path) {
                    $this->deleteIfExists($oldPath);
                }

                foreach ($oldVariants as $variant) {
                    $this->deleteIfExists($variant['path'] ?? null, Media::disk());
                }

                $media->update(['status' => MediaStatus::Processing]);
                GenerateMediaVariantsJob::dispatch($media, ImagePreset::defaults(), $extension);
            });

            return $media;
        });
    }

    /**
     * A non-image file's new content in place (a PDF, a video) - same row,
     * disk and folder. A PDF gets its first-page snapshot again.
     *
     * @param  TMedia  $media
     * @return TMedia
     */
    public function replaceFile(MediaFile $media, UploadedFile $file, ?UploadedFile $snapshot = null): MediaFile
    {
        if ($this->isImage($file) || $media->is_image) {
            throw new \InvalidArgumentException('Neither the existing record nor the replacement may be an image.');
        }

        $this->onDisk($media->disk ?? Media::disk());

        $oldPath = $media->path;
        // Snapshot thumbnails are on the media disk (attachPdfSnapshot()).
        $oldThumbnail = $media->variants['thumbnail']['path'] ?? null;

        $extension = strtolower($file->getClientOriginalExtension());
        $folder = $oldPath ? dirname($oldPath) : Media::folder('files');
        $filename = $this->uniqueFilename($file, $extension, $folder);
        $path = $file->storeAs($folder, $filename, $this->disk());
        $hash = $this->hasher->storage($path, $this->disk());

        $media->update([
            'filename' => $filename,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getClientMimeType(),
            'extension' => $extension,
            'path' => $path,
            'size' => Storage::disk($this->disk())->size($path),
            'sha256' => $hash,
            'original_sha256' => $hash,
            'variants' => null,
            'status' => MediaStatus::Completed,
            'processed_at' => now(),
        ]);

        if ($oldPath !== $path) {
            $this->deleteIfExists($oldPath);
        }
        $this->deleteIfExists($oldThumbnail, Media::disk());

        if ($snapshot) {
            $this->attachPdfSnapshot($media, $snapshot->getRealPath());
        }

        return $media;
    }

    /**
     * Makes a stuck image's variants right in this request (no queue worker,
     * or the job died) - each file's; returns those that failed again.
     *
     * @param  iterable<TMedia>  $files
     * @return Collection<int, TMedia>
     */
    public function reprocess(iterable $files): Collection
    {
        /** @var Collection<int, TMedia> $files */
        $files = collect($files);

        return $files->reject(function (MediaFile $file): bool {
            try {
                GenerateMediaVariantsJob::dispatchSync($file, ImagePreset::defaults(), Media::imageExtension());

                return true;
            } catch (\Throwable $e) {
                report($e);

                return false;
            }
        })->values();
    }

    /**
     * Unlinks a file from the record using it - it stays in the library and can be picked again.
     *
     * @param  TMedia  $media
     * @return TMedia
     */
    public function detach(MediaFile $media): MediaFile
    {
        $media->mediable()->dissociate();
        $media->save();

        return $media;
    }

    /**
     * The row and its files: the file on its own disk, the variants on the media disk.
     *
     * @param  TMedia  $media
     */
    public function delete(MediaFile $media): void
    {
        $this->deleteIfExists($media->path, $media->disk ?? Media::disk());

        foreach (is_array($media->variants) ? $media->variants : [] as $variant) {
            $this->deleteIfExists($variant['path'] ?? null, Media::disk());
        }

        $media->delete();
    }

    /**
     * A stored (non-image) file onto another disk, keeping the row - e.g. a
     * PDF made private goes to the private disk.
     *
     * @param  TMedia  $media
     * @return TMedia
     */
    public function moveToDisk(MediaFile $media, string $disk): MediaFile
    {
        $from = $media->disk ?? Media::disk();

        if ($from === $disk || ! $media->path || ! Storage::disk($from)->exists($media->path)) {
            return $media;
        }

        $folder = dirname($media->path);
        $name = pathinfo($media->path, PATHINFO_FILENAME);
        $extension = pathinfo($media->path, PATHINFO_EXTENSION);
        $path = $media->path;

        for ($counter = 1; Storage::disk($disk)->exists($path); $counter++) {
            $path = "{$folder}/{$name}-{$counter}.{$extension}";
        }

        Storage::disk($disk)->writeStream($path, Storage::disk($from)->readStream($media->path));
        Storage::disk($from)->delete($media->path);

        $media->update(['disk' => $disk, 'path' => $path, 'filename' => basename($path)]);

        return $media;
    }

    public function isImage(UploadedFile $file): bool
    {
        return Str::startsWith((string) $file->getMimeType(), 'image/');
    }

    /**
     * @param  TMedia  $media
     */
    public function url(MediaFile $media): string
    {
        return Storage::disk($this->disk())->url($media->path);
    }

    /** @return array{path: string, filename: string, full_path: string} The upload as it came, in the images folder (re-encoded in place next). */
    protected function storeImageFile(UploadedFile $file, ?string $extension = null): array
    {
        $folder = Media::folder('images');
        $filename = $this->uniqueFilename($file, $extension ?? Media::imageExtension(), $folder);
        $path = $file->storeAs($folder, $filename, $this->disk());

        return ['path' => $path, 'filename' => $filename, 'full_path' => Storage::disk($this->disk())->path($path)];
    }

    protected function deleteIfExists(?string $path, ?string $disk = null): void
    {
        $disk ??= $this->disk();

        if ($path && Storage::disk($disk)->exists($path)) {
            Storage::disk($disk)->delete($path);
        }
    }

    /** The original name as a slug, "-1", "-2"... when it's taken in the folder. */
    protected function uniqueFilename(UploadedFile $file, string $extension, string $folder): string
    {
        $name = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'file';
        $filename = "{$name}.{$extension}";

        for ($counter = 1; Storage::disk($this->disk())->exists("{$folder}/{$filename}"); $counter++) {
            $filename = "{$name}-{$counter}.{$extension}";
        }

        return $filename;
    }
}
