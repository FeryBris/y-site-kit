<?php

namespace YSiteKit\Media;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A record with media files: one picked (`media_file_id`) and those attached
 * to it (`mediable`). Generic over the site's model (`media.model`), so static
 * analysis sees it: `@use HasMedia<\App\Models\MediaFile>`.
 *
 * @template TMedia of MediaFile
 */
trait HasMedia
{
    /** @return BelongsTo<TMedia, $this> */
    public function mediaFile(): BelongsTo
    {
        return $this->belongsTo(Media::model());
    }

    /** @return MorphMany<TMedia, $this> */
    public function media(): MorphMany
    {
        return $this->morphMany(Media::model(), 'mediable');
    }
}
