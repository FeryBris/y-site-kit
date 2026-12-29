<?php

namespace YSiteKit\UiTexts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use YSiteKit\Languages\Languages;
use YSiteKit\Modules;
use YSiteKit\UiTexts\Console\FindUnusedUiTexts;
use YSiteKit\UiTexts\Console\GenerateUiTextTypes;
use YSiteKit\UiTexts\Console\SeedUiFiles;
use YSiteKit\UiTexts\Console\SeedUiImages;
use YSiteKit\UiTexts\Console\SyncUiTexts;

/**
 * The ui-texts module's settings in one place (config y-site-kit.ui_texts):
 * the site's models, its languages, where the seeded texts come from.
 */
final class UiTexts
{
    /** @return list<class-string> the module's commands */
    public static function commands(): array
    {
        return [SyncUiTexts::class, FindUnusedUiTexts::class, GenerateUiTextTypes::class, SeedUiImages::class, SeedUiFiles::class];
    }

    /** @return class-string<UiText> */
    public static function textModel(): string
    {
        return self::model('text', 'App\\Models\\UiText', UiText::class);
    }

    /** @return class-string<UiImage> */
    public static function imageModel(): string
    {
        return self::model('image', 'App\\Models\\UiImage', UiImage::class);
    }

    /** @return class-string<UiFile> */
    public static function fileModel(): string
    {
        return self::model('file', 'App\\Models\\UiFile', UiFile::class);
    }

    /** @return class-string<UiIcon> */
    public static function iconModel(): string
    {
        return self::model('icon', 'App\\Models\\UiIcon', UiIcon::class);
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $kit
     * @return class-string<T>
     */
    private static function model(string $kind, string $app, string $kit): string
    {
        $model = config("y-site-kit.ui_texts.models.{$kind}");

        if (is_string($model) && $model !== '') {
            return $model;
        }

        return class_exists($app) ? $app : $kit;
    }

    /** The language other languages fall back to. */
    public static function defaultLanguage(): string
    {
        $locales = self::locales();

        if ($locales !== null) {
            return (string) $locales::default();
        }

        return Modules::enabled(Modules::LANGUAGES) ? Languages::model()::defaultCode() : (string) config('app.locale');
    }

    /** @return list<string> the languages pages are shown in */
    public static function activeLanguages(): array
    {
        $locales = self::locales();

        if ($locales !== null) {
            return array_values((array) $locales::active());
        }

        return Modules::enabled(Modules::LANGUAGES) ? Languages::model()::activeCodes() : [(string) config('app.locale')];
    }

    /** The site's class with static default() / active() (App\Support\Locales), when it has one. */
    private static function locales(): ?string
    {
        $class = config('y-site-kit.ui_texts.locales') ?: 'App\\Support\\Locales';

        return is_string($class) && class_exists($class) ? $class : null;
    }

    /** Where the texts a fresh install has come from (ui-texts:sync, :unused, :generate-types). */
    public static function source(): UiTextSource
    {
        $class = config('y-site-kit.ui_texts.source') ?: FreshUiTexts::class;

        return app($class);
    }

    /** An admin route's address for the edit-mode data, null while the site has no such route. */
    public static function route(string $name): ?string
    {
        $route = config("y-site-kit.ui_texts.routes.{$name}");

        return is_string($route) && Route::has($route) ? route($route) : null;
    }

    /** A picked media file as the edit-mode dialog gets it: the site's resource, else its attributes. */
    public static function mediaPayload(?Model $file): mixed
    {
        if ($file === null) {
            return null;
        }

        $resource = config('y-site-kit.ui_texts.media_resource') ?: 'App\\Http\\Resources\\MediaFileResource';

        return is_string($resource) && class_exists($resource) ? $resource::make($file) : $file->toArray();
    }

    /**
     * An admin's icon choice as a page gets it: the site's icon registry
     * (App\Support\IconRegistry::payload(), its SVG), else the name and weight.
     *
     * @param  array{name: string, weight: string}  $icon
     */
    public static function iconPayload(array $icon): ?array
    {
        $registry = config('y-site-kit.ui_texts.icon_registry') ?: 'App\\Support\\IconRegistry';

        return is_string($registry) && class_exists($registry) ? $registry::payload($icon) : $icon;
    }

    /** Whether lang.{group} rows override the lang files (DbTranslationLoader). */
    public static function overridesTranslations(): bool
    {
        return Modules::enabled(Modules::UI_TEXTS) && (bool) config('y-site-kit.ui_texts.translation_overrides', true);
    }
}
