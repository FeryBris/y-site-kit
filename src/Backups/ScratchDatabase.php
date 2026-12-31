<?php

namespace YSiteKit\Backups;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * The scratch MySQL database a dump is restored into (backup:verify,
 * backup:restore-check) - never the live one: the default connection, or
 * one to a database of the live one's name, is refused.
 */
final class ScratchDatabase
{
    /** The connection's config, checked: MySQL and not the live database. */
    public static function config(string $connection): array
    {
        $db = config("database.connections.{$connection}");
        is_array($db) && in_array($db['driver'] ?? null, ['mysql', 'mariadb'], true) || throw new RuntimeException("{$connection} isn't a MySQL connection");
        self::isLive($connection) && throw new RuntimeException('the scratch database is the live one');

        return $db;
    }

    /**
     * The live connection itself, or one to a database of the same name (any
     * host - two names for one server can't be told apart), or the same
     * SQLite file.
     */
    public static function isLive(string $connection): bool
    {
        $default = (string) config('database.default');
        if ($connection === $default) {
            return true;
        }

        $db = (array) config("database.connections.{$connection}", []);
        $live = (array) config("database.connections.{$default}", []);
        $name = fn (array $c) => strtolower((string) ($c['database'] ?? ''));
        $file = fn (array $c) => ($c['database'] ?? '') === ':memory:' ? null : (realpath((string) ($c['database'] ?? '')) ?: null);

        if (($db['driver'] ?? null) === 'sqlite' || ($live['driver'] ?? null) === 'sqlite') {
            return ($db['driver'] ?? null) === ($live['driver'] ?? null) && $file($db) !== null && $file($db) === $file($live);
        }

        return $name($db) !== '' && $name($db) === $name($live);
    }

    /** Restores a gzipped dump with the `mysql` client. */
    public static function restore(string $path, string $connection): void
    {
        $db = self::config($connection);

        $process = Process::timeout(1800)
            ->env(['MYSQL_PWD' => (string) ($db['password'] ?? '')])
            ->input(fopen('compress.zlib://'.$path, 'rb'))
            ->run(['mysql', '--host='.($db['host'] ?? '127.0.0.1'), '--port='.($db['port'] ?? 3306), '--user='.($db['username'] ?? ''), (string) $db['database']]);
        $process->successful() || throw new RuntimeException(trim($process->errorOutput()) ?: 'mysql exited '.$process->exitCode());
    }

    /** @return list<string> */
    public static function tables(string $connection): array
    {
        return collect(DB::connection($connection)->getSchemaBuilder()->getTables())->pluck('name')->values()->all();
    }

    /** @param  list<string>  $tables */
    public static function drop(string $connection, array $tables): void
    {
        self::config($connection);
        $scratch = DB::connection($connection);
        $scratch->statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ($tables as $table) {
            $scratch->statement('DROP TABLE IF EXISTS `'.str_replace('`', '``', $table).'`');
        }
        $scratch->statement('SET FOREIGN_KEY_CHECKS=1');
    }
}
