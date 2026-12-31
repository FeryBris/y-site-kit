<?php

namespace YSiteKit\Mail;

use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Whether the mail domain's DNS lets its e-mails arrive (the mail-dns
 * module): SPF (one v=spf1 TXT record ending in -all / ~all), DKIM (a
 * v=DKIM1 key at {selector}._domainkey for the selectors in
 * `mail_dns.dkim_selectors`) and DMARC (_dmarc's v=DMARC1, p=quarantine or
 * reject). Each: ok / warning / error with a detail. Looked up with
 * dns_get_record, cached for `mail_dns.cache_minutes`; Kontrola webu
 * (ServerChecks) shows them in its e-mail group.
 *
 * A result is ['key' => spf / dkim / dmarc, 'status', 'detail' => the
 * reason's key (y-site-kit::site-check.mail_dns.*), 'replace', 'record'].
 */
final class MailDns
{
    public const OK = 'ok';

    public const WARNING = 'warning';

    public const ERROR = 'error';

    /** @var (Closure(string, int): (array<int, array<string, mixed>>|false))|null dns_get_record's stand-in (tests) */
    private static ?Closure $resolver = null;

    /** Tests: a callable shaped like dns_get_record (host, type) - an array of records, or false. */
    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver ? Closure::fromCallable($resolver) : null;
    }

    /** The domain checked: `mail_dns.domain`, else the sender's (mail.from.address). */
    public static function domain(): ?string
    {
        $domain = config('y-site-kit.mail_dns.domain') ?: substr(strrchr((string) config('mail.from.address'), '@') ?: '', 1);

        return $domain !== '' ? strtolower((string) $domain) : null;
    }

    /**
     * @return list<array{key: string, status: string, detail: string, replace: array<string, string>, record: ?string}>
     */
    public static function check(?string $domain = null, bool $fresh = false): array
    {
        $domain ??= self::domain();
        if ($domain === null) {
            return [self::result('spf', self::WARNING, 'no_domain')];
        }

        $run = fn () => [self::spf($domain), self::dkim($domain), self::dmarc($domain)];
        $minutes = (int) config('y-site-kit.mail_dns.cache_minutes', 60);
        $key = "y-site-kit:mail-dns:{$domain}:".implode(',', self::selectors());

        if ($fresh) {
            Cache::forget($key);
        }

        return $minutes > 0 && self::$resolver === null ? Cache::remember($key, now()->addMinutes($minutes), $run) : $run();
    }

    /** @return list<string> */
    public static function selectors(): array
    {
        return array_values(array_filter(array_map('trim', (array) config('y-site-kit.mail_dns.dkim_selectors', []))));
    }

    private static function spf(string $domain): array
    {
        $records = self::records($domain, 'v=spf1');

        if ($records === null) {
            return self::result('spf', self::WARNING, 'lookup_failed', ['host' => $domain]);
        }
        if ($records === []) {
            return self::result('spf', self::ERROR, 'spf_missing', ['host' => $domain]);
        }
        if (count($records) > 1) {
            return self::result('spf', self::ERROR, 'spf_many', ['count' => (string) count($records)], implode(' | ', $records));
        }

        $record = $records[0];
        $all = preg_match('/(?:^|\s)([+~?-]?)all(?:\s|$)/i', $record, $m) ? ($m[1] ?: '+') : null;

        return match ($all) {
            '-', '~' => self::result('spf', self::OK, 'spf_ok', ['all' => $all.'all'], $record),
            '+' => self::result('spf', self::ERROR, 'spf_pass_all', [], $record),
            default => self::result('spf', self::WARNING, 'spf_weak', [], $record),
        };
    }

    private static function dkim(string $domain): array
    {
        $selectors = self::selectors();
        if ($selectors === []) {
            return self::result('dkim', self::WARNING, 'dkim_no_selectors');
        }

        $found = [];
        $revoked = [];
        $failed = false;
        foreach ($selectors as $selector) {
            $records = self::records("{$selector}._domainkey.{$domain}");
            if ($records === null) {
                $failed = true;

                continue;
            }
            foreach ($records as $record) {
                if (! preg_match('/(?:^|;)\s*p=([^;]*)/i', $record, $m)) {
                    continue;
                }
                trim($m[1]) === '' ? $revoked[] = $selector : $found[] = $selector;
            }
        }

        return match (true) {
            $found !== [] => self::result('dkim', self::OK, 'dkim_ok', ['selectors' => implode(', ', array_unique($found))]),
            $revoked !== [] => self::result('dkim', self::ERROR, 'dkim_revoked', ['selectors' => implode(', ', array_unique($revoked))]),
            $failed => self::result('dkim', self::WARNING, 'lookup_failed', ['host' => "_domainkey.{$domain}"]),
            default => self::result('dkim', self::ERROR, 'dkim_missing', ['selectors' => implode(', ', $selectors)]),
        };
    }

    private static function dmarc(string $domain): array
    {
        $records = self::records("_dmarc.{$domain}", 'v=DMARC1');

        if ($records === null) {
            return self::result('dmarc', self::WARNING, 'lookup_failed', ['host' => "_dmarc.{$domain}"]);
        }
        if ($records === []) {
            return self::result('dmarc', self::ERROR, 'dmarc_missing', ['host' => "_dmarc.{$domain}"]);
        }
        if (count($records) > 1) {
            return self::result('dmarc', self::ERROR, 'dmarc_many', ['count' => (string) count($records)], implode(' | ', $records));
        }

        $policy = preg_match('/(?:^|;)\s*p=\s*(\w+)/i', $records[0], $m) ? strtolower($m[1]) : null;

        return match ($policy) {
            'reject', 'quarantine' => self::result('dmarc', self::OK, 'dmarc_ok', ['policy' => $policy], $records[0]),
            'none' => self::result('dmarc', self::WARNING, 'dmarc_none', [], $records[0]),
            default => self::result('dmarc', self::ERROR, 'dmarc_invalid', [], $records[0]),
        };
    }

    /**
     * A host's TXT records (the parts of a long one joined), only those
     * starting with $prefix when given; null when the lookup failed.
     *
     * @return list<string>|null
     */
    private static function records(string $host, ?string $prefix = null): ?array
    {
        try {
            $answer = self::$resolver ? (self::$resolver)($host, DNS_TXT) : @dns_get_record($host, DNS_TXT);
        } catch (Throwable) {
            return null;
        }
        if (! is_array($answer)) {
            return null;
        }

        // A long record comes in parts (entries); txt has them joined.
        $texts = array_map(fn ($record) => is_array($record['entries'] ?? null) ? implode('', $record['entries']) : (string) ($record['txt'] ?? ''), $answer);
        $texts = array_values(array_map(fn ($text) => trim((string) $text, " \"\t"), (array) $texts));

        return $prefix === null
            ? $texts
            : array_values(array_filter($texts, fn (string $text) => stripos($text, $prefix) === 0 && (strlen($text) === strlen($prefix) || ctype_space($text[strlen($prefix)]) || $text[strlen($prefix)] === ';')));
    }

    /** @return array{key: string, status: string, detail: string, replace: array<string, string>, record: ?string} */
    private static function result(string $key, string $status, string $detail, array $replace = [], ?string $record = null): array
    {
        return ['key' => $key, 'status' => $status, 'detail' => $detail, 'replace' => $replace, 'record' => $record];
    }
}
