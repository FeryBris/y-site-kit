<?php

namespace YSiteKit\SiteCheck;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;
use YSiteKit\Backups\DatabaseBackup;
use YSiteKit\Health\Processes;
use YSiteKit\Mail\MailDns;
use YSiteKit\Media\Avif;
use YSiteKit\Modules;
use YSiteKit\Scheduler\SchedulerHeartbeat;
use YSiteKit\TwoFactor\TwoFactor;

/**
 * Kontrola webu's server part: what every site checks, in the same groups
 * and order everywhere. A site extends it: more() adds its checks at the end
 * of a group, extra() its own groups after them. Read-only and quick.
 *
 * A result is ['group', 'label', 'status' (ok / warning / error), 'detail'].
 */
class ServerChecks
{
    public const OK = 'ok';

    public const WARNING = 'warning';

    public const ERROR = 'error';

    public const APP = 'app';

    public const SCHEDULER = 'scheduler';

    public const STORAGE = 'storage';

    public const MAIL = 'mail';

    /** @var list<array{group: string, label: string, status: string, detail: ?string}> */
    private array $results = [];

    private string $group = '';

    /** @return list<array{group: string, label: string, status: string, detail: ?string}> */
    public function run(): array
    {
        $this->results = [];

        $this->app();
        $this->more(self::APP);
        $this->scheduler();
        $this->more(self::SCHEDULER);
        $this->storage();
        $this->more(self::STORAGE);
        $this->mail();
        $this->more(self::MAIL);
        $this->extra();

        return $this->results;
    }

    /** The site's checks at the end of a group (APP, SCHEDULER, STORAGE, MAIL). */
    protected function more(string $group): void {}

    /** The site's own groups, after the shared ones. */
    protected function extra(): void {}

    protected function group(string $name): void
    {
        $this->group = $name;
    }

    protected function check(string $label, bool $passes, ?string $detail = null, string $failStatus = self::ERROR): void
    {
        $this->result($label, $passes ? self::OK : $failStatus, $detail);
    }

    protected function result(string $label, string $status, ?string $detail): void
    {
        $this->results[] = ['group' => $this->group, 'label' => $label, 'status' => $status, 'detail' => $detail];
    }

    /** True when $check runs without an error and doesn't return false. */
    protected function passes(callable $check): bool
    {
        try {
            return $check() !== false;
        } catch (Throwable) {
            return false;
        }
    }

    private function app(): void
    {
        $this->group(self::t('groups.app'));

        $this->check(self::t('environment'), app()->isProduction(), 'APP_ENV = '.app()->environment(), self::WARNING);
        $this->check(self::t('debug'), ! config('app.debug'), config('app.debug') ? self::t('debug_on') : null);
        $url = rtrim((string) config('app.url'), '/');
        $this->check(self::t('url'), str_starts_with($url, 'https://') && $url === request()->getSchemeAndHttpHost(),
            self::t('url_detail', ['url' => config('app.url'), 'host' => request()->getSchemeAndHttpHost()]), self::WARNING);
        $this->check(self::t('secure_cookies'), (bool) config('session.secure'), 'SESSION_SECURE_COOKIE=true', self::WARNING);
        if (Modules::enabled(Modules::TWO_FACTOR)) {
            $this->check(self::t('two_factor'), TwoFactor::isOn(), TwoFactor::isOn() ? null : self::t('two_factor_off'), self::WARNING);
        }
        $this->check(self::t('database'), $this->passes(fn () => DB::select('select 1')));
        $this->check(self::t('cache'), $this->passes(function () {
            Cache::put('site-check', $value = (string) microtime(true), 60);

            return Cache::get('site-check') === $value;
        }));
    }

    private function scheduler(): void
    {
        $this->group(self::t('groups.scheduler'));

        if (! Modules::enabled(Modules::SCHEDULER)) {
            return;
        }

        $lastRun = SchedulerHeartbeat::lastRun();
        $stale = max(1, (int) config('y-site-kit.scheduler.stale_minutes', 10) ?: 10);
        $this->result(self::t('cron'), match (true) {
            $lastRun === null => self::WARNING,
            $lastRun->lt(now()->subMinutes($stale)) => self::ERROR,
            default => self::OK,
        }, $lastRun ? self::t('cron_last', ['ago' => $lastRun->diffForHumans()]) : self::t('cron_never'));

        // What the site declares it needs beside the cron (y-site-kit.processes).
        foreach (Processes::check() as $process) {
            if ($process['key'] === Processes::QUEUE) {
                $this->result(self::t('queue', ['how' => $process['mode'] === Processes::WORKER ? 'queue:work' : '/run-schedule']), $process['status'], self::processDetail($process));
            } elseif ($process['key'] === Processes::REVERB) {
                $this->result(self::t('reverb'), $process['status'], self::processDetail($process));
            }
        }
    }

    /** @param array{key: string, mode: ?string, status: string, reason: ?string, since: ?Carbon, detail: ?string} $process */
    private static function processDetail(array $process): ?string
    {
        $ago = $process['since']?->diffForHumans();

        return match ($process['reason']) {
            null => $ago ? self::t('process_last', ['ago' => $ago]) : null,
            Processes::NEVER => self::t('worker_never'),
            Processes::STALE => $process['key'] === Processes::QUEUE && $process['mode'] === Processes::RUN_SCHEDULE
                ? self::t('queue_scheduler_stale')
                : self::t('process_stale', ['ago' => $ago ?? '—']),
            Processes::NOT_CALLED => $ago ? self::t('queue_not_called', ['ago' => $ago]) : self::t('queue_never_called'),
            Processes::WAITING => self::t('queue_waiting', ['time' => $process['since']?->format('d.m.Y H:i') ?? '—']),
            Processes::OFF => self::t('reverb_off', ['connection' => (string) (config('broadcasting.default') ?: '-')]),
            Processes::DOWN => self::t('reverb_down', ['url' => Processes::reverbUrl()]),
            default => $process['detail'],
        };
    }

    private function storage(): void
    {
        $this->group(self::t('groups.storage'));

        foreach (['storage/logs' => storage_path('logs'), 'storage/framework/cache' => storage_path('framework/cache'), 'storage/app/public' => storage_path('app/public'), 'bootstrap/cache' => base_path('bootstrap/cache')] as $label => $path) {
            $this->check(self::t('writable', ['folder' => $label]), is_dir($path) && is_writable($path));
        }

        if (Modules::enabled(Modules::BACKUPS)) {
            $latest = DatabaseBackup::latest();
            $this->check(self::t('backup'), DatabaseBackup::isFresh(),
                $latest ? self::t('backup_last', ['ago' => $latest->diffForHumans()]) : self::t('backup_none'), self::WARNING);
        }

        // The media module's AVIF copies: wanted, but the image library can't write them.
        if (Modules::enabled(Modules::MEDIA) && Avif::wanted()) {
            $this->check(self::t('avif'), Avif::supported(), Avif::supported() ? null : self::t('avif_missing'), self::WARNING);
        }

        if (Modules::enabled(Modules::SITEMAP)) {
            $disk = Storage::disk((string) config('y-site-kit.sitemap.disk', 'public'));
            $index = trim((string) config('y-site-kit.sitemap.folder', 'sitemaps'), '/').'/sitemap-index.xml';
            $exists = $this->passes(fn () => $disk->exists($index));
            $this->check(self::t('sitemap'), $exists,
                $exists ? self::t('sitemap_at', ['ago' => now()->createFromTimestamp($disk->lastModified($index))->diffForHumans()]) : self::t('sitemap_none'), self::WARNING);
        }
    }

    private function mail(): void
    {
        $this->group(self::t('groups.mail'));

        $mailer = (string) config('mail.default');
        $this->check(self::t('mailer'), ! in_array($mailer, ['log', 'array'], true), "MAIL_MAILER = {$mailer}");
        $from = (string) config('mail.from.address');
        $this->check(self::t('sender'), filled($from) && $from !== 'hello@example.com', config('mail.from.name')." <{$from}>");

        // The mail-dns module: the domain's SPF, DKIM and DMARC records.
        if (Modules::enabled(Modules::MAIL_DNS)) {
            foreach (MailDns::check() as $record) {
                $this->result(self::t("mail_dns.{$record['key']}"), $record['status'], self::t("mail_dns.{$record['detail']}", $record['replace']));
            }
        }
    }

    /** The kit's text - the site's own (`site-check.*` in its lang files) first. */
    protected static function t(string $key, array $replace = []): string
    {
        $own = "site-check.{$key}";

        return trans()->has($own) ? __($own, $replace) : __("y-site-kit::site-check.{$key}", $replace);
    }
}
