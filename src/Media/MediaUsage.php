<?php

namespace YSiteKit\Media;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Where a media file is used on the site - listed in the delete
 * confirmation, because deleting it leaves those places without it, and
 * the library's "Nepoužité". The site's UsesMedia hooks (`media.usage`:
 * articles, UI images, galleries, users...) plus the record it's attached
 * to directly (`mediable`).
 */
class MediaUsage
{
    /** Limits a media query to files nothing uses (MediaFile::unused()). */
    public static function whereUnused(Builder $query): void
    {
        $table = $query->getModel()->getTable();
        $hooks = self::hooks();

        $query->whereNull("{$table}.mediable_id");

        foreach (collect($hooks)->flatMap(fn (UsesMedia $hook) => $hook->references()) as [$refTable, $column]) {
            $query->whereNotExists(fn ($sub) => $sub->selectRaw('1')
                ->from($refTable)
                ->whereColumn("{$refTable}.{$column}", "{$table}.id"));
        }

        $query->whereNotIn("{$table}.id", collect($hooks)->flatMap(fn (UsesMedia $hook) => $hook->inText())->unique()->values());
    }

    /** @return list<string> e.g. "Článok: Ako začať" */
    public function for(MediaFile $media): array
    {
        $usages = collect(self::hooks())->flatMap(fn (UsesMedia $hook) => $hook->usages($media))->all();

        if ($media->mediable_id && ($primary = $media->getAttribute('associated_model_label'))) {
            $usages[] = $primary;
        }

        return array_values(array_unique($usages));
    }

    /** "Type: title", with "(v koši)" for a trashed $model. */
    public static function label(string $type, ?string $title, ?Model $model = null): string
    {
        $label = $type.': '.($title ?: Media::text('media.usage.untitled', 'untitled'));

        return $model && method_exists($model, 'trashed') && $model->trashed()
            ? Media::text('media.usage.trashed', 'trashed', ['label' => $label])
            : $label;
    }

    /** @return list<UsesMedia> */
    private static function hooks(): array
    {
        return array_map(fn (string $class) => app($class), (array) config('y-site-kit.media.usage', []));
    }
}
