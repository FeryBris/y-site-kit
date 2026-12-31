<?php

namespace YSiteKit\Audit;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Restoring an older version from Záznam zmien: a change's old values put
 * back on the record, saved as a new change (the entry's action is
 * `reverted`, with the old and new values as any update). Only for the
 * models and columns the site allows (`audit_log.restorable`: model class
 * => columns), never a hidden / encrypted / hashed column (not stored) or a
 * value the log shortened. Checked first by the model's
 * auditRestoreRules() (validation rules per column) and the site's
 * validating() callbacks (throw a ValidationException to refuse).
 */
final class AuditRestorer
{
    private static bool $restoring = false;

    /** @var list<Closure(Model, array<string, mixed>, AuditLog): void> */
    private static array $validators = [];

    /** A check before every restore: fn (Model $model, array $values, AuditLog $entry) - throw to refuse. */
    public static function validating(Closure $callback): void
    {
        self::$validators[] = $callback;
    }

    public static function flush(): void
    {
        self::$validators = [];
    }

    /** Whether a save in progress is a restore (Auditable records `reverted`). */
    public static function isRestoring(): bool
    {
        return self::$restoring;
    }

    /** The class of an allowed model the entry is about, null when not restorable. */
    public static function modelFor(AuditLog $entry): ?string
    {
        foreach (array_keys((array) config('y-site-kit.audit_log.restorable', [])) as $class) {
            if (class_basename($class) === $entry->subject_type) {
                return $class;
            }
        }

        return null;
    }

    /**
     * The columns of the entry that can be put back: allowed, changed in it,
     * not redacted, not shortened.
     *
     * @return list<string>
     */
    public static function restorableAttributes(AuditLog $entry): array
    {
        $class = self::modelFor($entry);

        if (! $class || ! in_array($entry->action, ['updated', 'reverted'], true) || ! is_array($entry->changes)) {
            return [];
        }

        $allowed = (array) config("y-site-kit.audit_log.restorable.{$class}", []);

        return array_values(array_filter(array_keys($entry->changes), fn (string $column) => in_array($column, $allowed, true)
            && is_array($entry->changes[$column])
            && ! ($entry->changes[$column]['redacted'] ?? false)
            && ! self::isShortened($entry->changes[$column]['old'] ?? null)));
    }

    /** For Záznam zmien's button: whether the entry has anything to put back. */
    public static function canRestore(AuditLog $entry): bool
    {
        return self::restorableAttributes($entry) !== [];
    }

    /**
     * What a restore would do, per column: the old value, the value now,
     * and whether it changed again after this entry.
     *
     * @return array<string, array{restore: mixed, current: mixed, changed_since: bool}>
     */
    public static function preview(AuditLog $entry): array
    {
        $model = self::subject($entry);
        $preview = [];

        foreach (self::restorableAttributes($entry) as $column) {
            $current = $model->getAttributes()[$column] ?? null;
            $preview[$column] = [
                'restore' => $entry->changes[$column]['old'],
                'current' => $current,
                'changed_since' => ! self::same($current, $entry->changes[$column]['new'] ?? null),
            ];
        }

        return $preview;
    }

    /**
     * Puts the entry's old values back (all restorable columns, or $only);
     * returns the saved model. A ValidationException when there's nothing
     * to restore or a check refuses.
     *
     * @param  list<string>|null  $only
     */
    public static function restore(AuditLog $entry, ?array $only = null): Model
    {
        $columns = self::restorableAttributes($entry);
        if ($only !== null) {
            $columns = array_values(array_intersect($columns, $only));
        }

        if ($columns === []) {
            throw ValidationException::withMessages(['entry' => self::text('not_restorable')]);
        }

        $model = self::subject($entry);
        $values = [];
        foreach ($columns as $column) {
            if (! self::same($model->getAttributes()[$column] ?? null, $entry->changes[$column]['old'])) {
                $values[$column] = $entry->changes[$column]['old'];
            }
        }

        if ($values === []) {
            throw ValidationException::withMessages(['entry' => self::text('nothing_to_restore')]);
        }

        if (method_exists($model, 'auditRestoreRules')) {
            Validator::make($values, array_intersect_key((array) $model->auditRestoreRules(), $values))->validate();
        }
        foreach (self::$validators as $validator) {
            $validator($model, $values, $entry);
        }

        // The stored values are the raw columns: back as they were, past the casts.
        $model->setRawAttributes(array_merge($model->getAttributes(), $values));

        self::$restoring = true;
        try {
            DB::transaction(fn () => $model->save());
        } finally {
            self::$restoring = false;
        }

        return $model;
    }

    /** The record the entry is about - trashed ones too; a ValidationException when it's gone. */
    private static function subject(AuditLog $entry): Model
    {
        $class = self::modelFor($entry);
        $query = $class ? $class::query() : null;

        if ($query && in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            $query->withTrashed();
        }

        $model = $query?->find($entry->subject_id);

        if (! $model) {
            throw ValidationException::withMessages(['entry' => self::text('subject_missing')]);
        }

        return $model;
    }

    /** A value Auditable shortened (Str::limit to 500, "...") can't be put back. */
    private static function isShortened(mixed $value): bool
    {
        return is_string($value) && str_ends_with($value, '...') && mb_strwidth(substr($value, 0, -3), 'UTF-8') >= 450;
    }

    /** The same stored value - 1 and true, '5' and 5 too (the database's raw values against the log's). */
    private static function same(mixed $a, mixed $b): bool
    {
        $plain = fn (mixed $value) => is_bool($value) ? (string) (int) $value : $value;
        [$a, $b] = [$plain($a), $plain($b)];

        return $a === $b || (is_scalar($a) && is_scalar($b) && (string) $a === (string) $b);
    }

    private static function text(string $key): string
    {
        return __("y-site-kit::audit.restore.{$key}");
    }
}
