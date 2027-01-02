<?php

namespace YSiteKit\Maintenance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use YSiteKit\Admin\AdminAreas;
use YSiteKit\Admin\SiteTexts;
use YSiteKit\Backups\DatabaseBackup;
use YSiteKit\Media\MediaFile;
use YSiteKit\Modules;

/**
 * Systém > Údržba (the maintenance admin area, AdminAreas) - the deploy
 * hook's steps one at a time, for when one failed or the server needs it
 * without a deploy. Each runs its Artisan commands in the request; the
 * output comes back as flash data (`maintenanceOutput`). The steps' texts
 * are the site's (lang/{locale}/maintenance.php), its own steps and facts
 * a MaintenanceActions class. The sitemap step and its state only while
 * the sitemap module is on (a private site without a sitemap has it off).
 */
class MaintenanceController
{
    public const RESOURCE = 'admin.maintenance';

    /** The actions, in the page's order; their texts are lang/{locale}/maintenance.php, their commands in commands(). */
    public const ACTIONS = ['cache', 'ui-texts', 'sitemap', 'hosting', 'backup', 'storage-link'];

    /** @return array<string, array{title: string, description: string}> action => what it does, for the page */
    public static function actions(): array
    {
        $shared = collect(self::sharedActions())->mapWithKeys(fn (string $key) => [$key => __("maintenance.actions.{$key}")])->all();
        $own = collect(self::hook()?->actions() ?? [])
            ->map(fn (array $action) => ['title' => $action['title'], 'description' => $action['description']])
            ->all();

        return [...$shared, ...$own];
    }

    /**
     * The shared steps this site has: ACTIONS, less the sitemap's without the sitemap module.
     *
     * @return list<string>
     */
    public static function sharedActions(): array
    {
        return array_values(array_filter(self::ACTIONS, fn (string $key) => $key !== 'sitemap' || Modules::enabled(Modules::SITEMAP)));
    }

    /** The site's own steps and facts: `y-site-kit.maintenance.actions`, else config/site.php > maintenance.actions. */
    public static function hook(): ?MaintenanceActions
    {
        $class = config('y-site-kit.maintenance.actions') ?: config('site.maintenance.actions');

        return $class ? app($class) : null;
    }

    /**
     * The links `storage:link` makes (config `filesystems.links`) that are missing, as public/media.
     *
     * @return list<string>
     */
    public static function missingLinks(): array
    {
        return collect(array_keys(config('filesystems.links', [])))
            ->reject(fn (string $link) => is_link($link) || is_dir($link))
            ->map(fn (string $link) => 'public/'.Str::after($link, public_path().DIRECTORY_SEPARATOR))
            ->values()
            ->all();
    }

    public function index(): mixed
    {
        $sitemap = public_path('sitemaps/sitemap-index.xml');

        return AdminAreas::pages()->render(self::RESOURCE, 'index', [
            'steps' => collect(self::actions())->map(fn (array $action, string $key) => [
                'key' => $key,
                ...$action,
                'url' => route('admin.maintenance.run', $key),
            ])->values(),
            'state' => [
                'configCached' => app()->configurationIsCached(),
                'routesCached' => app()->routesAreCached(),
                'storageLinked' => self::missingLinks() === [],
                // Whether the site has a sitemap at all (the module): its state shown only then.
                'hasSitemap' => Modules::enabled(Modules::SITEMAP),
                'sitemapAt' => Modules::enabled(Modules::SITEMAP) && is_file($sitemap)
                    ? Carbon::createFromTimestamp((int) filemtime($sitemap), config('app.timezone'))->format('d.m.Y H:i')
                    : null,
                'facts' => self::hook()?->facts() ?? [],
            ],
            'backups' => DatabaseBackup::all()->map(fn (array $backup) => [
                'name' => $backup['name'],
                'size' => MediaFile::formatBytes($backup['size']),
                'createdAt' => $backup['createdAt']->format('d.m.Y H:i'),
                'downloadUrl' => route('admin.maintenance.backup', $backup['name']),
            ]),
        ]);
    }

    /** A backup as a download - only one listed in storage/app/backups. */
    public function downloadBackup(string $file): BinaryFileResponse
    {
        $path = DatabaseBackup::path($file) ?? abort(404);

        return response()->download($path, $file, ['Content-Type' => 'application/gzip']);
    }

    public function run(string $action): RedirectResponse
    {
        $commands = self::commands($action) ?? abort(404);
        $pages = AdminAreas::pages();
        $output = [];

        try {
            foreach ($commands as $command) {
                Artisan::call($command);
                $output[] = "$ php artisan {$command}\n".trim(Artisan::output());
            }

            $pages->notify('success', SiteTexts::get('maintenance.done', ['action' => self::actions()[$action]['title']]));
        } catch (Throwable $exception) {
            report($exception);
            $output[] = $exception->getMessage();
            $pages->notify('error', SiteTexts::get('maintenance.failed', ['action' => self::actions()[$action]['title'], 'error' => $exception->getMessage()]));
        }

        $pages->flashData('maintenanceOutput', implode("\n\n", $output));

        return back();
    }

    /**
     * The step's Artisan commands - the site's own for its key, else the
     * shared step's; null for a step there isn't.
     *
     * @return list<string>|null
     */
    public static function commands(string $action): ?array
    {
        if ($own = self::hook()?->actions()[$action] ?? null) {
            return $own['commands'];
        }

        if (! in_array($action, self::sharedActions(), true)) {
            return null;
        }

        return match ($action) {
            // Rebuilt only when it was cached: locally it isn't, and a cached
            // config would then ignore changes to .env.
            'cache' => app()->configurationIsCached() ? ['optimize:clear', 'optimize'] : ['optimize:clear'],
            'ui-texts' => ['ui-texts:sync', 'ui-images:seed', 'ui-files:seed'],
            'sitemap' => ['sitemap:generate'],
            'hosting' => ['hosting:measure'],
            'backup' => ['backup:database'],
            'storage-link' => ['storage:link'],
            default => null,
        };
    }
}
