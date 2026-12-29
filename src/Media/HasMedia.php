<?php

namespace YSiteKit\Media;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** A record with media files: one picked (`media_file_id`) and those attached to it (`mediable`). */
trait HasMedia
{
    /** @return BelongsTo<MediaFile, $this> */
    public function mediaFile(): BelongsTo
    {
        return $this->belongsTo(Media::model());
    }

    /** @return MorphMany<MediaFile, $this> */
    public function media(): MorphMany
    {
        return $this->morphMany(Media::model(), 'mediable');
    }
}
