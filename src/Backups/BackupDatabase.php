<?php

namespace YSiteKit\Backups;

use Illuminate\Console\Command;
use YSiteKit\Modules;

/** A database backup now - see DatabaseBackup (the backups module). */
class BackupDatabase extends Command
{
    protected $signature = 'backup:database';

    protected $description = 'Back up the database (gzipped SQL), keeping the newest ones';

    public function handle(DatabaseBackup $backup): int
    {
        if (! Modules::enabled(Modules::BACKUPS)) {
            $this->components->warn('The backups module is off (config/y-site-kit.php).');

            return self::FAILURE;
        }

        $path = $backup->run();

        $this->components->info('Backup: '.basename($path).' ('.round(filesize($path) / 1024).' KB)');

        return self::SUCCESS;
    }
}
