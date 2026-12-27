<?php

namespace YSiteKit\Languages;

use Illuminate\Database\Eloquent\Model;

/**
 * A site language (table `languages`): code, name, active, the default,
 * the order. The site's App\Models\Language extends it (its own columns,
 * relations, Auditable; it may extend flushCache()).
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property bool $is_active
 * @property bool $is_default
 * @property int $sort_order
 */
class Language extends Model
{
    protected $table = 'languages';

    protected $fillable = ['code', 'name', 'is_active', 'is_default', 'sort_order'];

    private static ?string $defaultCodeCache = null;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_default' => 'boolean', 'sort_order' => 'integer'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => static::flushCache());
        static::deleted(fn () => static::flushCache());
    }

    /** Forget what's kept per process (after the default changed, between tests). */
    public static function flushCache(): void
    {
        self::$defaultCodeCache = null;
        LocalizedPaths::flush();
    }

    public static function defaultCode(): string
    {
        return self::$defaultCodeCache ??= static::query()->where('is_default', true)->value('code') ?? (string) config('app.locale');
    }

    /** @return list<string> */
    public static function activeCodes(): array
    {
        return static::query()->where('is_active', true)->orderBy('sort_order')->pluck('code')->all();
    }

    /**
     * The locale Carbon and ICU know for a site language: a private-use code
     * (`cs-x-wow`) is its base language (`languages.carbon_aliases`).
     */
    public static function carbonLocale(?string $code = null): string
    {
        $code ??= app()->getLocale();

        return config('y-site-kit.languages.carbon_aliases')[$code] ?? $code;
    }
}
