<?php

namespace YSiteKit\Maintenance;

/**
 * The site's own steps and facts on Systém > Údržba (MaintenanceController)
 * - the site's class in `y-site-kit.maintenance.actions` (else
 * config/site.php > maintenance.actions).
 */
interface MaintenanceActions
{
    /**
     * Steps after the shared ones, by key (a shared key replaces that step).
     *
     * @return array<string, array{title: string, description: string, commands: list<string>}>
     */
    public function actions(): array;

    /**
     * Facts under the shared ones in "Stav" (true = fine, false = needs the step).
     *
     * @return list<array{label: string, value: bool}>
     */
    public function facts(): array;
}
