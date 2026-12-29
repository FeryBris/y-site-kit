<?php

namespace YSiteKit\UiTexts;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use YSiteKit\Audit\Auditable;

/**
 * A text on a page: context ("page.home", "ui.footer", "lang.messages"),
 * key, language, value; `type` text or html. The site's model extends it
 * (`ui_texts.models.text`, default App\Models\UiText) and adds its traits
 * (factory, filters).
 *
 * @property string $context
 * @property string $key
 * @property string|null $value
 * @property string|null $type
 * @property string $language
 */
class UiText extends Model
{
    use Auditable, FlushesUiCache, HasDefaultLanguage;

    protected $table = 'ui_texts';

    protected $fillable = [
        'context',
        'key',
        'value',
        'type',
        'language',
    ];

    /**
     * PHP-level mirror of the DB column defaults, so a fresh in-memory
     * instance already has these before the "saved" event runs. The
     * language is the site's default, set on create (HasDefaultLanguage).
     */
    protected $attributes = [
        'context' => 'default',
    ];

    public function auditLabel(): ?string
    {
        return "{$this->context} · {$this->key} ({$this->language})";
    }

    protected function casts(): array
    {
        return [
            'type' => 'string',
        ];
    }

    /** @return Attribute<string|null, string|null> */
    protected function value(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => $value !== null ? html_entity_decode($value) : null);
    }

    /** @return Attribute<string|null, string|null> */
    protected function oldValue(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => $value !== null ? html_entity_decode($value) : null);
    }
}
