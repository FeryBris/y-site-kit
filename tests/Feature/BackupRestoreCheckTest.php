<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Backups\BackupRestoreCheck;
use YSiteKit\Backups\DatabaseBackup;
use YSiteKit\Backups\ScratchDatabase;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/ysk-restore-'.uniqid();
    config(['y-site-kit.modules' => ['backups'], 'y-site-kit.backups.path' => $this->dir]);

    // A file database - a backup of the in-memory test database is empty.
    $this->live = $this->dir.'-live.sqlite';
    touch($this->live);
    config(['database.connections.live_file' => ['driver' => 'sqlite', 'database' => $this->live, 'prefix' => '', 'foreign_key_constraints' => false]]);
    DB::setDefaultConnection('live_file');
    Schema::create('members', fn ($table) => [$table->id(), $table->string('name')->nullable()]);
    Schema::create('events', fn ($table) => [$table->id(), $table->string('name')->nullable()]);
    DB::table('members')->insert(array_fill(0, 50, ['name' => 'x']));
    DB::table('events')->insert(array_fill(0, 5, ['name' => 'x']));
});

afterEach(function () {
    DB::purge('live_file');
    DB::setDefaultConnection('testing');
    foreach (glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [] as $file) {
        is_file($file) && unlink($file);
    }
    @rmdir($this->dir);
    @unlink($this->live);
});

it('restores the newest SQLite backup into a scratch file and compares the row counts', function () {
    (new DatabaseBackup)->run();
    // Rows added since the backup: listed, not a warning.
    DB::table('events')->insert([['name' => 'a'], ['name' => 'b']]);

    expect(Artisan::call('backup:restore-check'))->toBe(0)
        ->and(Artisan::output())->toContain('events')->toContain('+2')->not->toContain('members ');

    $result = BackupRestoreCheck::last();
    expect($result)->status->toBe('ok')->target->toBe('sqlite file')->tables->toBe(2)->missing->toBe([])
        ->and($result['differences'])->toBe(['events' => ['live' => 7, 'backup' => 5]]);
});

it('warns about a table far off, and fails when a live table is not in the backup', function () {
    (new DatabaseBackup)->run();
    DB::table('members')->insert(array_fill(0, 30, ['name' => 'x']));

    expect(Artisan::call('backup:restore-check'))->toBe(0)
        ->and(BackupRestoreCheck::last())->status->toBe('warning')->detail->toBe('row counts differ beyond 10 %');

    Schema::create('new_table', fn ($table) => $table->id());
    expect(Artisan::call('backup:restore-check'))->toBe(1)
        ->and(BackupRestoreCheck::last())->status->toBe('error')->missing->toBe(['new_table']);
});

it('never touches the live database', function () {
    (new DatabaseBackup)->run();
    $before = [DB::table('members')->count(), DB::table('events')->count(), md5_file($this->live)];

    Artisan::call('backup:restore-check');

    expect([DB::table('members')->count(), DB::table('events')->count(), md5_file($this->live)])->toBe($before);
});

it('refuses the live connection as the scratch database', function () {
    Process::fake();
    is_dir($this->dir) || mkdir($this->dir, 0750, true);
    file_put_contents($this->dir.'/db-2026-12-28-010000.sql.gz', gzencode("SET FOREIGN_KEY_CHECKS=1;\n"));

    expect(Artisan::call('backup:restore-check', ['--connection' => 'live_file']))->toBe(1)
        ->and(Artisan::output())->toContain('is the live database');

    // A MySQL connection to a database of the live one's name, on any host.
    config([
        'database.connections.site' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'site'],
        'database.connections.scratch_same' => ['driver' => 'mysql', 'host' => 'db.internal', 'database' => 'site'],
        'database.connections.scratch' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'site_scratch'],
        'database.default' => 'site',
        'y-site-kit.backups.restore_connection' => 'scratch_same',
    ]);
    expect(ScratchDatabase::isLive('site'))->toBeTrue()
        ->and(ScratchDatabase::isLive('scratch_same'))->toBeTrue()
        ->and(ScratchDatabase::isLive('scratch'))->toBeFalse()
        ->and((new BackupRestoreCheck)->run())->status->toBe('error')->detail->toBe('restore failed: the scratch database is the live one');
    Process::assertNothingRan();
    config(['database.default' => 'live_file']);

    expect(ScratchDatabase::isLive('live_file'))->toBeTrue();
    config(['database.connections.same_file' => ['driver' => 'sqlite', 'database' => $this->live]]);
    expect(ScratchDatabase::isLive('same_file'))->toBeTrue();
});

it('needs a scratch connection for a MySQL dump, and the module', function () {
    is_dir($this->dir) || mkdir($this->dir, 0750, true);
    file_put_contents($this->dir.'/db-2026-12-28-010000.sql.gz', gzencode("SET FOREIGN_KEY_CHECKS=1;\n"));

    // Not set up: neutral, nothing tried - not a failed restore.
    expect(Artisan::call('backup:restore-check'))->toBe(0)
        ->and(BackupRestoreCheck::last())->toMatchArray(['status' => BackupRestoreCheck::NOT_CONFIGURED, 'detail' => 'no scratch database to restore into (backups.restore_connection)']);

    // Named, but not in config/database.php, or without a database name: still not set up.
    config(['y-site-kit.backups.restore_connection' => 'nowhere']);
    expect(Artisan::call('backup:restore-check'))->toBe(0)
        ->and(BackupRestoreCheck::last()['status'])->toBe(BackupRestoreCheck::NOT_CONFIGURED);
    config(['y-site-kit.backups.restore_connection' => 'scratch', 'database.connections.scratch' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => null]]);
    expect(Artisan::call('backup:restore-check'))->toBe(0)
        ->and(BackupRestoreCheck::last()['status'])->toBe(BackupRestoreCheck::NOT_CONFIGURED);

    // Set up but not answering: a real failure.
    config(['database.connections.scratch.database' => 'scratch_db', 'database.connections.scratch.username' => 'x', 'database.connections.scratch.password' => 'x']);
    expect(Artisan::call('backup:restore-check'))->toBe(1)
        ->and(BackupRestoreCheck::last()['status'])->toBe('error');

    config(['y-site-kit.modules' => []]);
    expect(Artisan::call('backup:restore-check'))->toBe(1);
});
