<?php

namespace YSiteKit\Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Records who created, changed or deleted the model in Záznam zmien
 * (AuditLog, the audit module) - only changes a signed-in user made, so
 * seeders, commands, queue jobs and visitors don't fill it.
 *
 * Updates keep the old and new value of each changed column. Hidden,
 * encrypted and hashed columns (passwords, tokens, API secrets) are only
 * marked as changed, never stored; long values are shortened. A model can
 * leave out more columns in $auditExclude and name itself via auditLabel().
 */
trait Auditable
{
    /** Columns never worth recording. */
    private static array $auditIgnored = [
        'created_at', 'updated_at', 'deleted_at', 'remember_token',
        'sort_order', 'order', 'position', 'position_index', 'views_count', 'likes_count',
    ];

    public static function bootAuditable(): void
    {
        static::created(fn (Model $model) => $model->writeAuditLog('created'));
        static::updated(fn (Model $model) => $model->writeAuditLog('updated'));
        static::deleted(fn (Model $model) => $model->writeAuditLog('deleted'));
    }

    /** What the record is called in the log - override when the default guesses badly. */
    public function auditLabel(): ?string
    {
        foreach (['title', 'full_name', 'name', 'display_name', 'subject', 'filename', 'key', 'pattern', 'version', 'email', 'ticket_code'] as $attribute) {
            try {
                $value = $this->getAttribute($attribute);
            } catch (\Throwable) {
                continue;
            }

            if (is_string($value) && $value !== '') {
                return Str::limit($value, 120);
            }
        }

        return null;
    }

    protected function writeAuditLog(string $action): void
    {
        $changes = $action === 'updated' ? $this->auditChanges() : null;

        if ($action === 'updated' && ! $changes) {
            return;
        }

        // Záznam zmien's "restore an older version" (AuditRestorer).
        if ($action === 'updated' && AuditRestorer::isRestoring()) {
            $action = 'reverted';
        }

        AuditLog::record($action, $this, $this->auditLabel(), $changes);
    }

    /** @return array<string, array{old: mixed, new: mixed, redacted?: bool}> */
    protected function auditChanges(): array
    {
        $excluded = [...self::$auditIgnored, ...($this->auditExclude ?? [])];
        $changes = [];

        foreach (array_keys($this->getChanges()) as $key) {
            if (in_array($key, $excluded, true)) {
                continue;
            }

            $cast = $this->getCasts()[$key] ?? '';
            $isSecret = in_array($key, $this->getHidden(), true)
                || (is_string($cast) && (str_starts_with($cast, 'encrypted') || $cast === 'hashed'));

            $changes[$key] = $isSecret
                ? ['old' => null, 'new' => null, 'redacted' => true]
                : [
                    'old' => $this->auditValue($this->getRawOriginal($key)),
                    'new' => $this->auditValue($this->getAttributes()[$key] ?? null),
                ];
        }

        return $changes;
    }

    protected function auditValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return Str::limit($value, 500);
        }

        return is_scalar($value) || $value === null ? $value : Str::limit(json_encode($value), 500);
    }
}
