<?php

use Illuminate\Support\Facades\Storage;
use YSiteKit\SiteCheck\ServerChecks;

it('runs the shared checks in their groups and lets a site add its own', function () {
    app()->setLocale('sk');
    Storage::fake('public');
    Storage::disk('public')->put('sitemaps/sitemap-index.xml', '<sitemapindex/>');
    config(['y-site-kit.modules' => ['scheduler', 'sitemap'], 'mail.default' => 'log', 'app.debug' => true]);

    $checks = new class extends ServerChecks
    {
        protected function more(string $group): void
        {
            if ($group === self::APP) {
                $this->check('Vlastná', true);
            }
        }

        protected function extra(): void
        {
            $this->group('Klub');
            $this->result('Sportnet', self::WARNING, 'pomaly');
        }
    };

    $results = collect($checks->run());
    $by = fn (string $label) => $results->firstWhere('label', $label);

    expect($results->pluck('group')->unique()->values()->all())->toBe(['Aplikácia', 'Cron a fronta', 'Úložisko', 'E-maily', 'Klub'])
        ->and($by('Ladenie vypnuté')['status'])->toBe('error')
        ->and($by('Databáza')['status'])->toBe('ok')
        ->and($by('Vlastná')['group'])->toBe('Aplikácia')
        ->and($results->search($by('Vlastná')))->toBeGreaterThan($results->search($by('Cache')))
        ->and($by('Plánovač (cron)')['status'])->toBe('warning')
        ->and($by('Sitemap')['status'])->toBe('ok')
        ->and($by('Záloha databázy'))->toBeNull()
        ->and($by('Spôsob odosielania')['status'])->toBe('error')
        ->and($by('Sportnet'))->toMatchArray(['group' => 'Klub', 'status' => 'warning', 'detail' => 'pomaly']);
});

it('uses the site\'s own texts first', function () {
    app()->setLocale('en');
    app('translator')->addLines(['site-check.database' => 'DB'], 'en');

    $labels = collect((new ServerChecks)->run())->pluck('label');

    expect($labels)->toContain('DB')->toContain('Debugging off')->not->toContain('Database');
});
