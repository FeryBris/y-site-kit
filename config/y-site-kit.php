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
    // 'audit' - who changed what (AuditLog, Auditable).
    'modules' => [],

    'scheduler' => [
        // Where the heartbeat and the tasks' last runs are kept (files, so a
        // cache:clear on deploy doesn't lose them).
        'state_path' => storage_path('framework'),
        // Minutes without a cron call before /health fails and (with the
        // errors module and WatchScheduler) it's reported; 0 = not watched.
        'stale_minutes' => (int) env('SCHEDULER_STALE_MINUTES', env('APP_ENV') === 'production' ? 15 : 0),
    ],

    'errors' => [
        'enabled' => true,
        // E-mail a new or returning error, at most once per error per hour.
        'mail' => true,
        // The mail: a Notification class taking the ErrorLog; null = no mail.
        'notification' => null,
        // Query parameters left out of the stored URL (secrets).
        'hidden_query' => ['key'],
    ],

    'page_views' => [
        'enabled' => (bool) env('LOG_PAGE_VIEWS', false),
        // The site's model (extends YSiteKit\PageViews\PageView).
        'model' => null,
        // The error page's key (404 / 403 / 500 go there, attemptedUrl kept).
        'error_page' => 'web.error.index',
    ],

    'mail_log' => [
        // EmailLog::pruneOld() deletes the entries older than this.
        'retention_months' => (int) env('MAIL_LOG_RETENTION_MONTHS', 12),
    ],

    'audit_log' => [
        // AuditLog::pruneOld() deletes the entries older than this.
        'retention_months' => (int) env('AUDIT_LOG_RETENTION_MONTHS', 12),
    ],
];
