<?php

namespace YSiteKit\Backups;

use Illuminate\Console\Command;
use YSiteKit\Modules;

/**
 * Restores the newest backup into a scratch database and compares the row
 * counts with the live one (BackupRestoreCheck) - scheduled monthly; it
 * never writes to the live database.
 */
class RestoreCheckBackup extends Command
{
    protected $signature = 'backup:restore-check {--connection= : The scratch MySQL connection (default backups.restore_connection)}';

    protected $description = 'Restore the newest database backup into a scratch database and compare its row counts with the live one';

    public function handle(BackupRestoreCheck $check): int
    {
        if (! Modules::enabled(Modules::BACKUPS)) {
            $this->components->warn('The backups module is off (config/y-site-kit.php).');

            return self::FAILURE;
        }

        $connection = $this->option('connection');
        if ($connection && ScratchDatabase::isLive((string) $connection)) {
            $this->components->error("{$connection} is the live database - restore into a scratch one.");

            return self::FAILURE;
        }

        $result = $check->run($connection ? (string) $connection : null);

        if ($result['differences'] !== []) {
            $this->table(['Table', 'Live', 'Backup', 'Since the backup'], collect($result['differences'])
                ->map(fn (array $rows, string $table) => [$table, $rows['live'], $rows['backup'], sprintf('%+d', $rows['live'] - $rows['backup'])])
                ->values()->all());
        }

        $summary = "Backup {$result['backup']}: {$result['tables']} tables restored into {$result['target']}, ".count($result['differences']).' with other row counts';
        match ($result['status']) {
            'ok' => $this->components->info($summary.'.'),
            'warning' => $this->components->warn($summary." - {$result['detail']}."),
            BackupRestoreCheck::NOT_CONFIGURED => $this->components->warn("Not set up: {$result['detail']}."),
            default => $this->components->error("Backup {$result['backup']}: {$result['detail']}"),
        };

        return $result['status'] === 'error' ? self::FAILURE : self::SUCCESS;
    }
}
