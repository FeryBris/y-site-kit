<?php

namespace YSiteKit;

use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Login;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Events\LocaleUpdated;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance as FrameworkMaintenance;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use YSiteKit\Access\SyncAccess;
use YSiteKit\Admin\AdminAreas;
use YSiteKit\Admin\AdminPages;
use YSiteKit\Audit\AuditLog;
use YSiteKit\Backups\BackupDatabase;
use YSiteKit\Backups\RestoreCheckBackup;
use YSiteKit\Backups\VerifyBackup;
use YSiteKit\Console\GenerateHealthStatusToken;
use YSiteKit\Errors\RequestContext;
use YSiteKit\Features\FeatureStore;
use YSiteKit\Features\RequireFeature;
use YSiteKit\Health\SiteStatus;
use YSiteKit\Impersonation\Impersonation;
use YSiteKit\Impersonation\ImpersonationStarted;
use YSiteKit\Languages\LocaleDomains;
use YSiteKit\Languages\LocalizedPaths;
use YSiteKit\Mail\MailLogger;
use YSiteKit\Maintenance\PreventRequestsDuringMaintenance;
use YSiteKit\Media\BackfillMediaVariants;
use YSiteKit\Media\PruneMediaOrphans;
use YSiteKit\PageViews\FillVisitCountries;
use YSiteKit\PageViews\MarkBots;
use YSiteKit\PageViews\ShortenStoredIps;
use YSiteKit\PageViews\UpdateCountryFile;
use YSiteKit\Performance\HttpCalls;
use YSiteKit\Performance\SlowQueries;
use YSiteKit\Privacy\ExportPersonalData;
use YSiteKit\Pruning\PruneOld;
use YSiteKit\Queue\JobHistory;
use YSiteKit\Queue\QueueRunStats;
use YSiteKit\Queue\WorkerHeartbeat;
use YSiteKit\Search\SearchProviders;
use YSiteKit\UiTexts\DbTranslationLoader;
use YSiteKit\UiTexts\UiTexts;
use YSiteKit\WeeklySummary\SendWeeklySummary;
use YSiteKit\WeeklySummary\SummaryPeriod;

/**
 * Registers `health:token`, the kit's config (y-site-kit.php: the modules
 * the site uses) and SiteStatus as the site's own class:
 * App\Support\SystemStatus, or `services.health_status.class`.
 */
class YSiteKitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The site's settings over the kit's at every depth (mergeConfigFrom
        // is shallow: a site's `ui_texts` would lose the kit's other keys).
        if (! ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached())) {
            KitConfig::apply($this->app->make('config'));
        }

        // The admin-search module's groups - the config's, then those the site adds.
        $this->app->singleton(SearchProviders::class);

        // The feature switches, read once per request or queued job (Features\Features).
        $this->app->scoped(FeatureStore::class);

        $this->app->bind(SiteStatus::class, fn ($app) => $app->make(
            config('services.health_status.class') ?: 'App\\Support\\SystemStatus'
        ));

        // The kit's admin areas render through the site's pages (Admin\AdminPages).
        $this->app->bind(AdminPages::class, fn ($app) => $app->make(
            config('y-site-kit.admin_pages') ?: 'App\\Http\\Inertia\\KitAdminPages'
        ));

        // The kit's mail components (<x-mail::pay-by-square>), after the site's own (resources/views/vendor/mail).
        $config = $this->app->make('config');
        $config->set('mail.markdown.paths', array_values(array_unique([...(array) $config->get('mail.markdown.paths', []), __DIR__.'/../resources/views/mail-components'])));

        // The ui-texts module: lang.{group} UI texts over the lang files
        // (the loader passes the files through while the module is off).
        $this->app->extend('translation.loader', fn ($loader) => new DbTranslationLoader($loader));

        // With the maintenance module, the kit's middleware in Laravel's place.
        $this->app->bind(FrameworkMaintenance::class, fn ($app) => Modules::enabled(Modules::MAINTENANCE)
            ? $app->make(PreventRequestsDuringMaintenance::class)
            : $app->build(FrameworkMaintenance::class));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'y-site-kit');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'y-site-kit');

        // A kit admin area's routes inside the site's admin group: Route::ySiteKitArea('weak-passwords') (Admin\AdminAreas).
        Route::macro('ySiteKitArea', fn (string $area) => AdminAreas::routes($area));

        // A route only while its feature is on: ->middleware('feature:bulk_actions') (Features\RequireFeature).
        $this->callAfterResolving('router', fn (Router $router) => $router->aliasMiddleware('feature', RequireFeature::class));

        // The errors module: a request id, the route and the user on every log line (Laravel's Context).
        Event::listen(ResponseReceived::class, fn (ResponseReceived $event) => Modules::enabled(Modules::ERRORS) ? HttpCalls::received($event) : null);
        Event::listen(ConnectionFailed::class, fn (ConnectionFailed $event) => Modules::enabled(Modules::ERRORS) ? HttpCalls::failed($event) : null);
        Event::listen(QueryExecuted::class, fn (QueryExecuted $query) => Modules::enabled(Modules::ERRORS) ? SlowQueries::queried($query) : null);
        Event::listen(RouteMatched::class, [RequestContext::class, 'routeMatched']);
        Event::listen(Authenticated::class, [RequestContext::class, 'authenticated']);

        // The mail-log module: checked when an e-mail goes, not at boot.
        Event::listen(NotificationSent::class, fn (NotificationSent $event) => Modules::enabled(Modules::MAIL_LOG) ? MailLogger::notificationSent($event) : null);
        Event::listen(MessageSent::class, fn (MessageSent $event) => Modules::enabled(Modules::MAIL_LOG) ? MailLogger::messageSent($event) : null);
        // The audit module: a login as someone else, by the superadmin (still signed in as such).
        Event::listen(ImpersonationStarted::class, fn (ImpersonationStarted $event) => AuditLog::record('impersonated', $event->target, AuditLog::nameOf($event->target)));
        // ...and every login (owner, 2026-12-27) - not the switch to and back from someone else, which has its own entry.
        Event::listen(Login::class, fn (Login $event) => $event->user instanceof Model && ! Impersonation::isSwitching() ? AuditLog::recordLogin($event->user) : null);

        // The queue module: jobs done / given up per day - not the sync queue
        // (tests, local), whose jobs run inside the request.
        Event::listen(JobProcessed::class, fn (JobProcessed $event) => Modules::enabled(Modules::QUEUE) && $event->connectionName !== 'sync' && ! $event->job->hasFailed() ? QueueRunStats::jobProcessed() : null);
        // A worker daemon's heartbeat (worker mode, or a declared worker) - every loop of queue:work.
        Event::listen(Looping::class, fn (Looping $event) => Modules::enabled(Modules::QUEUE) && WorkerHeartbeat::isWatched() ? WorkerHeartbeat::beat($event->connectionName, $event->queue) : null);
        Event::listen(JobFailed::class, fn (JobFailed $event) => Modules::enabled(Modules::QUEUE) && $event->connectionName !== 'sync' ? QueueRunStats::jobFailed() : null);
        // ...and the job history ("did it run?"): each job's start, then done or failed.
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => Modules::enabled(Modules::QUEUE) && $event->connectionName !== 'sync' ? JobHistory::started($event->job) : null);
        Event::listen(JobProcessed::class, fn (JobProcessed $event) => Modules::enabled(Modules::QUEUE) && $event->connectionName !== 'sync' ? JobHistory::processed($event->job) : null);
        Event::listen(JobFailed::class, fn (JobFailed $event) => Modules::enabled(Modules::QUEUE) && $event->connectionName !== 'sync' ? JobHistory::failed($event->job, $event->exception) : null);

        // The access module: a plain ability (`content.manage`, a menu's `can`)
        // is a permission held through a role; a model policy (an argument) is left to itself.
        Gate::before(fn ($user, string $ability, array $arguments = []) => Modules::enabled(Modules::ACCESS)
            && $arguments === [] && method_exists($user, 'hasPermission') && $user->hasPermission($ability) ? true : null);

        // The languages module: links built after a locale change point to its domain.
        Event::listen(LocaleUpdated::class, fn (LocaleUpdated $event) => Modules::enabled(Modules::LANGUAGES) ? LocaleDomains::useRootFor($event->locale) : null);
        // ...and in its words (/galerie for /galeria on the Czech domain).
        if (Modules::enabled(Modules::LANGUAGES)) {
            URL::formatPathUsing(fn (string $path) => LocalizedPaths::appliesTo(app()->getLocale())
                ? LocalizedPaths::toLanguage($path, app()->getLocale())
                : $path);
        }

        // Structured data: @jsonLd($node, ...) prints each node's <script type="application/ld+json">.
        $this->callAfterResolving('blade.compiler', fn ($blade) => $blade->directive('jsonLd', fn (string $expression) => "<?php echo \\YSiteKit\\StructuredData\\JsonLd::script({$expression}); ?>"));

        // The weekly-summary module: Monday morning (weekly_summary.day / time), or the 1st
        // at the same time for `period` 'month'; schedule false = the site schedules it.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if (Modules::enabled(Modules::WEEKLY_SUMMARY) && config('y-site-kit.weekly_summary.schedule', true)) {
                $time = (string) config('y-site-kit.weekly_summary.time', '07:00');
                // Named like the sites' own tasks (Plánovač lists, runs and catches up by the name) - the same name for a month.
                $event = $schedule->command('weekly-summary:send')
                    ->name('weekly-summary:send')
                    ->withoutOverlapping();

                SummaryPeriod::configured() === SummaryPeriod::MONTH
                    ? $event->monthlyOn(1, $time)
                    : $event->weeklyOn((int) config('y-site-kit.weekly_summary.day', 1), $time);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([GenerateHealthStatusToken::class, BackupDatabase::class, VerifyBackup::class, RestoreCheckBackup::class, SyncAccess::class, UpdateCountryFile::class, FillVisitCountries::class, MarkBots::class, ShortenStoredIps::class, PruneOld::class, BackfillMediaVariants::class, PruneMediaOrphans::class, SendWeeklySummary::class, ExportPersonalData::class]);
            // Only with the module: a site that hasn't switched keeps its own ui-texts:* commands.
            if (Modules::enabled(Modules::UI_TEXTS)) {
                $this->commands(UiTexts::commands());
            }
            $this->publishes([__DIR__.'/../config/y-site-kit.php' => config_path('y-site-kit.php')], 'y-site-kit-config');
            // For a new site; one that has the table keeps its own migration.
            $this->publishesMigrations([__DIR__.'/../database/migrations' => database_path('migrations')], 'y-site-kit-migrations');
        }
    }
}
