<?php

namespace YSiteKit\Features;

use Illuminate\Database\Eloquent\Model;

/**
 * The superadmin's choice for one of the site's runtime-optional features
 * (the feature-switches module): a row only while it differs from the
 * site's config/features.php, which is the default.
 *
 * @property int $id
 * @property string $key
 * @property bool $enabled
 */
class FeatureSwitch extends Model
{
    protected $table = 'feature_switches';

    protected $fillable = ['key', 'enabled'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
