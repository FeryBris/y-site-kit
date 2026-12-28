<?php

namespace YSiteKit\Backups;

use Illuminate\Console\Command;
use YSiteKit\Modules;

/** Proves the newest database backup is usable (BackupVerifier) - scheduled once a quarter. */
class VerifyBackup extends Command
{
    protected $signature = 'backup:verify';

    protected $description = 'Check that the newest database backup reads through and holds every table (restored into a scratch database when one is set)';

    public function handle(BackupVerifier $verifier): int
    {
        if (! Modules::enabled(Modules::BACKUPS)) {
            $this->components->warn('The backups module is off (config/y-site-kit.php).');

            return self::FAILURE;
        }

        $result = $verifier->verify();

        if ($result['status'] !== 'ok') {
            $this->components->error("Backup {$result['backup']}: {$result['detail']}");

            return self::FAILURE;
        }

        $this->components->info("Backup {$result['backup']}: {$result['tables']} tables".($result['restored'] ? ', restored and counted' : ', read through'));

        return self::SUCCESS;
    }
}
