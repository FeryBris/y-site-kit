<?php

namespace YSiteKit\Tests\Fixtures;

use Illuminate\Support\Facades\DB;
use YSiteKit\Media\MediaFile;
use YSiteKit\Media\MediaUsage;
use YSiteKit\Media\UsesMedia;

class TestMediaUsage implements UsesMedia
{
    public static array $inText = [];

    public function references(): array
    {
        return [['media_owners', 'media_file_id']];
    }

    public function inText(): array
    {
        return self::$inText;
    }

    public function usages(MediaFile $media): array
    {
        return DB::table('media_owners')->where('media_file_id', $media->id)->pluck('name')
            ->map(fn (string $name) => MediaUsage::label('Článok', $name))->all();
    }
}
