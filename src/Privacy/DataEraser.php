<?php

namespace YSiteKit\Privacy;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

/**
 * Erases a person's personal data - their account and/or everything recorded
 * under their e-mail address - and records that it happened (DataErasure).
 *
 * The kit's part: the e-mails sent to them (email_logs), password links,
 * audit entries about them (and the name on what they did as an admin),
 * their visits and errors (unlinked), sessions and the account itself. The
 * site adds its own data with part(): delete it, or anonymize rows it has to
 * keep. Each part's count shows in the admin's confirmation and is stored in
 * the record's summary.
 */
final class DataEraser
{
    /** @var array<string, array{count: ?Closure, erase: Closure, after: ?Closure}> */
    private static array $parts = [];

    private static ?Closure $locale = null;

    private static ?Closure $notifiables = null;

    /**
     * The site's data. $count(ErasureScope): int for the preview and summary
     * (null: not counted, e.g. the account's own rows), $erase(ErasureScope)
     * runs in the transaction before the account goes, $after(ErasureScope)
     * after it (files, outside the transaction).
     */
    public static function part(string $key, ?Closure $count, Closure $erase, ?Closure $after = null): void
    {
        self::$parts[$key] = ['count' => $count, 'erase' => $erase, 'after' => $after];
    }

    /** The language of the confirmation e-mail when the account has none. */
    public static function localeUsing(?Closure $locale): void
    {
        self::$locale = $locale;
    }

    /**
     * Other records of the person that e-mails go to (bookings, registrations...):
     * $notifiables(ErasureScope) returns [morph class => list of ids]; the e-mails
     * sent to them count and go with the person's.
     */
    public static function notifiablesUsing(?Closure $notifiables): void
    {
        self::$notifiables = $notifiables;
    }

    public static function forgetParts(): void
    {
        self::$parts = [];
        self::$locale = null;
        self::$notifiables = null;
    }

    /** What name anonymized rows show. */
    public static function anonymousName(): string
    {
        return __('y-site-kit::privacy.anonymous');
    }

    /** @return array<string, int> */
    public static function preview(?Model $user, ?string $email = null): array
    {
        $scope = ErasureScope::of($user, $email);

        return [
            'account' => $user ? 1 : 0,
            'emailLogs' => self::emailLogs($scope)?->count() ?? 0,
            ...array_map(fn (array $part) => (int) ($part['count'])($scope), array_filter(self::$parts, fn (array $part) => $part['count'] !== null)),
        ];
    }

    /**
     * Erases and records it; $notifyEmail gets a confirmation (the site's
     * `privacy.notification`), sent before the address is gone.
     *
     * @return array<string, int> what was erased (see preview())
     */
    public static function erase(?Model $user, ?string $email, string $reason, ?Model $by = null, ?string $notifyEmail = null): array
    {
        $summary = self::preview($user, $email);
        $scope = ErasureScope::of($user, $email);
        $locale = $user?->getAttribute('locale') ?: (self::$locale ? (self::$locale)($scope) : null) ?: app()->getLocale();
        $requestedAt = $user?->getAttribute('deletion_requested_at');

        DB::transaction(function () use ($scope, $user) {
            self::emailLogs($scope)?->delete();
            foreach (['password_reset_tokens', 'password_invitation_tokens'] as $table) {
                if ($scope->emails && Schema::hasTable($table)) {
                    DB::table($table)->whereIn(DB::raw('LOWER(email)'), $scope->emails)->delete();
                }
            }
            self::cleanAuditLog($user);

            foreach (self::$parts as $part) {
                ($part['erase'])($scope);
            }

            if ($user) {
                self::deleteAccount($user);
            }
        });

        foreach (self::$parts as $part) {
            if ($part['after']) {
                ($part['after'])($scope);
            }
        }

        DataErasure::create([
            'reason' => $reason,
            'requested_at' => $requestedAt,
            'erased_by' => $by?->getKey(),
            'summary' => $summary,
        ]);

        $notification = config('y-site-kit.privacy.notification');
        if ($notifyEmail && $notification) {
            Notification::route('mail', $notifyEmail)->notifyNow((new $notification)->locale($locale));
            // Sending it logged the address again - not kept either.
            self::emailLogs(new ErasureScope(null, [mb_strtolower(trim($notifyEmail))]))?->delete();
        }

        return $summary;
    }

    private static function emailLogs(ErasureScope $scope): ?Builder
    {
        if (! Schema::hasTable('email_logs')) {
            return null;
        }

        $userId = $scope->userId();
        $notifiables = array_filter(self::$notifiables && ($scope->user || $scope->emails) ? (self::$notifiables)($scope) : []);
        if ($userId !== null) {
            $notifiables[$scope->user->getMorphClass()] = [$userId];
        }

        return DB::table('email_logs')->where(function (Builder $query) use ($scope, $notifiables) {
            $query->when($scope->emails, fn (Builder $query) => $query->orWhereIn(DB::raw('LOWER(`to`)'), $scope->emails));
            foreach ($notifiables as $type => $ids) {
                $query->orWhere(fn (Builder $query) => $query->where('notifiable_type', $type)->whereIn('notifiable_id', $ids));
            }
            $query->when($notifiables === [] && ! $scope->emails, fn (Builder $query) => $query->whereRaw('1 = 0'));
        });
    }

    /** Entries about the person go (their old values keep the data); what they did as an admin stays, without who. */
    private static function cleanAuditLog(?Model $user): void
    {
        if (! $user || ! Schema::hasTable('audit_logs')) {
            return;
        }

        DB::table('audit_logs')->where('subject_type', class_basename($user))->where('subject_id', $user->getKey())->delete();
        DB::table('audit_logs')->where('user_id', $user->getKey())->update(['user_id' => null, 'user_name' => self::anonymousName(), 'ip' => null]);
    }

    private static function deleteAccount(Model $user): void
    {
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->getKey())->delete();
        }
        foreach (['page_views', 'error_logs'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'user_id')) {
                DB::table($table)->where('user_id', $user->getKey())->update(['user_id' => null]);
            }
        }

        DB::table($user->getTable())->where($user->getKeyName(), $user->getKey())->delete();
    }
}
