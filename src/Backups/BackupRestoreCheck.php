<?php

namespace YSiteKit\Backups;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Restores the newest backup somewhere else and compares its row counts
 * with the live database's, table by table (backup:restore-check, monthly).
 * A SQLite backup goes into a temporary SQLite file; a MySQL dump into the
 * scratch MySQL connection (`backups.restore_connection`, else
 * `verify_connection`) - which must be empty and is never the live one
 * (ScratchDatabase); it's emptied again afterwards. The live database is
 * only counted.
 *
 * ok: every live table restored, counts close (rows added since the
 * backup are expected); not_configured: a MySQL dump and no scratch
 * connection set up (nothing tried - not a failure); warning: a table off by more than
 * `restore_tolerance` percent (and 10 rows); error: no backup, a failed
 * restore, a live table missing. The result is kept next to the backups.
 */
final class BackupRestoreCheck
{
    private const RESULT = '.restore-check.json';

    /** The status when a MySQL site has no scratch database set up (nothing was tried). */
    public const NOT_CONFIGURED = 'not_configured';

    /** A difference under this many rows is never a warning. */
    private const MIN_ROWS = 10;

    /**
     * @return array{status: string, backup: ?string, checkedAt: string, target: ?string, tables: int, missing: list<string>, differences: array<string, array{live: int, backup: int}>, detail: ?string}
     */
    public function run(?string $connection = null): array
    {
        $latest = DatabaseBackup::all()->first();
        $result = fn (string $status, ?string $detail, ?string $target = null, int $tables = 0, array $missing = [], array $differences = []) => [
            'status' => $status,
            'backup' => $latest['name'] ?? null,
            'checkedAt' => now()->toIso8601String(),
            'target' => $target,
            'tables' => $tables,
            'missing' => $missing,
            'differences' => $differences,
            'detail' => $detail,
        ];

        if ($latest === null) {
            return $this->store($result('error', 'no backup to restore'));
        }

        $path = (string) DatabaseBackup::path($latest['name']);
        $isSqlite = str_ends_with($latest['name'], '.sqlite.gz');
        $connection ??= config('y-site-kit.backups.restore_connection') ?: config('y-site-kit.backups.verify_connection');

        // No scratch database set up for a MySQL dump - not a failed restore: the
        // site hasn't been given one yet (neutral, with what to set).
        if (! $isSqlite && ! self::isConfigured($connection)) {
            return $this->store($result(self::NOT_CONFIGURED, 'no scratch database to restore into (backups.restore_connection)'));
        }

        try {
            [$target, $restored] = $isSqlite ? ['sqlite file', $this->sqliteCounts($path)] : [(string) $connection, $this->mysqlCounts($path, (string) $connection)];
        } catch (Throwable $e) {
            return $this->store($result('error', 'restore failed: '.$e->getMessage(), $isSqlite ? 'sqlite file' : (string) $connection));
        }

        $live = $this->liveCounts();
        $missing = array_values(array_diff(array_keys($live), array_keys($restored)));
        $differences = [];
        $warn = false;
        foreach ($live as $table => $rows) {
            if (! array_key_exists($table, $restored) || $restored[$table] === $rows) {
                continue;
            }
            $differences[$table] = ['live' => $rows, 'backup' => $restored[$table]];
            $off = abs($rows - $restored[$table]);
            $warn = $warn || ($off > self::MIN_ROWS && $off > max($rows, $restored[$table]) * self::tolerance() / 100);
        }

        $status = $missing !== [] ? 'error' : ($warn ? 'warning' : 'ok');
        $detail = $missing !== [] ? 'missing tables: '.implode(', ', array_slice($missing, 0, 5)) : ($warn ? 'row counts differ beyond '.self::tolerance().' %' : null);

        return $this->store($result($status, $detail, $target, count($restored), $missing, $differences));
    }

    /**
     * A scratch connection is set up: named, in config/database.php, with a
     * database name. Whether it answers is the restore's own check (a failure).
     */
    public static function isConfigured(?string $connection): bool
    {
        $db = $connection ? config("database.connections.{$connection}") : null;

        return is_array($db) && filled($db['database'] ?? null);
    }

    /** @return array<string, mixed>|null */
    public static function last(): ?array
    {
        $file = DatabaseBackup::directory().'/'.self::RESULT;
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : null;
    }

    private static function tolerance(): float
    {
        return max(0.0, (float) config('y-site-kit.backups.restore_tolerance', 10));
    }

    private function store(array $result): array
    {
        if (is_dir(DatabaseBackup::directory())) {
            file_put_contents(DatabaseBackup::directory().'/'.self::RESULT, json_encode($result));
        }

        return $result;
    }

    /** @return array<string, int> */
    private function liveCounts(): array
    {
        $live = DB::connection();
        $counts = [];
        foreach ($live->getSchemaBuilder()->getTables() as $table) {
            $name = (string) $table['name'];
            if (! str_starts_with($name, 'sqlite_')) {
                $counts[$name] = $live->table($name)->count();
            }
        }
        ksort($counts);

        return $counts;
    }

    /** @return array<string, int> the tables of the SQLite backup, restored into a temporary file */
    private function sqliteCounts(string $path): array
    {
        $copy = tempnam(sys_get_temp_dir(), 'ysk-restore-');
        try {
            $in = gzopen($path, 'rb');
            $out = fopen($copy, 'wb');
            ($in === false || $out === false) && throw new RuntimeException("can't open the backup");
            while (! gzeof($in)) {
                $chunk = gzread($in, 1 << 20);
                $chunk === false && throw new RuntimeException('the backup breaks off (unreadable)');
                fwrite($out, $chunk);
            }
            gzclose($in);
            fclose($out);

            $pdo = new PDO('sqlite:'.$copy, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $check = $pdo->query('PRAGMA integrity_check')->fetchColumn();
            $check === 'ok' || throw new RuntimeException("the integrity check says: {$check}");

            $counts = [];
            foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
                $counts[$table] = (int) $pdo->query('SELECT COUNT(*) FROM "'.str_replace('"', '""', $table).'"')->fetchColumn();
            }
            $pdo = null;

            return $counts;
        } finally {
            @unlink($copy);
        }
    }

    /** @return array<string, int> the dump's tables, restored into the scratch MySQL database, which is emptied again */
    private function mysqlCounts(string $path, string $connection): array
    {
        ScratchDatabase::config($connection);
        ScratchDatabase::tables($connection) === [] || throw new RuntimeException("the scratch database ({$connection}) isn't empty");

        ScratchDatabase::restore($path, $connection);
        $tables = ScratchDatabase::tables($connection);
        try {
            $counts = [];
            foreach ($tables as $table) {
                $counts[$table] = DB::connection($connection)->table($table)->count();
            }

            return $counts;
        } finally {
            ScratchDatabase::drop($connection, $tables);
        }
    }
}
