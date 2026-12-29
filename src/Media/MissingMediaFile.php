<?php

namespace YSiteKit\Media;

use RuntimeException;

/**
 * A media_files row whose file isn't on its disk any more - the visitor
 * gets a 404, but it's reported (error monitoring): on production it means
 * an upload was lost.
 */
class MissingMediaFile extends RuntimeException
{
    public static function for(MediaFile $mediaFile): self
    {
        return new self("Media file #{$mediaFile->id} is missing on disk '{$mediaFile->disk}': {$mediaFile->path}");
    }
}
