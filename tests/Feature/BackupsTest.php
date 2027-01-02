<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Backups\BackupVerifier;
use YSiteKit\Backups\DatabaseBackup;
use YSiteKit\SiteCheck\ServerChecks;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/ysk-backups-'.uniqid();
    config(['y-site-kit.modules' => ['backups'], 'y-site-kit.backups.path' => $this->dir, 'y-site-kit.backups.keep' => 2]);
});

afterEach(function () {
    // The dot files too (.verified.json, the test's .env).
    foreach (glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [] as $file) {
        is_file($file) && unlink($file);
    }
    @rmdir($this->dir);
});

it('makes a backup with the command and lists it', function () {
    expect(DatabaseBackup::isDue())->toBeTrue()->and(DatabaseBackup::isFresh())->toBeFalse();

    expect(Artisan::call('backup:database'))->toBe(0);

    $all = DatabaseBackup::all();
    expect($all)->toHaveCount(1)
        ->and($all[0]['name'])->toMatch(DatabaseBackup::PATTERN)
        ->and(DatabaseBackup::path($all[0]['name']))->toBe($this->dir.'/'.$all[0]['name'])
        ->and(DatabaseBackup::isFresh())->toBeTrue()
        ->and(DatabaseBackup::isDue())->toBeFalse();
});

it('keeps only the newest ones and never hands out another file', function () {
    foreach (['2026-01-01-000000', '2026-01-02-000000', '2026-01-03-000000'] as $i => $stamp) {
        is_dir($this->dir) || mkdir($this->dir, 0750, true);
        file_put_contents($this->dir."/db-{$stamp}.sqlite.gz", 'x');
        touch($this->dir."/db-{$stamp}.sqlite.gz", now()->subDays(10 - $i)->timestamp);
    }
    file_put_contents($this->dir.'/.env', 'secret');

    (new DatabaseBackup)->run();

    expect(DatabaseBackup::all())->toHaveCount(2)
        ->and(DatabaseBackup::path('.env'))->toBeNull()
        ->and(DatabaseBackup::path('../db-2026-01-03-000000.sqlite.gz'))->toBeNull();
});

it('lists the newest backup first and leaves no .part file behind', function () {
    foreach ([1, 2, 3] as $day) {
        $this->travelTo(Carbon::parse("2026-11-0{$day} 03:00"));
        touch((new DatabaseBackup)->run(), now()->timestamp);
    }

    $names = DatabaseBackup::all()->pluck('name');

    expect($names)->toHaveCount(2)
        ->and($names->first())->toStartWith('db-2026-11-03-030000')
        ->and($names->last())->toStartWith('db-2026-11-02-030000')
        ->and(glob($this->dir.'/*.part'))->toBe([]);
});

it('warns in the site check without a recent backup', function () {
    app()->setLocale('sk');
    $check = fn () => collect((new ServerChecks)->run())->firstWhere('label', 'Záloha databázy');

    expect($check()['status'])->toBe('warning');

    (new DatabaseBackup)->run();

    expect($check()['status'])->toBe('ok');
});

it('refuses without the module', function () {
    config(['y-site-kit.modules' => []]);

    expect(Artisan::call('backup:database'))->toBe(1)->and(DatabaseBackup::all())->toHaveCount(0);
});

it('verifies the newest backup - it reads through and holds every table', function () {
    expect(Artisan::call('backup:verify'))->toBe(1)
        ->and(BackupVerifier::last())->toBeNull();

    // A file database - a backup of the in-memory test database is empty.
    $file = $this->dir.'-live.sqlite';
    touch($file);
    config(['database.connections.verify_file' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
    DB::setDefaultConnection('verify_file');
    Schema::create('verify_probe', fn ($table) => $table->id());
    (new DatabaseBackup)->run();

    expect(Artisan::call('backup:verify'))->toBe(0);
    $last = BackupVerifier::last();
    expect($last)->status->toBe('ok')->restored->toBeFalse()->tables->toBeGreaterThan(0)
        ->and(BackupVerifier::lastAt())->not->toBeNull()
        // The result file isn't a backup.
        ->and(DatabaseBackup::all())->toHaveCount(1);

    DB::setDefaultConnection('testing');
    @unlink($file);
});

it('fails a damaged or cut-short backup, and reports it in the health status', function () {
    is_dir($this->dir) || mkdir($this->dir, 0750, true);
    $dump = "-- Site - 2026-12-28\nSET NAMES utf8mb4;\nDROP TABLE IF EXISTS `users`;\nCREATE TABLE `users` (`id` int);\nINSERT INTO `users` (`id`) VALUES\n('1');\n";
    file_put_contents($this->dir.'/db-2026-12-28-010000.sql.gz', gzencode($dump));

    expect(Artisan::call('backup:verify'))->toBe(1)
        ->and(BackupVerifier::last())->status->toBe('error')->detail->toBe('the backup is incomplete (no end)');

    file_put_contents($this->dir.'/db-2026-12-28-020000.sql.gz', 'not gzip at all');
    touch($this->dir.'/db-2026-12-28-020000.sql.gz', now()->addMinute()->timestamp);
    expect(Artisan::call('backup:verify'))->toBe(1)
        ->and(BackupVerifier::last()['status'])->toBe('error');
});

it('fails a complete dump that lacks a live table', function () {
    is_dir($this->dir) || mkdir($this->dir, 0750, true);
    Schema::create('live_only', fn ($table) => $table->id());
    $dump = "-- Site\nDROP TABLE IF EXISTS `nothing_live`;\nCREATE TABLE `nothing_live` (`id` int);\nSET FOREIGN_KEY_CHECKS=1;\n";
    file_put_contents($this->dir.'/db-2026-12-28-010000.sql.gz', gzencode($dump));

    expect(Artisan::call('backup:verify'))->toBe(1)
        ->and(BackupVerifier::last()['detail'])->toStartWith('missing tables: ');
});
