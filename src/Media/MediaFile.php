<?php

namespace YSiteKit\Media;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * One file of the media library (table media_files). The site's model
 * extends it (its factory, the translated `alt`, its relations - UI images,
 * galleries, users - and the owners' labels) and is named in `media.model`.
 *
 * @property-read string|null $url
 * @property-read string|null $thumbnail_url
 * @property-read string|null $placeholder_url
 * @property-read string $readable_size
 * @property-read bool $is_image
 * @property-read bool $is_pdf
 * @property-read string|null $full_path
 * @property-read string|null $full_thumbnail_path
 */
class MediaFile extends Model
{
    /** Images still without their variants after this long are "stuck" (`media.stuck_minutes`). */
    public const STUCK_AFTER_MINUTES = 5;

    protected $table = 'media_files';

    protected $fillable = [
        'note',
        'filename',
        'original_name',
        'mime_type',
        // An image of the admin's Dokumentácia - not offered for the site.
        'is_admin_only',
        'extension',
        'path',
        'disk',
        'size',
        'width',
        'height',
        'sha256',
        'original_sha256',
        // The file as picked, before the browser shrank it - finds the same photo again.
        'source_sha256',
        'status',
        'processing_error',
        'processed_at',
        'variants',
        'focal_x',
        'focal_y',
        'mediable_type',
        'mediable_id',
    ];

    protected $appends = [
        'url',
        'thumbnail_url',
        'placeholder_url',
        'readable_size',
        'is_image',
        'is_pdf',
    ];

    protected function casts(): array
    {
        return [
            'variants' => 'array',
            'processed_at' => 'datetime',
            'status' => MediaStatus::class,
            'is_admin_only' => 'boolean',
        ];
    }

    /** @return MorphTo<Model, $this> The record it's attached to directly (a user's photo...). */
    public function mediable(): MorphTo
    {
        return $this->morphTo();
    }

    public static function stuckAfterMinutes(): int
    {
        return (int) config('y-site-kit.media.stuck_minutes', static::STUCK_AFTER_MINUTES);
    }

    // images() / files() / pdfs() feed the site's pickers and the library -
    // the docs' own images (is_admin_only) stay out of them.

    #[Scope]
    protected function images(Builder $query): void
    {
        $query->where('mime_type', 'like', 'image/%')->forSite();
    }

    #[Scope]
    protected function files(Builder $query): void
    {
        $query->where('mime_type', 'not like', 'image/%')->forSite();
    }

    #[Scope]
    protected function pdfs(Builder $query): void
    {
        $query->where('mime_type', 'application/pdf')->forSite();
    }

    /** Not an image of the admin's Dokumentácia. */
    #[Scope]
    protected function forSite(Builder $query): void
    {
        $query->where($this->qualifyColumn('is_admin_only'), false);
    }

    #[Scope]
    protected function completed(Builder $query): void
    {
        $query->where('status', MediaStatus::Completed);
    }

    #[Scope]
    protected function processing(Builder $query): void
    {
        $query->where('status', MediaStatus::Processing);
    }

    /**
     * Images still without their variants after `media.stuck_minutes`, or
     * whose processing failed - no queue worker running, or the job died.
     * The media library offers to process them right away
     * (MediaFileService::reprocess()).
     */
    #[Scope]
    protected function stuck(Builder $query): void
    {
        $query->images()->where(fn ($query) => $query
            ->where('status', MediaStatus::Failed)
            ->orWhere(fn ($query) => $query
                ->whereIn('status', [MediaStatus::Stored, MediaStatus::Hashed, MediaStatus::Processing])
                ->where('updated_at', '<', now()->subMinutes(static::stuckAfterMinutes()))));
    }

    /** Used nowhere on the site - see MediaUsage. */
    #[Scope]
    protected function unused(Builder $query): void
    {
        MediaUsage::whereUnused($query);
    }

    protected function url(): Attribute
    {
        return Attribute::get(function (): ?string {
            if (! $this->path) {
                return null;
            }

            // A private disk's file has no public URL - admins preview it
            // through the site's guarded stream (`media.private_route`).
            if (! $this->isOnPublicDisk()) {
                $route = (string) config('y-site-kit.media.private_route', 'admin.media-files.file');

                return Route::has($route) ? route($route, $this) : null;
            }

            return $this->publicUrl($this->path);
        });
    }

    /**
     * A public-disk file's URL with `?v=<updated_at>`, so a file replaced
     * under the same name is fetched again instead of served from cache.
     */
    public function publicUrl(string $path): string
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(Media::disk());
        $url = $disk->url($path);

        return $this->updated_at ? "{$url}?v={$this->updated_at->getTimestamp()}" : $url;
    }

    public function isOnPublicDisk(): bool
    {
        return ($this->disk ?? Media::disk()) === Media::disk();
    }

    protected function thumbnailUrl(): Attribute
    {
        return Attribute::get(function (): ?string {
            // thumbnail_path is the sites' old column, never filled now.
            $path = $this->variants['thumbnail']['path'] ?? $this->attributes['thumbnail_path'] ?? null;

            return $path ? $this->publicUrl($path) : null;
        });
    }

    protected function placeholderUrl(): Attribute
    {
        return Attribute::get(function (): ?string {
            $path = $this->variants['preview']['path'] ?? null;

            return $path ? $this->publicUrl($path) : null;
        });
    }

    /** One named variant's URL, null until it's made. */
    public function variantUrl(string $name): ?string
    {
        $path = $this->variants[$name]['path'] ?? null;

        return $path ? $this->publicUrl($path) : null;
    }

    /**
     * `src` + `srcset` for showing the image at its size on the screen: the
     * srcset sizes (small 400, medium 800, large 1600 px), the original only
     * when there's no large one. The same rule as the sites' mediaHelper.ts.
     * With the focal point as CSS object-position, and the original's width
     * and height (the image's proportions, so the page doesn't jump), and the
     * `<picture>` sources (pictureSources(): AVIF first, when made).
     *
     * @return array{alt: string|null, src: string|null, srcset: string|null, position: string|null, width: int|null, height: int|null, sources: list<array{type: string, srcset: string}>}
     */
    public function responsiveImage(): array
    {
        $candidates = collect(ImagePreset::srcset())
            ->map(fn (string $name) => $this->variants[$name] ?? null)
            ->filter(fn ($variant) => isset($variant['path'], $variant['width']))
            ->map(fn (array $variant) => ['url' => $this->publicUrl($variant['path']), 'width' => (int) $variant['width']]);

        if (! isset($this->variants['large']) && $this->url && $this->width) {
            $candidates->push(['url' => $this->url, 'width' => (int) $this->width]);
        }

        $candidates = $candidates->keyBy('width')->sortKeys()->values();

        return [
            'alt' => $this->altText(),
            'src' => $candidates->last()['url'] ?? $this->url,
            'srcset' => $candidates->count() > 1
                ? $candidates->map(fn (array $candidate) => "{$candidate['url']} {$candidate['width']}w")->implode(', ')
                : null,
            'position' => $this->objectPosition(),
            'width' => $this->width ? (int) $this->width : null,
            'height' => $this->height ? (int) $this->height : null,
            'sources' => $this->pictureSources(),
        ];
    }

    /**
     * The `<source>` elements of a `<picture>`: a srcset per format, the
     * smallest file first - AVIF (`media.avif`), then the variants' own
     * format (WebP). Only formats the image has: none before its variants
     * are made, no AVIF one without AVIF copies. responsiveImage()'s
     * src / srcset stay the `<img>` inside.
     *
     * @return list<array{type: string, srcset: string}>
     */
    public function pictureSources(): array
    {
        $variants = collect(ImagePreset::srcset())
            ->map(fn (string $name) => $this->variants[$name] ?? null)
            ->filter(fn ($variant) => isset($variant['path'], $variant['width']))
            ->sortBy('width');

        $sources = [];

        $avif = $variants->filter(fn (array $variant) => isset($variant['avif']['path']));
        if ($avif->isNotEmpty()) {
            $sources[] = [
                'type' => 'image/avif',
                'srcset' => $avif->map(fn (array $variant) => $this->publicUrl($variant['avif']['path']).' '.(int) $variant['width'].'w')->implode(', '),
            ];
        }

        $own = $variants->groupBy(fn (array $variant) => strtolower(pathinfo($variant['path'], PATHINFO_EXTENSION)));
        foreach ($own as $extension => $group) {
            $sources[] = [
                'type' => MediaFileService::imageMimeType((string) $extension),
                'srcset' => $group->map(fn (array $variant) => $this->publicUrl($variant['path']).' '.(int) $variant['width'].'w')->implode(', '),
            ];
        }

        return $sources;
    }

    /** One named variant's AVIF copy's URL, null without one. */
    public function variantAvifUrl(string $name): ?string
    {
        $path = $this->variants[$name]['avif']['path'] ?? null;

        return $path ? $this->publicUrl($path) : null;
    }

    /** The alt text in the current language - the site's model translates `alt`. */
    public function altText(): ?string
    {
        $alt = $this->getAttribute('alt');

        return is_string($alt) && $alt !== '' ? $alt : null;
    }

    /**
     * The focal point as CSS object-position ("30% 20%"): an image filling a
     * box of another shape keeps that spot in view. Null = centred.
     */
    public function objectPosition(): ?string
    {
        return $this->focal_x === null || $this->focal_y === null
            ? null
            : "{$this->focal_x}% {$this->focal_y}%";
    }

    protected function readableSize(): Attribute
    {
        return Attribute::get(fn (): string => static::formatBytes($this->size ?? 0));
    }

    public static function formatBytes(int $size): string
    {
        return match (true) {
            $size >= 1073741824 => round($size / 1073741824, 2).' GB',
            $size >= 1048576 => round($size / 1048576, 2).' MB',
            $size >= 1024 => round($size / 1024, 2).' KB',
            default => $size.' B',
        };
    }

    protected function isImage(): Attribute
    {
        return Attribute::get(fn (): bool => str_starts_with($this->mime_type ?? '', 'image/'));
    }

    protected function isPdf(): Attribute
    {
        return Attribute::get(fn (): bool => $this->mime_type === 'application/pdf');
    }

    protected function fullPath(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->url);
    }

    protected function fullThumbnailPath(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->thumbnail_url);
    }

    public function isCompleted(): bool
    {
        return $this->status === MediaStatus::Completed;
    }

    public function isProcessing(): bool
    {
        return $this->status === MediaStatus::Processing;
    }

    public function isFailed(): bool
    {
        return $this->status === MediaStatus::Failed;
    }

    /** See stuck(). */
    public function isStuck(): bool
    {
        if (! $this->is_image) {
            return false;
        }

        return $this->isFailed() || (
            in_array($this->status, [MediaStatus::Stored, MediaStatus::Hashed, MediaStatus::Processing], true)
            && $this->updated_at?->lt(now()->subMinutes(static::stuckAfterMinutes()))
        );
    }

    public function hasVariants(): bool
    {
        return ! empty($this->variants);
    }

    /**
     * The picture a shared link of a page shows: its 1200 x 630 copy
     * (`media.share`), queued the first time it's asked for - until it
     * exists, the image itself.
     */
    public function shareImageUrl(): ?string
    {
        if ($path = $this->variants['share']['path'] ?? null) {
            return $this->publicUrl($path);
        }

        if ($this->is_image) {
            $this->queueShareImage();
        }

        return $this->url;
    }

    /** (Re)makes the sharing copy - at most once an hour per image, however often it's asked for. */
    public function queueShareImage(bool $force = false): void
    {
        if (! $this->original_sha256 || ! ($force || Cache::add("share-image:{$this->id}", true, now()->addHour()))) {
            return;
        }

        // Asked for while a page renders: a failure must not break the page.
        try {
            GenerateMediaVariantsJob::dispatch($this, ['share' => ImagePreset::share()], 'jpg');
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The file as an inline response (PDF viewer, video) - or a 404 when it
     * isn't on its disk, reported so a lost upload doesn't go unnoticed.
     * Storage::response() alone throws UnableToRetrieveMetadata (a 500).
     */
    public function inlineResponse(): StreamedResponse
    {
        return $this->ensureOnDisk()->response($this->path, $this->original_name);
    }

    /** The file as an attachment (saved, not shown), under its original name. */
    public function downloadResponse(): StreamedResponse
    {
        return $this->ensureOnDisk()->download($this->path, $this->original_name);
    }

    private function ensureOnDisk(): FilesystemAdapter
    {
        /** @var FilesystemAdapter $storage */
        $storage = Storage::disk($this->disk ?? Media::disk());

        if (! $this->path || ! $storage->exists($this->path)) {
            report(MissingMediaFile::for($this));
            abort(404);
        }

        return $storage;
    }
}
