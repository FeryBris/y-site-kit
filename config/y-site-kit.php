<?php

/*
| y-site-kit - which modules this site uses and their settings. The health
| status (/health, /health/status) is always on; the rest only when listed
| in `modules`. Publish it (php artisan vendor:publish --tag=y-site-kit-config)
| to change it; keep the site's own env names there.
*/

return [

    // 'scheduler' - the cron heartbeat, catch-up of missed tasks, the
    //               scheduler check in /health; 'errors' - error monitoring;
    // 'page-views' - the visits (PageViewRecorder, StaffVisits, PageView);
    // 'redirects' - old addresses to new ones on a 404 (Redirects, UrlRedirect);
    // 'maintenance' - the admin's switch (Maintenance) and the bypass link
    //                 carrying a page (PreventRequestsDuringMaintenance);
    // 'weak-passwords' - the too-common passwords (WeakPassword, NotWeakPassword);
    // 'impersonation' - a superadmin signed in as another user (Impersonation);
    // 'mail-log' - every e-mail sent (EmailLog, MailLogger);
    // 'threats' - missing-page visits marked as attack probes (SuspiciousPattern);
    // 'audit' - who changed what (AuditLog, Auditable);
    // 'backups' - nightly database backups (DatabaseBackup, backup:database);
    // 'sitemap' - writing the sitemaps the site's sitemap:generate collects (Sitemap);
    // 'site-check' - Kontrola webu's shared server checks (SiteCheck\ServerChecks);
    // 'test-plan' - the manual test plan's outcomes (TestPlan, TestPlanResult);
    // 'privacy' - erasing a person's data on request (DataEraser, DataErasure);
    // 'two-factor' - a code after the password (TwoFactor, Totp);
    // 'queue' - /run-schedule for the host's cron and the queue's numbers
    //           (RunQueueController, QueueRunStats, QueueJobs, QueuedEmails);
    // 'access' - roles and permissions from the site's permission config
    //            (Access, HasRoles, Role, Permission, access:sync);
    // 'languages' - the site's languages, the request's language, one domain
    //               per language (Language, SetLocale, LocaleDomains, LocalizedPaths);
    // 'admin-search' - the admin's quick search: the site's SearchProviders,
    //                  each only for those who may see it (Search\AdminSearch);
    // 'media' - the media library's engine: uploads, image variants, the
    //           backfill and orphan commands, upload limits (Media\MediaFileService);
    // 'ui-texts' - the page texts, images, files and icons by context, their
    //              cache, the lang file overrides and the ui-texts:* commands
    //              (UiTexts\UiResourceService, UiText, DbTranslationLoader);
    // 'calendar' - iCal feeds of the site's events at /calendar/{feed}.ics
    //              (Calendar\CalendarFeed, CalendarFeedController);
    // 'web-vitals' - LCP, CLS and INP from real visits, p75 per page and day
    //                (WebVitals\WebVitalsController, WebVitalsReport, the
    //                y-site-kit::web-vitals partial);
    // 'mail-dns' - the mail domain's SPF, DKIM and DMARC records in Kontrola
    //              webu's e-mail group (Mail\MailDns);
    // 'search-stats' - what visitors search, which searches find nothing
    //                  (SearchStats\SearchStats::record(), top(), withoutResults());
    // 'sessions' - Profil's signed-in devices and "sign out everywhere else"
    //              (Sessions\Sessions, SessionsController; SESSION_DRIVER=database);
    // 'weekly-summary' - Monday's (or the 1st's) e-mail to the client's admins: the site's
    //                    sections and the kit's (WeeklySummary\WeeklySummary,
    //                    weekly-summary:send, WeeklySummaryPreviewController);
    // 'data-export' - "download my data": a ZIP of the person's data and files
    //                 (Privacy\DataExporter, DataExportController, privacy:export);
    // 'feature-switches' - the superadmin turns the site's runtime-optional
    //                      features on or off (Features\Features, the
    //                      feature_switches table, the `feature:` middleware).
    'modules' => [],

    // A module on only while a feature of the site's config/features.php is
    // (Features::on): module => feature key, e.g. ['web-vitals' => 'web_vitals'].
    // Its routes then answer 404, its sections and tasks skip.
    'module_features' => [],

    'feature_switches' => [
        // The features (config/features.php keys) the superadmin may turn on
        // or off in the admin; the file's value is the default until then.
        'optional' => [],
    ],

    // The kit's admin areas (Admin\AdminAreas: Route::ySiteKitArea('weak-passwords')
    // in the site's admin group) render through the site's pages: a class
    // implementing Admin\AdminPages (default App\Http\Inertia\KitAdminPages).
    'admin_pages' => null,

    'weak_passwords' => [
        // Systém > Slabé heslá's records: the site's model (extends
        // YSiteKit\Passwords\WeakPassword; default App\Models\WeakPassword when it exists).
        'model' => null,
    ],

    'threats' => [
        // Systém > Hrozby's records: the site's model (extends
        // YSiteKit\Threats\SuspiciousPattern; default App\Models\SuspiciousPattern when it exists).
        'model' => null,
    ],

    'sent_emails' => [
        // Systém > Odoslané e-maily names each e-mail by its class basename from
        // these translation lists (later ones win); null: sent-emails.types, then site.sent_emails.
        'types' => null,
        // How the page shows send times (PHP date format), e.g. 'Y-m-d H:i' for an English admin.
        'date_format' => 'j. n. Y H:i',
    ],

    'media' => [
        // The site's model (extends YSiteKit\Media\MediaFile; default
        // App\Models\MediaFile when it exists).
        'model' => null,
        // Images, their variants and the library's files (a private file's
        // disk is its own: MediaFileService::onDisk()).
        'disk' => 'public',
        'folders' => [
            'images' => 'media/images',
            'files' => 'media/files',
            'variants' => 'media/variants',
        ],
        // Images are re-encoded to this on upload.
        'image_extension' => 'webp',
        // The variants every image gets (name => width, height, fit, quality,
        // blur...); null = ImagePreset's: thumbnail 200 px square, small 400,
        // medium 800, large 1600, a blurred 50 px preview. A new one: then
        // php artisan media:backfill-variants.
        'variants' => null,
        // An image narrower than this (px) gets none of those variants - a
        // site storing many tiny icons; its other variants (crops, the
        // sharing picture) are still made. null = every image gets them.
        'variants_min_width' => null,
        // The sharing picture (og:image), null = 1200 x 630 around the focal point.
        'share' => null,
        // The proportional sizes in srcset, smallest first (null = small, medium, large).
        'srcset' => null,
        // AVIF copies beside the srcset sizes' WebP files (MediaFile::pictureSources()
        // for a <picture>) - only when the server's GD / Imagick writes AVIF
        // (else skipped; Kontrola webu warns). Existing images: then
        // php artisan media:backfill-variants.
        'avif' => (bool) env('MEDIA_AVIF', false),
        // The variants that get one (null = the srcset sizes) and their
        // quality (null = each variant's own).
        'avif_variants' => null,
        'avif_quality' => null,
        // Upload limits in KB (MediaUploadSize): videos, anything else.
        'max_kb' => 20000,
        'max_video_kb' => 512000,
        // What the library takes, read from the content (MediaUploadType); .vtt captions too.
        'extensions' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'mp4', 'mov', 'webm'],
        // An image without its variants this long is stuck (MediaFile::stuck()).
        'stuck_minutes' => 5,
        // The guarded route streaming a private disk's file (MediaFile::$url).
        'private_route' => 'admin.media-files.file',
        // UsesMedia classes: where files are used (MediaUsage), in the
        // delete confirmation's order.
        'usage' => [],
        // HandleTooLargeUploads: the fields that get the message.
        'upload_fields' => ['file', 'files', 'photo', 'photos', 'image', 'images', 'snapshot', 'snapshots', 'avatar'],
        // media:prune-orphans leaves files younger than this (an upload in progress).
        'orphan_hours' => 24,
    ],

    'ui_texts' => [
        // The site's models (extending YSiteKit\UiTexts\UiText, UiImage,
        // UiFile, UiIcon; default App\Models\UiText ... when they exist).
        'models' => [
            'text' => null,
            'image' => null,
            'file' => null,
            'icon' => null,
        ],
        // The site's languages: a class with static default() and active()
        // (default App\Support\Locales when it exists; else the languages
        // module, else app.locale).
        'locales' => null,
        // The texts the code ships with (a UiTextSource): FreshUiTexts runs
        // the migrations and *UiTextSeeder into an in-memory SQLite;
        // JsonUiTexts reads {language}.json from json_directory.
        'source' => null,
        'seeders_path' => null, // database/seeders
        'seeders_namespace' => 'Database\\Seeders',
        'json_directory' => null, // database/seeders/data/ui-texts
        // lang.{group} rows override lang/{locale}/{group}.php (DbTranslationLoader);
        // LangUiTextSeeder seeds these groups.
        'translation_overrides' => true,
        'lang_groups' => ['messages', 'validation-messages'],
        // How long a page's UI content stays cached (a change flushes it anyway).
        'cache_seconds' => 86400,
        // The admin routes the edit-mode dialogs post to (a missing one: null).
        'routes' => [
            'texts' => 'admin.content.texts.store',
            'texts_history' => 'admin.content.texts.history',
            'images' => 'admin.content.images.store',
            'images_history' => 'admin.content.images.history',
            'files' => 'admin.content.files.store',
        ],
        // A picked file in the edit-mode data (default App\Http\Resources\MediaFileResource when it exists).
        'media_resource' => null,
        // Icons' SVG: a class with static payload(['name' => .., 'weight' => ..])
        // (default App\Support\IconRegistry when it exists).
        'icon_registry' => null,
        // ui-texts:unused: the site's pages (a callable, keys = page names)
        // and the code it scans (null = resources/scripts, resources/views,
        // app, config, routes). The y-ui-kit package's scripts
        // (node_modules/y-ui-kit, the shared frontend) are always added, less
        // the files the site excludes or has its own copy of (0.77).
        'pages' => 'App\\Helpers\\PageInfoHelper::getPages',
        'source_paths' => null,
        // ui-texts:generate-types writes here (null = resources/scripts/types/uiTexts.generated.ts).
        'types_path' => null,
        // ui-images:seed / ui-files:seed read these (null = database/data/ui_images.json, ui_files.json).
        'images_file' => null,
        'files_file' => null,
    ],

    'search' => [
        // The quick search's groups in their order: SearchProvider classes
        // (a service provider may add more: SearchProviders::add()).
        'providers' => [],
        // Results per group, the shortest query searched, the longest kept.
        'per_provider' => 6,
        'min_length' => 2,
        'max_length' => 100,
    ],

    'access' => [
        // The site's config file with `permissions`, `roles` and `routes`.
        'config' => 'permissions',
        // The site's models (default: App\Models\Role / Permission when they exist).
        'role_model' => null,
        'permission_model' => null,
    ],

    'languages' => [
        // The site's model (default: App\Models\Language when it exists).
        'model' => null,
        // One domain per language: "sk=https://example.sk,cs=https://example.cz".
        'domains' => env('LOCALE_DOMAINS', ''),
        // A language's own words in addresses: ['cs' => ['galeria' => 'galerie']].
        'paths' => [],
        // A browser language served by a close one: ['sk' => 'cs'].
        'browser_aliases' => [],
        // A site code Carbon / ICU don't know, as their base: ['cs-x-wow' => 'cs'].
        'carbon_aliases' => [],
        // The cookie keeping the visitor's choice.
        'cookie' => 'active_language',
    ],

    'scheduler' => [
        // Where the heartbeat and the tasks' last runs are kept (files, so a
        // cache:clear on deploy doesn't lose them).
        'state_path' => storage_path('framework'),
        // Minutes without a cron call before /health fails and (with the
        // errors module and WatchScheduler) it's reported; 0 = not watched.
        'stale_minutes' => (int) env('SCHEDULER_STALE_MINUTES', env('APP_ENV') === 'production' ? 15 : 0),
        // Systém > Plánovač: the site's own task runs (a YSiteKit\Scheduler\RecordsTaskRuns
        // class); null: config/site.php > scheduler.runs, else ScheduleCatchUp's.
        'runs' => null,
    ],

    'maintenance' => [
        // Systém > Údržba: the site's own steps and facts (a YSiteKit\Maintenance\MaintenanceActions
        // class); null: config/site.php > maintenance.actions, else none.
        'actions' => null,
    ],

    // Slow requests and queries (YSiteKit\Performance) - listed on Chyby for
    // KEEP_DAYS days, and into the slow_requests / slow_queries log files
    // when the site has those channels. 0 = off.
    'slow' => [
        'request_ms' => (int) env('SLOW_REQUEST_MS', 3000),
        'query_ms' => (int) env('SLOW_QUERY_MS', 1500),
    ],

    // Outgoing Http:: calls (YSiteKit\Performance\HttpCalls) - listed per
    // service on Chyby for 3 days; a service whose last this-many calls all
    // failed (no answer or 5xx) is reported as an error. 0 = no alert.
    'http' => [
        'alert_failures' => (int) env('HTTP_ALERT_FAILURES', 5),
    ],

    'errors' => [
        'enabled' => true,
        // E-mail a new or returning error, at most once per error per hour -
        // by default only from production, never a developer's machine.
        'mail' => env('APP_ENV') === 'production',
        // The mail: a Notification class taking the ErrorLog; null = no mail.
        'notification' => null,
        // Query parameters left out of the stored URL (secrets).
        'hidden_query' => ['key'],
        // ErrorLog::pruneOld(): resolved errors after this many days, any after this many quiet ones.
        'resolved_days' => 30,
        'quiet_days' => 90,
        // Systém > Chyby's broken links: the site's checked links (a model with a
        // broken() scope); null: App\Models\LinkCheck when it exists, else none.
        'link_model' => null,
    ],

    'page_views' => [
        'enabled' => (bool) env('LOG_PAGE_VIEWS', false),
        // The site's model (extends YSiteKit\PageViews\PageView).
        'model' => null,
        // Visits older than this go (y-site-kit:prune); the privacy policy says so.
        'keep_months' => (int) env('PAGE_VIEWS_KEEP_MONTHS', 14),
        // The error page's key (404 / 403 / 500 go there, attemptedUrl kept).
        'error_page' => 'web.error.index',
        // Each visit's country from its IP (VisitCountry) - the site has a
        // page_views.country column and schedules page-views:geo-update monthly.
        'country' => false,
        // Each new visit's address without its last part (IPv4 /24, IPv6
        // /48), after the country lookup (ShortIp) - when the table has the
        // `visitor` column (the kit's add_visitor_to_page_views_table
        // migration), which keeps a hash of the full address so unique
        // visitors count as before (PageView::visitorKey(), countVisitors()).
        // Old rows: php artisan page-views:shorten-ips, by hand.
        'short_ips' => (bool) env('PAGE_VIEWS_SHORT_IPS', true),
        // The visitor hash's key: null = the same for good (every period
        // counts exactly as with full addresses); 'day' = a new one each day
        // (nothing links a visitor's days; a 30-day count then counts a
        // returning visitor once per day).
        'visitor_salt' => null,
        // Pages not counted as visits - the sign-in, registration and password pages.
        'skip_pages' => ['auth.*'],
        // A crawler: one address opening this many different pages within these seconds.
        'crawler_pages' => 8,
        'crawler_seconds' => 60,
        // Where the DB-IP file goes (default storage/app/geo/dbip-country-lite.mmdb).
        'country_file' => null,
        // Návštevnosť's filters in the address (VisitFilters): the names
        // (default obdobie, zariadenie, stranka, krajina) and the periods'
        // values (today => dnes, 7d => 7, 30d => 30, year => rok).
        'filters' => [
            'query' => [],
            'periods' => [],
        ],
    ],

    'mail_log' => [
        // EmailLog::pruneOld() deletes the entries older than this.
        'retention_months' => (int) env('MAIL_LOG_RETENTION_MONTHS', 12),
    ],

    'audit_log' => [
        // AuditLog::pruneOld() deletes the entries older than this.
        'retention_months' => (int) env('AUDIT_LOG_RETENTION_MONTHS', 12),
        // Záznam zmien's "restore an older version" (AuditRestorer,
        // AuditRestoreController): model class => the columns that may be
        // put back, e.g. [App\Models\Article::class => ['title', 'perex', 'content']].
        // Empty: nothing can be restored.
        'restorable' => [],
    ],

    'backups' => [
        // Outside the public folder - backups hold personal data.
        'path' => env('BACKUP_PATH', storage_path('app/backups')),
        // How many backups are kept (one a night).
        'keep' => (int) env('BACKUP_KEEP', 14),
        // The health status and the site check warn when the newest is older than this.
        'max_age_hours' => (int) env('BACKUP_MAX_AGE_HOURS', 48),
        // backup:verify really restores the newest dump into this connection
        // (an EMPTY scratch MySQL database, never the live one) when set;
        // without it, it only reads the backup through and checks its tables.
        'verify_connection' => env('BACKUP_VERIFY_CONNECTION'),
        // backup:restore-check (monthly) restores the newest MySQL dump into
        // this EMPTY scratch connection (null = verify_connection) and
        // compares the row counts per table with the live database; a
        // SQLite backup goes into a temporary file. The live connection, or
        // one to a database of its name, is refused.
        'restore_connection' => env('BACKUP_RESTORE_CONNECTION'),
        // A table whose counts differ by more than this percent (and 10 rows) is a warning.
        'restore_tolerance' => 10,
        // A copy off the server: there's no disk setting - the backups are
        // files in `path`. Point `path` at a mounted off-server folder, or
        // have the host copy the folder (Ploi's backups, rsync); the kit
        // adds no service.
    ],

    'sitemap' => [
        // Written to this disk's folder: /sitemaps/sitemap-index.xml.
        'disk' => 'public',
        'folder' => 'sitemaps',
    ],

    'calendar' => [
        // name => a CalendarFeed class: /calendar/{name}.ics.
        'feeds' => [],
        // Times are written in this zone (central Europe's get their
        // VTIMEZONE; any other is written in UTC).
        'timezone' => 'Europe/Bratislava',
        // How often calendar apps should fetch a feed again, in hours
        // (REFRESH-INTERVAL / X-PUBLISHED-TTL); null writes neither.
        'refresh_hours' => 6,
        // How long a feed's .ics is cached (CalendarFeeds::forget() sooner); 0 = not cached.
        'cache_minutes' => 15,
        // The route's name, for CalendarFeeds::url().
        'route' => 'calendar.feed',
    ],

    'web_vitals' => [
        // The share of page views that measure and send (0-1).
        'sample' => (float) env('WEB_VITALS_SAMPLE', 0.5),
        // Days of counts kept (y-site-kit:prune).
        'keep_days' => 90,
        // Posts taken from one address a minute.
        'per_minute' => 30,
        // A callable returning the site's pages (keys = page keys): values
        // for any other page are dropped. null = any key-like page.
        'pages' => null,
        // The endpoint's route name (the partial posts there).
        'route' => 'web-vitals',
    ],

    // PAY by square QR codes (Payments\PayBySquare) - the 'pay-by-square'
    // module: a site shows a QR only when PayBySquare::enabled() (owner, 2026-12-31).
    'pay_by_square' => [
        // The beneficiary's name when a payment gives none (null = app.name).
        'beneficiary' => env('PAY_BY_SQUARE_BENEFICIARY'),
        // {{ $qr }} in Blade: the SVG's width in px.
        'size' => 200,
    ],

    // Structured data (YSiteKit\StructuredData: Event, SportsEvent, FaqPage,
    // Product / Offer, Organization, BreadcrumbList; JsonLd::script(), the
    // @jsonLd Blade directive) - nothing to switch on or set, a site builds
    // the nodes where it shows the page.

    'mail_dns' => [
        // The domain checked (null = the sender's, mail.from.address).
        'domain' => env('MAIL_DNS_DOMAIN'),
        // The DKIM selectors the mail service signs with ({selector}._domainkey):
        // e.g. Ploi / own server 'default', Google 'google', Microsoft 'selector1', 'selector2'.
        'dkim_selectors' => array_filter(explode(',', (string) env('MAIL_DKIM_SELECTORS', ''))),
        // How long the answers are kept (0 = asked every time).
        'cache_minutes' => 60,
    ],

    'search_stats' => [
        // Shorter queries aren't counted; longer ones are cut.
        'min_length' => 2,
        'max_length' => 100,
        // Days of counts kept (y-site-kit:prune).
        'keep_days' => 365,
    ],

    'weekly_summary' => [
        // Who gets it: users whose role holds this permission (the access
        // module's roles); superadmins only when included. Or a callable
        // returning the users (`recipients`), e.g. 'App\\Support\\Recipients'.
        // Superadmins are left out (also holding a receiving role) unless included.
        'permission' => 'receive-weekly-summary',
        'include_superadmins' => false,
        'recipients' => null,
        // The users' model (null = auth.providers.users.model).
        'user_model' => null,
        // The site's sections (SummaryProvider classes), before the kit's;
        // a service provider may add more: WeeklySummary::add().
        'providers' => [],
        // The kit's sections, each only with its module on. Nothing from
        // Systém (errors, logs, checks): the summary goes to clients (owner, 2026-12-31).
        'builtin' => ['page-views', 'search-stats'],
        // The admin pages the kit's sections link to (route names; a missing one: no link).
        'links' => [
            'page-views' => 'admin.page-views.index',
            'search-stats' => null,
        ],
        // What one e-mail covers: 'week' (sent on `day`) or 'month' (the
        // calendar month before, against the month before it; sent on the 1st).
        'period' => 'week',
        // Scheduled by the kit: day (0 = Sunday, 1 = Monday; a week only) and time; false = the site schedules weekly-summary:send.
        'schedule' => true,
        'day' => 1,
        'time' => '07:00',
        // The name in the subject (null = app.name).
        'site_name' => null,
    ],

    'privacy' => [
        // The confirmation e-mail after an erasure (a Notification class, no arguments); null sends none.
        'notification' => null,
        // The data-export module: where the ZIPs wait (a private disk), how
        // long the link works (and the file is kept - y-site-kit:prune),
        // how many a person may make a day, the download's route name.
        'export_disk' => 'local',
        'export_folder' => 'data-exports',
        'export_hours' => 24,
        'export_limit' => 3,
        'export_route' => 'data-export.download',
    ],

    'two_factor' => [
        // false turns it off for a while: no code at login, superadmins aren't
        // sent to set it up; each user's set-up stays.
        'enabled' => (bool) env('TWO_FACTOR_ENABLED', true),
        // The e-mail with a code (a Notification class taking the code).
        'notification' => null,
    ],

    'queue' => [
        // The key the host's cron sends to /run-schedule (php artisan cron:token).
        'secret' => env('CRON_SECRET'),
        // Optional - comma-separated IPs allowed to call it.
        'ip' => env('CRON_IP'),
        // Seconds one call may work - well under the hosting's PHP / gateway
        // time limit, short enough not to keep a PHP process from visitors.
        'time_budget' => (int) env('CRON_TIME_BUDGET', 15),
        // true: a queue worker daemon (queue:work, e.g. on Redis) works the
        // queue - /run-schedule only runs the scheduler, the status asks the
        // worker's heartbeat and the queues' sizes instead of the jobs table.
        'worker' => (bool) env('QUEUE_WORKER', false),
        // The queues counted for the status (worker mode).
        'queues' => array_filter(explode(',', (string) env('QUEUE_NAMES', 'default'))),
        // Worker mode: an error when the worker hasn't looped for this many minutes (0 = off).
        'worker_stale_minutes' => (int) env('QUEUE_WORKER_STALE_MINUTES', env('APP_ENV') === 'production' ? 5 : 0),
        // Failed jobs (failed_jobs) are kept this many days, then pruned (0 = keep all).
        'failed_days' => (int) env('QUEUE_FAILED_DAYS', 30),
        // A warning when a job ready to run has waited this many minutes.
        'wait_minutes' => 120,
        // Routine jobs (class names without the namespace) the job history leaves out unless they fail.
        'quiet_jobs' => [],
        // An error e-mail (errors module) when it has waited this many minutes (0 = off).
        'alert_minutes' => (int) env('QUEUE_ALERT_MINUTES', 120),
    ],

    // What must run on the server beside the web requests (Health\Processes).
    // The status, Kontrola webu and the site's Systém page warn when one isn't:
    // 'scheduler' => true - schedule:run every minute (the host's cron calling
    //                /run-schedule, or Ploi's Scheduler);
    // 'queue' => 'run-schedule' (worked by /run-schedule) or 'worker' (a
    //            queue:work daemon: its heartbeat is kept, worker mode or not);
    // 'reverb' => true - the Reverb server (php artisan reverb:start).
    // Empty: nothing declared, only the scheduler and queue checks as before.
    'processes' => [],
];
