<?php

namespace YSiteKit\Privacy;

use Illuminate\Console\Command;
use YSiteKit\Modules;

/**
 * A person's data export from the console: their account (by e-mail) or
 * only what's recorded under an address. Prints the file on the export
 * disk and the signed link (for the person, valid `export_hours`).
 */
class ExportPersonalData extends Command
{
    protected $signature = 'privacy:export {email : The account\'s or the person\'s e-mail address}';

    protected $description = 'Build a person\'s data export (a ZIP of JSON files and their files)';

    public function handle(): int
    {
        if (! Modules::enabled(Modules::DATA_EXPORT)) {
            $this->components->warn('The data-export module is off (config/y-site-kit.php).');

            return self::FAILURE;
        }

        $email = mb_strtolower(trim((string) $this->argument('email')));
        $model = config('auth.providers.users.model');
        $user = $model ? $model::query()->whereRaw('LOWER(email) = ?', [$email])->first() : null;

        $token = DataExporter::build($user, $user ? null : $email);

        $this->info(($user ? 'Account #'.$user->getKey() : 'No account - the data under the address').': '.DataExporter::path($token).' (disk '.config('y-site-kit.privacy.export_disk', 'local').')');
        if ($user) {
            $this->line(DataExporter::url($token));
        }

        return self::SUCCESS;
    }
}
