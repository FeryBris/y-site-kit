<?php

namespace YSiteKit\Media;

/**
 * Records that use media files (MediaUsage: the delete confirmation and the
 * library's "Nepoužité") - listed in `media.usage`, in the order the
 * confirmation lists them.
 */
interface UsesMedia
{
    /**
     * Every [table, column] pointing at a media file - keep in sync with usages().
     *
     * @return list<array{0: string, 1: string}>
     */
    public function references(): array;

    /**
     * The media files used inside texts (photos in content blocks).
     *
     * @return list<int>
     */
    public function inText(): array;

    /**
     * Where this file is used, each made with MediaUsage::label().
     *
     * @return list<string>
     */
    public function usages(MediaFile $media): array;
}
