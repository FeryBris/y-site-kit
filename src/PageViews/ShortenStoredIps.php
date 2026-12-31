<?php

namespace YSiteKit\PageViews;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * The stored visits' addresses shortened like new ones (ShortIp) - run by
 * hand, once, never scheduled. Each row first gets its visitor hash from
 * the full address (so the counts stay as they were) and its country when
 * it has none, then the address loses its last part. Can't be undone.
 */
class ShortenStoredIps extends Command
{
    protected $signature = 'page-views:shorten-ips {--force : Without asking}';

    protected $description = 'Shorten the stored visits\' IP addresses (IPv4 /24, IPv6 /48), keeping a visitor hash for the counts';

    public function handle(): int
    {
        $model = ShortIp::model();
        $view = new $model;

        if (! ShortIp::hasColumn($view->getTable(), $view->getConnectionName())) {
            $this->components->error("The {$view->getTable()} table has no visitor column - add it first (the kit's add_visitor_to_page_views_table migration), else shortened addresses would merge visitors.");

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('Shorten every stored visit\'s address? This can\'t be undone.')) {
            return self::FAILURE;
        }

        $shortened = 0;
        $model::query()->whereNotNull('ip')
            ->select([$view->getKeyName(), 'ip', 'country', ShortIp::COLUMN, 'created_at'])
            ->chunkById(1000, function ($views) use (&$shortened, $model) {
                foreach ($views as $row) {
                    if (ShortIp::isShort($row->ip)) {
                        continue;
                    }

                    $changes = ['ip' => ShortIp::shorten($row->ip)];
                    if ($row->getAttribute(ShortIp::COLUMN) === null) {
                        $changes[ShortIp::COLUMN] = ShortIp::visitor($row->ip, $row->created_at ? Carbon::parse($row->created_at) : null);
                    }
                    if ($row->country === null && VisitCountry::isEnabled() && ($country = VisitCountry::of($row->ip))) {
                        $changes['country'] = $country;
                    }

                    $shortened += $model::query()->whereKey($row->getKey())->toBase()->update($changes);
                }
            });

        $this->components->info("{$shortened} visits got a shorter address.");

        return self::SUCCESS;
    }
}
