<?php

namespace YSiteKit\PageViews;

use Illuminate\Console\Command;
use Throwable;

/** Downloads DB-IP's country file for VisitCountry - scheduled monthly. */
class UpdateCountryFile extends Command
{
    protected $signature = 'page-views:geo-update';

    protected $description = "Download DB-IP's free IP-to-country file for the visits' countries";

    public function handle(): int
    {
        if (! VisitCountry::isEnabled()) {
            $this->components->warn('Visit countries are off (y-site-kit.page_views.country).');

            return self::FAILURE;
        }

        try {
            $month = VisitCountry::update();
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Country file {$month} in place.");

        return self::SUCCESS;
    }
}
