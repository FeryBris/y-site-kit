<?php

namespace YSiteKit\Privacy;

use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use YSiteKit\Audit\AuditLog;
use ZipArchive;

/**
 * "Download my data" (the data-export module), DataEraser's other half: a
 * ZIP of one JSON file per part - the account, the e-mails sent to it, its
 * sessions, visits and audit entries (the kit's part), and the site's own
 * (part(): bookings, registrations, comments...) - plus the files a part
 * lists (an avatar, uploaded documents) under files/. Kept on a private
 * disk for `export_hours`, downloaded through a signed temporary link by
 * the person or the admin who made it; audited (data-exported); pruned by
 * y-site-kit:prune.
 */
final class DataExporter
{
    /** Never in the export, whatever the model shows. */
    public const SECRET_ATTRIBUTES = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step'];

    /** @var array<string, array{export: Closure, files: ?Closure}> */
    private static array $parts = [];

    /**
     * The site's data: $export(ErasureScope) returns the rows (arrays) for
     * {key}.json - an empty array leaves the file out; $files(ErasureScope)
     * returns the person's files: [['disk' => .., 'path' => .., 'name' => ..?], ...].
     */
    public static function part(string $key, Closure $export, ?Closure $files = null): void
    {
        self::$parts[$key] = ['export' => $export, 'files' => $files];
    }

    public static function forgetParts(): void
    {
        self::$parts = [];
    }

    /**
     * Everything exported, by part (account, emails, sessions, visits,
     * audit, then the site's).
     *
     * @return array<string, array<mixed>>
     */
    public static function collect(?Model $user, ?string $email = null): array
    {
        $scope = ErasureScope::of($user, $email);

        $data = [
            'account' => $user ? self::account($user) : [],
            'emails' => self::emails($scope),
            'sessions' => self::rows($user, 'sessions', ['ip_address', 'user_agent', 'last_activity'], fn (array $row) => [
                ...$row, 'last_activity' => Carbon::createFromTimestamp((int) $row['last_activity'])->toIso8601String(),
            ]),
            'visits' => self::rows($user, 'page_views', ['created_at', 'url', 'ip', 'country', 'browser', 'platform', 'device_type']),
            'audit' => self::audit($user),
        ];

        foreach (self::$parts as $key => $part) {
            $data[$key] = array_values((array) ($part['export'])($scope));
        }

        return array_filter($data, fn (array $rows) => $rows !== []);
    }

    /**
     * Builds the ZIP; returns its token (the download's key). $by: the
     * admin making it for someone else (null: the person themselves).
     */
    public static function build(?Model $user, ?string $email = null, ?Model $by = null): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('The data export needs PHP\'s zip extension.');
        }

        $data = self::collect($user, $email);
        $scope = ErasureScope::of($user, $email);
        $token = Str::random(40);
        $local = tempnam(sys_get_temp_dir(), 'data-export');

        $zip = new ZipArchive;
        $zip->open($local, ZipArchive::OVERWRITE);
        foreach ($data as $key => $rows) {
            $zip->addFromString(Str::slug($key).'.json', (string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        }

        $files = 0;
        $used = [];
        foreach (self::$parts as $key => $part) {
            foreach ($part['files'] ? (array) ($part['files'])($scope) : [] as $file) {
                $disk = Storage::disk($file['disk'] ?? 'public');
                if (! isset($file['path']) || ! $disk->exists($file['path'])) {
                    continue;
                }

                $name = 'files/'.Str::slug($key).'/'.self::unique(basename((string) ($file['name'] ?? $file['path'])), $used[$key]);
                $zip->addFromString($name, (string) $disk->get($file['path']));
                $files++;
            }
        }
        $zip->close();

        $storage = self::disk();
        $storage->put(self::path($token), (string) file_get_contents($local));
        @unlink($local);
        $storage->put(self::path($token, 'json'), (string) json_encode([
            'user_id' => $user?->getKey(),
            'by' => $by?->getKey() ?? $user?->getKey(),
            'created_at' => now()->toIso8601String(),
            'name' => self::filename($user, $email),
        ]));

        if ($user) {
            AuditLog::record('data-exported', $user, AuditLog::nameOf($user), [
                // Old/new pairs, as every audit change: the log's page shows them.
                ...array_map(fn (array $rows) => ['new' => count($rows)], $data),
                'files' => ['new' => $files],
            ]);
        }

        return $token;
    }

    /** The signed link to the export, valid `export_hours`. */
    public static function url(string $token): string
    {
        return URL::temporarySignedRoute((string) config('y-site-kit.privacy.export_route', 'data-export.download'), self::expiresAt($token), ['token' => $token]);
    }

    public static function expiresAt(string $token): Carbon
    {
        $meta = self::meta($token);

        return Carbon::parse($meta['created_at'] ?? now())->addHours(self::hours());
    }

    /** @return array{user_id: mixed, by: mixed, created_at: string, name: string}|null */
    public static function meta(string $token): ?array
    {
        if (! preg_match('/^[A-Za-z0-9]{40}$/', $token) || ! self::disk()->exists(self::path($token, 'json'))) {
            return null;
        }

        $meta = json_decode((string) self::disk()->get(self::path($token, 'json')), true);

        return is_array($meta) ? $meta : null;
    }

    /** Whether $user may download it: the person, or the admin who made it - before it expires. */
    public static function mayDownload(string $token, ?Model $user): bool
    {
        $meta = self::meta($token);

        return $meta !== null && $user !== null && self::expiresAt($token)->isFuture()
            && in_array((string) $user->getKey(), [(string) $meta['user_id'], (string) $meta['by']], true);
    }

    /** Deletes the exports older than `export_hours`; returns how many. */
    public static function pruneOld(): int
    {
        $deleted = 0;
        $disk = self::disk();

        foreach ($disk->files(self::folder()) as $file) {
            if (str_ends_with($file, '.json') && Carbon::createFromTimestamp($disk->lastModified($file))->addHours(self::hours())->isPast()) {
                $disk->delete([$file, Str::replaceLast('.json', '.zip', $file)]);
                $deleted++;
            }
        }

        return $deleted;
    }

    public static function disk(): Filesystem
    {
        return Storage::disk((string) config('y-site-kit.privacy.export_disk', 'local'));
    }

    public static function path(string $token, string $extension = 'zip'): string
    {
        return self::folder().'/'.$token.'.'.$extension;
    }

    private static function folder(): string
    {
        return trim((string) config('y-site-kit.privacy.export_folder', 'data-exports'), '/');
    }

    private static function hours(): int
    {
        return max(1, (int) config('y-site-kit.privacy.export_hours', 24));
    }

    private static function filename(?Model $user, ?string $email): string
    {
        $who = Str::slug(str_replace(['@', '.'], '-', (string) ($user?->getAttribute('email') ?? $email ?? 'data')));

        return 'data-'.$who.'-'.now()->format('Y-m-d').'.zip';
    }

    /** @param  array<string, true>|null  $used */
    private static function unique(string $name, ?array &$used): string
    {
        $used ??= [];
        $candidate = $name;
        for ($i = 1; isset($used[$candidate]); $i++) {
            $candidate = pathinfo($name, PATHINFO_FILENAME)."-{$i}".(pathinfo($name, PATHINFO_EXTENSION) !== '' ? '.'.pathinfo($name, PATHINFO_EXTENSION) : '');
        }
        $used[$candidate] = true;

        return $candidate;
    }

    /** @return array<string, mixed> The account as its model shows it, secrets left out. */
    private static function account(Model $user): array
    {
        return array_diff_key($user->attributesToArray(), array_flip(self::SECRET_ATTRIBUTES));
    }

    private static function emails(ErasureScope $scope): array
    {
        if (! Schema::hasTable('email_logs') || ($scope->emails === [] && $scope->userId() === null)) {
            return [];
        }

        return DB::table('email_logs')
            ->where(fn ($query) => $query
                ->when($scope->emails, fn ($query) => $query->orWhereIn(DB::raw('LOWER(`to`)'), $scope->emails))
                ->when($scope->userId() !== null, fn ($query) => $query->orWhere(fn ($query) => $query
                    ->where('notifiable_type', $scope->user->getMorphClass())->where('notifiable_id', $scope->userId()))))
            ->orderBy('sent_at')
            ->get(['sent_at', 'to', 'subject'])
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /**
     * The entries about the person (their logins, changes to their account)
     * and what they did themselves - without the label of what they changed,
     * which may name someone else.
     */
    private static function audit(?Model $user): array
    {
        if (! $user || ! Schema::hasTable('audit_logs')) {
            return [];
        }

        $about = fn ($query) => $query->where('subject_type', class_basename($user))->where('subject_id', $user->getKey());

        return DB::table('audit_logs')
            ->where(fn ($query) => $query->where('user_id', $user->getKey())->orWhere($about))
            ->orderBy('created_at')->orderBy('id')
            ->get(['created_at', 'action', 'subject_type', 'subject_id', 'subject_label', 'ip'])
            ->map(fn ($row) => [
                'created_at' => $row->created_at,
                'action' => $row->action,
                'subject_type' => $row->subject_type,
                'subject_label' => $row->subject_type === class_basename($user) && (string) $row->subject_id === (string) $user->getKey() ? $row->subject_label : null,
                'ip' => $row->ip,
            ])
            ->all();
    }

    /** @param  list<string>  $columns */
    private static function rows(?Model $user, string $table, array $columns, ?Closure $map = null): array
    {
        if (! $user || ! Schema::hasTable($table) || ! Schema::hasColumn($table, 'user_id')) {
            return [];
        }

        $columns = array_values(array_filter($columns, fn (string $column) => Schema::hasColumn($table, $column)));

        return DB::table($table)->where('user_id', $user->getKey())->get($columns)
            ->map(fn ($row) => $map ? $map((array) $row) : (array) $row)
            ->all();
    }
}
