<?php

namespace YSiteKit\UiTexts;

use Illuminate\Database\Eloquent\Model;
use YSiteKit\Audit\Auditable;
use YSiteKit\Media\HasMedia;

/**
 * A downloadable file on a page (context + key + language), its media file
 * through the media module's model. The site's model extends it
 * (`ui_texts.models.file`, default App\Models\UiFile), with
 * `@extends \YSiteKit\UiTexts\UiFile<\App\Models\MediaFile>`.
 *
 * @property string $context
 * @property string $key
 * @property int|null $media_file_id
 * @property string $language
 *
 * @template TMedia of \YSiteKit\Media\MediaFile = \YSiteKit\Media\MediaFile
 */
class UiFile extends Model
{
    use Auditable, FlushesUiCache;

    /** @use HasMedia<TMedia> */
    use HasMedia;

    protected $table = 'ui_files';

    protected $fillable = [
        'context',
        'key',
        'media_file_id',
        'language',
    ];

    protected $attributes = [
        'context' => 'default',
        'language' => 'sk',
    ];
}
