<?php

namespace YSiteKit\Audit;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use YSiteKit\Errors\RequestContext;
use YSiteKit\Impersonation\Impersonation;
use YSiteKit\Modules;

/**
 * One create / update / delete of an Auditable model, or another admin
 * action (a login as someone else, a login) - Záznam zmien, the audit
 * module. Never edited; old entries go with y-site-kit:prune (prunable()).
 */
class AuditLog extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $table = 'audit_logs';

    protected $fillable = [
        'user_id',
        'user_name',
        'action',
        'subject_type',
        'subject_id',
        'subject_label',
        'changes',
        'ip',
        'request_id',
    ];

    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'));
    }

    /**
     * An entry by the signed-in user - nothing without one (seeders,
     * commands, queue jobs, visitors) or without the module. Signed in as
     * someone else: the superadmin did it, "X (ako Y)".
     */
    public static function record(string $action, Model $subject, ?string $label = null, ?array $changes = null): ?self
    {
        $user = auth()->user();

        if (! $user instanceof Model || ! Modules::enabled(Modules::AUDIT)) {
            return null;
        }

        $actor = Impersonation::impersonator();
        $by = $actor ?? $user;
        // An account deleting itself (soft-deleted too): it won't come back
        // to point to - the name stays.
        $isGone = $action === 'deleted' && $subject->is($by);

        return static::query()->create([
            'user_id' => $isGone ? null : $by->getKey(),
            'user_name' => $actor ? self::nameOf($actor).' ('.__('y-site-kit::audit.as').' '.self::nameOf($user).')' : self::nameOf($user),
            'action' => $action,
            'subject_type' => class_basename($subject),
            'subject_id' => $subject->getKey(),
            'subject_label' => $label,
            'changes' => $changes,
            'ip' => request()?->ip(),
            'request_id' => RequestContext::id(),
        ]);
    }

    /** A login - the account itself is the subject. */
    public static function recordLogin(Model $user): ?self
    {
        if (! Modules::enabled(Modules::AUDIT)) {
            return null;
        }

        return static::query()->create([
            'user_id' => $user->getKey(),
            'user_name' => self::nameOf($user),
            'action' => 'login',
            'subject_type' => class_basename($user),
            'subject_id' => $user->getKey(),
            'subject_label' => self::nameOf($user),
            'ip' => request()?->ip(),
            'request_id' => RequestContext::id(),
        ]);
    }

    /** What's old (y-site-kit:prune): entries older than `audit_log.retention_months`. */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subMonths((int) config('y-site-kit.audit_log.retention_months', 12)));
    }

    /** Deletes what prunable() selects; returns how many. */
    public static function pruneOld(): int
    {
        return (new static)->pruneAll();
    }

    /** What the log calls a user: full name, name or e-mail. */
    public static function nameOf(Model $user): string
    {
        foreach (['full_name', 'name', 'email'] as $attribute) {
            try {
                $value = $user->getAttribute($attribute);
            } catch (\Throwable) {
                continue;
            }

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return '#'.$user->getKey();
    }
}
