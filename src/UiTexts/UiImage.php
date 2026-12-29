<?php

namespace YSiteKit\UiTexts;

use Illuminate\Database\Eloquent\Model;
use YSiteKit\Audit\Auditable;
use YSiteKit\Media\HasMedia;

/**
 * An image slot on a page (context + key + language), its picked media file
 * through the media module's model (`media.model`). The site's model extends
 * it (`ui_texts.models.image`, default App\Models\UiImage), with
 * `@extends \YSiteKit\UiTexts\UiImage<\App\Models\MediaFile>`.
 *
 * @property string $context
 * @property string $key
 * @property int|null $media_file_id
 * @property int|null $recommended_width
 * @property int|null $recommended_height
 * @property int|null $default_recommended_width
 * @property string $language
 *
 * @template TMedia of \YSiteKit\Media\MediaFile = \YSiteKit\Media\MediaFile
 */
class UiImage extends Model
{
    use Auditable, FlushesUiCache;

    /** @use HasMedia<TMedia> */
    use HasMedia;

    protected $table = 'ui_images';

    protected $fillable = [
        'context',
        'key',
        'media_file_id',
        'recommended_width',
        'recommended_height',
        'default_recommended_width',
        'language',
    ];

    protected $attributes = [
        'context' => 'default',
        'language' => 'sk',
    ];

    public function auditLabel(): ?string
    {
        return implode(' · ', array_filter([$this->context, $this->key])) ?: null;
    }

    /** Set in the admin, or else from where the image shows in the code. */
    public function effectiveRecommendedWidth(): ?int
    {
        return $this->recommended_width ?? $this->default_recommended_width;
    }

    /** Its picked image is smaller than recommended - it may look blurry. Needs mediaFile loaded. */
    public function isTooSmall(): bool
    {
        $file = $this->mediaFile;
        $width = $this->effectiveRecommendedWidth();
        $height = $this->recommended_height;

        return $file !== null && (
            ($width && $file->width && $file->width < $width)
            || ($height && $file->height && $file->height < $height)
        );
    }
}
