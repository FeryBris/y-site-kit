<?php

namespace YSiteKit\Backups;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use PDO;
use Throwable;

/**
 * Proves the newest backup is usable, not only fresh (`backup:verify`, run
 * once a quarter): it reads to its end and holds every table the live
 * database has. A SQLite backup is opened and integrity-checked. With
 * `backups.verify_connection` - an empty scratch MySQL database - the dump
 * is really restored there (the `mysql` client), every table counted, and
 * the scratch database emptied again. The result is kept next to the
 * backups and reported in /health/status > backup.
 */
final class BackupVerifier
{
    private const RESULT = '.verified.json';

    /** @return array{status: string, backup: ?string, checkedAt: string, restored: bool, tables: int, detail: ?string} */
    public function verify(): array
    {
        $latest = DatabaseBackup::all()->first();
        $result = fn (string $status, ?string $detail, int $tables = 0, bool $restored = false) => [
            'status' => $status,
            'backup' => $latest['name'] ?? null,
            'checkedAt' => now()->toIso8601String(),
            'restored' => $restored,
            'tables' => $tables,
            'detail' => $detail,
        ];

        if ($latest === null) {
            return $this->store($result('error', 'no backup to verify'));
        }

        $path = DatabaseBackup::path($latest['name']);

        try {
            $tables = str_ends_with($latest['name'], '.sqlite.gz') ? $this->sqliteTables($path) : $this->dumpTables($path);
        } catch (Throwable $e) {
            return $this->store($result('error', $e->getMessage()));
        }

        $missing = array_values(array_diff($this->liveTables(), $tables));
        if ($missing !== []) {
            return $this->store($result('error', 'missing tables: '.implode(', ', array_slice($missing, 0, 5)), count($tables)));
        }

        $connection = config('y-site-kit.backups.verify_connection');
        if ($connection && str_ends_with($latest['name'], '.sql.gz')) {
            try {
                $this->restore($path, (string) $connection, $tables);
            } catch (Throwable $e) {
                return $this->store($result('error', 'restore failed: '.$e->getMessage(), count($tables)));
            }

            return $this->store($result('ok', null, count($tables), true));
        }

        return $this->store($result('ok', null, count($tables)));
    }

    /** @return array{status: string, backup: ?string, checkedAt: string, restored: bool, tables: int, detail: ?string}|null */
    public static function last(): ?array
    {
        $file = DatabaseBackup::directory().'/'.self::RESULT;
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : null;
    }

    public static function lastAt(): ?Carbon
    {
        $at = self::last()['checkedAt'] ?? null;

        return $at ? Carbon::parse($at) : null;
    }

    private function store(array $result): array
    {
        if (is_dir(DatabaseBackup::directory())) {
            file_put_contents(DatabaseBackup::directory().'/'.self::RESULT, json_encode($result));
        }

        return $result;
    }

    /** @return list<string> the tables a gzipped SQL dump creates - read to its end, or an exception */
    private function dumpTables(string $path): array
    {
        $gz = gzopen($path, 'rb');
        $gz === false && throw new \RuntimeException("can't open the backup");

        $tables = [];
        $last = '';
        try {
            while (! gzeof($gz)) {
                $line = gzgets($gz, 1 << 20);
                if ($line === false) {
                    throw new \RuntimeException('the backup breaks off (unreadable)');
                }
                if (preg_match('/^DROP TABLE IF EXISTS `((?:[^`]|``)+)`;$/', rtrim($line), $m)) {
                    $tables[] = str_replace('``', '`', $m[1]);
                }
                if (trim($line) !== '') {
                    $last = trim($line);
                }
            }
        } finally {
            gzclose($gz);
        }

        // DatabaseBackup ends every dump with this line - without it the file is cut short.
        $last === 'SET FOREIGN_KEY_CHECKS=1;' || throw new \RuntimeException('the backup is incomplete (no end)');

        return $tables;
    }

    /** @return list<string> the tables of a gzipped SQLite copy that passes its integrity check */
    private function sqliteTables(string $path): array
    {
        $copy = tempnam(sys_get_temp_dir(), 'ysk-verify-');
        try {
            $in = gzopen($path, 'rb');
            $out = fopen($copy, 'wb');
            ($in === false || $out === false) && throw new \RuntimeException("can't open the backup");
            while (! gzeof($in)) {
                $chunk = gzread($in, 1 << 20);
                $chunk === false && throw new \RuntimeException('the backup breaks off (unreadable)');
                fwrite($out, $chunk);
            }
            gzclose($in);
            fclose($out);

            $pdo = new PDO('sqlite:'.$copy, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $check = $pdo->query('PRAGMA integrity_check')->fetchColumn();
            $check === 'ok' || throw new \RuntimeException("the backup's integrity check says: {$check}");

            return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        } finally {
            @unlink($copy);
        }
    }

    /** @return list<string> */
    private function liveTables(): array
    {
        $schema = DB::connection()->getSchemaBuilder();

        return collect($schema->getTables())->pluck('name')->reject(fn ($name) => str_starts_with((string) $name, 'sqlite_'))->values()->all();
    }

    /** Restores the dump into the scratch database, counts every table, then empties it again. */
    private function restore(string $path, string $connection, array $tables): void
    {
        $db = config("database.connections.{$connection}");
        is_array($db) && ($db['driver'] ?? null) === 'mysql' || throw new \RuntimeException("{$connection} isn't a MySQL connection");
        $db['database'] === config('database.connections.'.config('database.default').'.database')
            && throw new \RuntimeException('the scratch database is the live one');

        $process = Process::timeout(1800)
            ->env(['MYSQL_PWD' => (string) ($db['password'] ?? '')])
            ->input(fopen('compress.zlib://'.$path, 'rb'))
            ->run(['mysql', '--host='.($db['host'] ?? '127.0.0.1'), '--port='.($db['port'] ?? 3306), '--user='.($db['username'] ?? ''), (string) $db['database']]);
        $process->successful() || throw new \RuntimeException(trim($process->errorOutput()) ?: 'mysql exited '.$process->exitCode());

        $scratch = DB::connection($connection);
        try {
            foreach ($tables as $table) {
                $scratch->table($table)->count();
            }
        } finally {
            $scratch->statement('SET FOREIGN_KEY_CHECKS=0');
            foreach ($tables as $table) {
                $scratch->statement('DROP TABLE IF EXISTS `'.str_replace('`', '``', $table).'`');
            }
            $scratch->statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }
}
