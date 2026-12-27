<?php

namespace YSiteKit\Access;

use Illuminate\Console\Command;
use YSiteKit\Modules;

/** Makes the roles and permissions tables equal to the site's config - run on each deploy. */
class SyncAccess extends Command
{
    protected $signature = 'access:sync';

    protected $description = 'Sync permissions and the built-in roles from the permission config';

    public function handle(): int
    {
        if (! Modules::enabled(Modules::ACCESS)) {
            $this->components->warn('The access module is off.');

            return self::SUCCESS;
        }

        $result = Access::sync();
        $this->components->info(sprintf(
            'Permissions: %d added, %d removed; roles: %d added.',
            $result['permissionsAdded'], $result['permissionsRemoved'], $result['rolesAdded'],
        ));

        return self::SUCCESS;
    }
}
