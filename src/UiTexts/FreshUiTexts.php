<?php

namespace YSiteKit\UiTexts;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ReflectionClass;

/**
 * The UI texts a fresh install has: runs every migration and every
 * *UiTextSeeder (`ui_texts.seeders_path` / `.seeders_namespace`) into a
 * throwaway in-memory SQLite and reads the texts' table back. The real
 * database and files are never touched: every local disk points at a
 * temporary folder meanwhile, so a migration that stores files leaves
 * nothing behind. The default `ui_texts.source`.
 */
class FreshUiTexts implements UiTextSource
{
    private const CONNECTION = 'ui_texts_fresh';

    public function isSupported(): bool
    {
        return extension_loaded('pdo_sqlite');
    }

    public function load(): Collection
    {
        $previous = DB::getDefaultConnection();
        $previousCache = Cache::getDefaultDriver();
        $table = (new (UiTexts::textModel()))->getTable();

        config(['database.connections.'.self::CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::purge(self::CONNECTION);
        // Seeders write through the models, which use the default connection.
        DB::setDefaultConnection(self::CONNECTION);
        // Saving a text flushes the UI cache. With the database cache store
        // (production) that write would go to the in-memory database, which
        // has no cache table - and the real cache has nothing to do with this.
        Cache::setDefaultDriver('array');
        $disks = $this->useTemporaryDisks();

        try {
            Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true]);

            // Called directly, not through db:seed: a nested db:seed is the
            // same command object, and would take over the output of a
            // running one (a DatabaseSeeder that runs ui-texts:sync).
            foreach ($this->seeders() as $seeder) {
                app($seeder)->setContainer(app())->__invoke();
            }

            return DB::connection(self::CONNECTION)
                ->table($table)
                ->orderBy('context')->orderBy('key')->orderBy('language')
                // `type` where the table has it.
                ->get(Schema::connection(self::CONNECTION)->hasColumn($table, 'type')
                    ? ['context', 'key', 'language', 'value', 'type']
                    : ['context', 'key', 'language', 'value']);
        } finally {
            DB::setDefaultConnection($previous);
            DB::purge(self::CONNECTION);
            Cache::setDefaultDriver($previousCache);
            $this->restoreDisks($disks);
        }
    }

    /** @return list<class-string> every concrete *UiTextSeeder */
    public function seeders(): array
    {
        $path = config('y-site-kit.ui_texts.seeders_path') ?: database_path('seeders');
        $namespace = rtrim((string) (config('y-site-kit.ui_texts.seeders_namespace') ?: 'Database\\Seeders'), '\\').'\\';

        if (! is_dir($path)) {
            return [];
        }

        return collect(File::files($path))
            ->filter(fn ($file) => str_ends_with($file->getFilename(), 'UiTextSeeder.php'))
            ->map(fn ($file) => $namespace.$file->getFilenameWithoutExtension())
            ->filter(fn (string $class) => class_exists($class) && ! (new ReflectionClass($class))->isAbstract())
            ->sort()
            ->values()
            ->all();
    }

    /** @return array{dir: string, roots: array<string, string>} */
    private function useTemporaryDisks(): array
    {
        $dir = sys_get_temp_dir().'/ui-texts-fresh-'.bin2hex(random_bytes(6));
        $roots = [];

        foreach ((array) config('filesystems.disks') as $name => $disk) {
            if (($disk['driver'] ?? null) !== 'local') {
                continue;
            }
            $roots[$name] = (string) ($disk['root'] ?? '');
            config(["filesystems.disks.{$name}.root" => "{$dir}/{$name}"]);
            Storage::forgetDisk($name);
        }

        return ['dir' => $dir, 'roots' => $roots];
    }

    /** @param  array{dir: string, roots: array<string, string>}  $disks */
    private function restoreDisks(array $disks): void
    {
        foreach ($disks['roots'] as $name => $root) {
            config(["filesystems.disks.{$name}.root" => $root]);
            Storage::forgetDisk($name);
        }
        File::deleteDirectory($disks['dir']);
    }
}
