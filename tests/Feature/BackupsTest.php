<?php

use Illuminate\Support\Facades\Artisan;
use YSiteKit\Backups\DatabaseBackup;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/ysk-backups-'.uniqid();
    config(['y-site-kit.modules' => ['backups'], 'y-site-kit.backups.path' => $this->dir, 'y-site-kit.backups.keep' => 2]);
});

afterEach(function () {
    foreach (glob($this->dir.'/*') ?: [] as $file) {
        unlink($file);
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

it('refuses without the module', function () {
    config(['y-site-kit.modules' => []]);

    expect(Artisan::call('backup:database'))->toBe(1)->and(DatabaseBackup::all())->toHaveCount(0);
});
