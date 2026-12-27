<?php

namespace YSiteKit\Backups;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Database backups (the backups module): a gzipped SQL dump of every table
 * (MySQL / MariaDB) - a SQLite database (tests, local) is copied instead -
 * into backups.path, outside the public folder, the newest backups.keep
 * kept. They hold personal data: an erased person is gone from them once
 * the oldest backup rotates out. `php artisan backup:database` makes one;
 * each site schedules it nightly.
 */
final class DatabaseBackup
{
    /** Rows per INSERT. */
    private const BATCH = 200;

    public const PATTERN = '/^db-\d{4}-\d{2}-\d{2}-\d{6}\.(sql|sqlite)\.gz$/';

    public static function directory(): string
    {
        return (string) config('y-site-kit.backups.path', storage_path('app/backups'));
    }

    /** Makes a backup and drops the oldest ones; the new file's path. */
    public function run(): string
    {
        if (! is_dir(self::directory()) && ! mkdir(self::directory(), 0750, true) && ! is_dir(self::directory())) {
            throw new RuntimeException(__('y-site-kit::backups.no_folder', ['path' => self::directory()]));
        }

        $driver = DB::connection()->getDriverName();
        $name = 'db-'.now()->format('Y-m-d-His').($driver === 'sqlite' ? '.sqlite.gz' : '.sql.gz');
        $path = self::directory().'/'.$name;
        $partial = $path.'.part';

        try {
            $driver === 'sqlite' ? $this->copySqlite($partial) : $this->dumpMysql($partial);
            rename($partial, $path);
        } finally {
            @unlink($partial);
        }

        $this->prune();

        return $path;
    }

    /** @return Collection<int, array{name: string, size: int, createdAt: Carbon}> newest first */
    public static function all(): Collection
    {
        return collect(is_dir(self::directory()) ? scandir(self::directory()) : [])
            ->filter(fn (string $name) => preg_match(self::PATTERN, $name))
            ->map(fn (string $name) => [
                'name' => $name,
                'size' => (int) filesize(self::directory().'/'.$name),
                'createdAt' => Carbon::createFromTimestamp((int) filemtime(self::directory().'/'.$name), config('app.timezone')),
            ])
            ->sortByDesc('createdAt')
            ->values();
    }

    public static function latest(): ?Carbon
    {
        return self::all()->first()['createdAt'] ?? null;
    }

    /** A backup newer than backups.max_age_hours - else the health status and the site check warn. */
    public static function isFresh(): bool
    {
        return self::latest()?->gt(now()->subHours((int) config('y-site-kit.backups.max_age_hours', 48))) ?? false;
    }

    /** No backup in the last 20 hours - for a site whose cron call runs it when due. */
    public static function isDue(): bool
    {
        return self::latest()?->lt(now()->subHours(20)) ?? true;
    }

    /** A listed backup's path - never anything else. */
    public static function path(string $name): ?string
    {
        return preg_match(self::PATTERN, $name) && is_file(self::directory().'/'.$name)
            ? self::directory().'/'.$name
            : null;
    }

    private function prune(): void
    {
        self::all()->slice(max(1, (int) config('y-site-kit.backups.keep', 14)))
            ->each(fn (array $backup) => @unlink(self::directory().'/'.$backup['name']));
    }

    private function copySqlite(string $target): void
    {
        $source = DB::connection()->getDatabaseName();
        $gz = gzopen($target, 'wb6');
        $gz === false && throw new RuntimeException(__('y-site-kit::backups.not_writable', ['path' => $target]));

        if ($source === ':memory:' || ! is_file($source)) {
            gzwrite($gz, '');
        } else {
            $in = fopen($source, 'rb');
            while (! feof($in)) {
                gzwrite($gz, (string) fread($in, 1 << 20));
            }
            fclose($in);
        }

        gzclose($gz);
    }

    private function dumpMysql(string $target): void
    {
        $pdo = DB::connection()->getPdo();
        $gz = gzopen($target, 'wb6');
        $gz === false && throw new RuntimeException(__('y-site-kit::backups.not_writable', ['path' => $target]));

        gzwrite($gz, '-- '.config('app.name').' - '.now()->toDateTimeString()."\n"
            ."SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

        foreach (DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'") as $row) {
            $table = array_values((array) $row)[0];
            $quoted = '`'.str_replace('`', '``', $table).'`';
            $create = array_values((array) DB::selectOne("SHOW CREATE TABLE {$quoted}"))[1];

            gzwrite($gz, "DROP TABLE IF EXISTS {$quoted};\n{$create};\n");

            // Generated columns are computed by the database - not inserted.
            $columns = collect(DB::select(
                'SELECT COLUMN_NAME AS name, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
                [$table],
            ))->reject(fn ($column) => str_contains(strtoupper((string) $column->extra), 'GENERATED'))->pluck('name')->all();
            $insert = "INSERT INTO {$quoted} (".implode(',', array_map(fn ($column) => '`'.str_replace('`', '``', $column).'`', $columns)).') VALUES';

            $rows = [];
            foreach (DB::table($table)->select($columns)->cursor() as $record) {
                $rows[] = '('.implode(',', array_map(
                    fn ($value) => $value === null ? 'NULL' : $pdo->quote((string) $value),
                    (array) $record,
                )).')';

                if (count($rows) === self::BATCH) {
                    gzwrite($gz, "{$insert}\n".implode(",\n", $rows).";\n");
                    $rows = [];
                }
            }
            if ($rows) {
                gzwrite($gz, "{$insert}\n".implode(",\n", $rows).";\n");
            }
            gzwrite($gz, "\n");
        }

        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        gzclose($gz);
    }
}
