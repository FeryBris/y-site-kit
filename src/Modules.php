<?php

namespace YSiteKit;

use YSiteKit\Features\Features;

/**
 * The kit's modules this site uses (config y-site-kit.modules). A module
 * tied to a feature (y-site-kit.module_features: module => features key)
 * is on only while that feature is (Features::on - the superadmin's switch
 * for a runtime-optional one), so its routes answer 404 and its tasks skip.
 */
final class Modules
{
    public const SCHEDULER = 'scheduler';

    public const ERRORS = 'errors';

    public const PAGE_VIEWS = 'page-views';

    public const REDIRECTS = 'redirects';

    public const MAINTENANCE = 'maintenance';

    public const WEAK_PASSWORDS = 'weak-passwords';

    public const IMPERSONATION = 'impersonation';

    public const MAIL_LOG = 'mail-log';

    public const THREATS = 'threats';

    public const AUDIT = 'audit';

    public const BACKUPS = 'backups';

    public const SITEMAP = 'sitemap';

    public const SITE_CHECK = 'site-check';

    public const TEST_PLAN = 'test-plan';

    public const PRIVACY = 'privacy';

    public const TWO_FACTOR = 'two-factor';

    public const QUEUE = 'queue';

    public const ACCESS = 'access';

    public const LANGUAGES = 'languages';

    public const ADMIN_SEARCH = 'admin-search';

    public const MEDIA = 'media';

    public const UI_TEXTS = 'ui-texts';

    public const CALENDAR = 'calendar';

    public const WEB_VITALS = 'web-vitals';

    public const MAIL_DNS = 'mail-dns';

    public const SEARCH_STATS = 'search-stats';

    public const SESSIONS = 'sessions';

    public const WEEKLY_SUMMARY = 'weekly-summary';

    public const DATA_EXPORT = 'data-export';

    // PAY by square QR codes on payments (Payments\PayBySquare::enabled()).
    public const PAY_BY_SQUARE = 'pay-by-square';

    // The superadmin's on / off for the site's runtime-optional features (Features\Features).
    public const FEATURE_SWITCHES = 'feature-switches';

    public static function enabled(string $module): bool
    {
        if (! in_array($module, (array) config('y-site-kit.modules', []), true)) {
            return false;
        }

        $feature = config("y-site-kit.module_features.{$module}");

        return ! is_string($feature) || Features::on($feature);
    }
}
