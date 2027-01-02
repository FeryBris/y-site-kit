# y-site-kit

The code the owner's Laravel sites share. A site lists the modules it uses in `config/y-site-kit.php` > `modules` (`php artisan vendor:publish --tag=y-site-kit-config`); a module not listed does nothing. The site's file is laid over the kit's at every depth, so it names only the keys it changes. How the sites use it: the hub's docs/KIT.md.

## Always on

- Health status: `/health` and `/health/status` for the hub (`Health\HealthStatusController`, `StatusGate`, `SiteStatus`, `StatusResponse`), `health:token` - settings in the site's `config/services.php` > `health_status`
- What must run on the server (scheduler, queue, Reverb) and whether it does (`Health\Processes`) - `processes`
- The site's shared features as the hub's acronyms (`SiteFeatures`), the deployed commit (`DeployedCommit`), one superadmin check (`Superadmin`)
- A request id, the route and the user in Laravel's Context (`Errors\RequestContext`)
- Structured data (JSON-LD): Event, SportsEvent, FAQPage, Product / Offer for a rental, Organization, Person, Place, BreadcrumbList, with what Google requires and a safely escaped script (`StructuredData\JsonLd`, `@jsonLd`) - nothing to set
- One prune task for everything old: `y-site-kit:prune` (each prunable model, old failed jobs and data exports)
- A module tied to a feature of the site's config/features.php is on only while it is - `module_features`

## Modules

| Module | What | Settings |
| --- | --- | --- |
| `scheduler` | The cron heartbeat, catch-up of missed tasks, the scheduler check in `/health` | `scheduler.state_path`, `.stale_minutes` (`SCHEDULER_STALE_MINUTES`), `.runs` |
| `errors` | Error monitoring (`ErrorLog`, `ErrorReporter`), slow requests and queries, outgoing HTTP calls with an alert when a service keeps failing | `errors.enabled`, `.mail`, `.notification`, `.hidden_query`, `.resolved_days`, `.quiet_days`, `.link_model`; `slow.request_ms` (`SLOW_REQUEST_MS`), `.query_ms` (`SLOW_QUERY_MS`); `http.alert_failures` (`HTTP_ALERT_FAILURES`) |
| `page-views` | Page views, with shorter IP addresses (IPv4 /24, IPv6 /48) and a visitor hash for the counts, each visit's country, crawlers, Návštevnosť's filters | `page_views.enabled` (`LOG_PAGE_VIEWS`), `.model`, `.keep_months`, `.error_page`, `.country`, `.short_ips`, `.visitor_salt`, `.skip_pages`, `.crawler_pages`, `.crawler_seconds`, `.country_file`, `.filters` |
| `redirects` | Old addresses to new ones on a 404 (`Redirects`, `UrlRedirect`) | - |
| `maintenance` | The maintenance switch and the bypass link carrying a page | `maintenance.actions` |
| `weak-passwords` | The too-common passwords (`WeakPassword`, `NotWeakPassword`) | `weak_passwords.model` |
| `impersonation` | A superadmin signed in as another user | - |
| `mail-log` | Every e-mail sent (`EmailLog`) | `mail_log.retention_months` (`MAIL_LOG_RETENTION_MONTHS`), `sent_emails.types`, `.date_format` |
| `threats` | Missing-page visits marked as attack probes (`SuspiciousPattern`) | `threats.model` |
| `audit` | Who changed what (`AuditLog`, `Auditable`), restoring an older version (allowed models and columns, validated, recorded as a new change) | `audit_log.retention_months` (`AUDIT_LOG_RETENTION_MONTHS`), `.restorable` |
| `backups` | Nightly database backups (`backup:database`), a check that the newest one reads through (`backup:verify`) and a restore into a scratch database with the row counts compared (`backup:restore-check`; "not set up" without a scratch database, not a failure) | `backups.path` (`BACKUP_PATH`), `.keep` (`BACKUP_KEEP`), `.max_age_hours` (`BACKUP_MAX_AGE_HOURS`), `.verify_connection` (`BACKUP_VERIFY_CONNECTION`), `.restore_connection` (`BACKUP_RESTORE_CONNECTION`), `.restore_tolerance` |
| `sitemap` | Writing the sitemaps the site's `sitemap:generate` collects; Údržba's sitemap step and its state (`hasSitemap`, `sitemapAt`) only while it is on - a private site without a sitemap leaves it out | `sitemap.disk`, `.folder` |
| `site-check` | Kontrola webu's shared server checks (`SiteCheck\ServerChecks`) | - |
| `test-plan` | The manual test plan's outcomes (`TestPlan`, `TestPlanResult`) | - |
| `privacy` | Personal data erasure (`DataEraser`, `DataErasure`) | `privacy.notification` |
| `two-factor` | Two-factor login (`TwoFactor`, `Totp`) | `two_factor.enabled` (`TWO_FACTOR_ENABLED`), `.notification` |
| `queue` | The queue runner for the host's cron (`/run-schedule`) and its numbers, the job history, failed jobs pruned, an alert when a job waits too long | `queue.secret` (`CRON_SECRET`), `.ip` (`CRON_IP`), `.time_budget` (`CRON_TIME_BUDGET`), `.worker` (`QUEUE_WORKER`), `.queues` (`QUEUE_NAMES`), `.worker_stale_minutes`, `.failed_days`, `.wait_minutes`, `.quiet_jobs`, `.alert_minutes` |
| `access` | Roles and permissions from the site's config (`Access`, `HasRoles`, `access:sync`) | `access.config`, `.role_model`, `.permission_model` |
| `languages` | The site's languages, the request's language, one domain per language, a language's own words in addresses | `languages.model`, `.domains` (`LOCALE_DOMAINS`), `.paths`, `.browser_aliases`, `.carbon_aliases`, `.cookie` |
| `admin-search` | Admin quick search: the site's search providers, each only for those who may see it | `search.providers`, `.per_provider`, `.min_length`, `.max_length` |
| `media` | Media library engine: uploads, image variants and their job, AVIF copies (opt-in, only where GD / Imagick writes AVIF) with `<picture>` sources, backfill, orphan cleanup, upload limits | `media.model`, `.disk`, `.folders`, `.image_extension`, `.variants`, `.variants_min_width`, `.share`, `.srcset`, `.avif` (`MEDIA_AVIF`), `.avif_variants`, `.avif_quality`, `.max_kb`, `.max_video_kb`, `.extensions`, `.stuck_minutes`, `.private_route`, `.usage`, `.upload_fields`, `.orphan_hours` |
| `ui-texts` | UI texts engine: page texts, images, files and icons by context, their tagged cache, lang file overrides, the `ui-texts:*`, `ui-images:seed`, `ui-files:seed` commands | `ui_texts.models`, `.locales`, `.source`, `.seeders_path`, `.seeders_namespace`, `.json_directory`, `.translation_overrides`, `.lang_groups`, `.cache_seconds`, `.routes`, `.media_resource`, `.icon_registry`, `.pages`, `.source_paths`, `.types_path`, `.images_file`, `.files_file` |
| `calendar` | iCal feeds (RFC 5545) of the site's events at `/calendar/{feed}.ics`; a site's own feed through `ICalendar::render()` (`refreshHours:` per feed), a private one behind a secret token by `PrivateCalendarFeed::response()` (a wrong token is a 404, `no-store`, `noindex`) | `calendar.feeds`, `.timezone`, `.refresh_hours`, `.cache_minutes`, `.route` |
| `web-vitals` | Core Web Vitals from real visits (LCP, CLS, INP sampled, p75 per page and day, no visitor data) | `web_vitals.sample` (`WEB_VITALS_SAMPLE`), `.keep_days`, `.per_minute`, `.pages`, `.route` |
| `mail-dns` | SPF, DKIM and DMARC of the sender's domain, in the site check | `mail_dns.domain` (`MAIL_DNS_DOMAIN`), `.dkim_selectors` (`MAIL_DKIM_SELECTORS`), `.cache_minutes` |
| `search-stats` | Search statistics: top queries, queries finding nothing, no user data | `search_stats.min_length`, `.max_length`, `.keep_days` |
| `sessions` | Signed-in devices (the user's database sessions with browser, system, country, last activity) and "sign out everywhere else" | - (needs `SESSION_DRIVER=database`) |
| `weekly-summary` | Weekly or monthly summary e-mail for the client's admins (the site's sections and the kit's: visits with the top pages and the websites people came from, searches - nothing from Systém), with a preview | `weekly_summary.permission`, `.include_superadmins`, `.recipients`, `.user_model`, `.providers`, `.builtin`, `.links`, `.period`, `.schedule`, `.day`, `.time`, `.site_name` |
| `data-export` | Personal data export ("download my data"): a ZIP of JSON files and the person's files, a signed temporary link, rate-limited and audited (`privacy:export`) | `privacy.export_disk`, `.export_folder`, `.export_hours`, `.export_limit`, `.export_route` |
| `pay-by-square` | PAY by square payment QR codes (the bysquare payload, pure PHP; SVG, PNG, Blade) and the QR code at the end of an e-mail (`PayBySquare::addToMail()`, the `<x-mail::pay-by-square>` component); `RecordPayment::make()` - a payment for one record (deposit, penalty, fee): null with nothing to pay, the IBAN / amount labels, the QR as SVG / PNG with a margin, the PNG as an e-mail attachment | `pay_by_square.beneficiary` (`PAY_BY_SQUARE_BENEFICIARY`), `.size` |
| `feature-switches` | The superadmin turns the site's runtime-optional features on or off (a table, config/features.php as the default, cached, audited); modules, routes (`feature:` middleware) and the test plan follow them | `feature_switches.optional` |

## Admin areas

The kit's backend - controller, requests, routes (`Route::ySiteKitArea()` inside the site's admin group) - shown as the site's own pages (`Admin\AdminPages`, default `App\Http\Inertia\KitAdminPages`; the Vue page stays the site's). Settings: `admin_pages`.

| Area | Page | Settings |
| --- | --- | --- |
| `weak-passwords` | Systém › Slabé heslá | `weak_passwords.model` |
| `threat-patterns` | Systém › Hrozby | `threats.model` |
| `sent-emails` | Systém › Odoslané e-maily | `sent_emails.types`, `.date_format` |
| `errors` | Systém › Chyby | `errors.link_model` |
| `scheduler` | Systém › Plánovač a fronta | `scheduler.runs` |
| `maintenance` | Systém › Údržba | `maintenance.actions` |
| `redirects` | Systém › Presmerovania | - |
| `logs` | Systém › Záznamy | - |
| `test-plan` | Testovací plán | - |
