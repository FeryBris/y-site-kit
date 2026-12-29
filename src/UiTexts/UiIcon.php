<?php

namespace YSiteKit\UiTexts;

use Illuminate\Database\Eloquent\Model;
use YSiteKit\Audit\Auditable;

/**
 * An admin's choice of icon for one place on a page (context + key), the
 * same in every language; no row = the code's icon. The site's model
 * extends it (`ui_texts.models.icon`, default App\Models\UiIcon).
 *
 * @property string $context
 * @property string $key
 * @property string $name
 * @property string $weight
 */
class UiIcon extends Model
{
    use Auditable, FlushesUiCache;

    protected $table = 'ui_icons';

    protected $fillable = [
        'context',
        'key',
        'name',
        'weight',
    ];

    /** Icons aren't per language: every language's pages. */
    public function uiCacheLanguage(): ?string
    {
        return null;
    }

    public function auditLabel(): ?string
    {
        return "{$this->context} · {$this->key} ({$this->name})";
    }
}
