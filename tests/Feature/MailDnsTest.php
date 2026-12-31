<?php

use YSiteKit\Mail\MailDns;
use YSiteKit\SiteCheck\ServerChecks;

/** dns_get_record's stand-in: host => TXT strings (a list = one record in parts), false = the lookup fails. */
function fakeDns(array $zone): void
{
    MailDns::resolveUsing(function (string $host, int $type) use ($zone) {
        expect($type)->toBe(DNS_TXT);
        $records = $zone[$host] ?? [];
        if ($records === false) {
            return false;
        }

        return array_map(fn ($text) => is_array($text)
            ? ['host' => $host, 'type' => 'TXT', 'txt' => implode('', $text), 'entries' => $text]
            : ['host' => $host, 'type' => 'TXT', 'txt' => $text, 'entries' => [$text]], $records);
    });
}

beforeEach(function () {
    config(['mail.from.address' => 'info@site.test', 'y-site-kit.mail_dns.dkim_selectors' => ['default', 'google']]);
});

afterEach(fn () => MailDns::resolveUsing(null));

function statuses(?string $domain = null): array
{
    return collect(MailDns::check($domain))->mapWithKeys(fn ($r) => [$r['key'] => [$r['status'], $r['detail']]])->all();
}

it('passes a domain with SPF -all, a DKIM key and DMARC reject', function () {
    fakeDns([
        'site.test' => ['google-site-verification=x', 'v=spf1 include:_spf.google.com -all'],
        'google._domainkey.site.test' => [['v=DKIM1; k=rsa; p=MIIBIjANBgkqh', 'kiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA']],
        '_dmarc.site.test' => ['v=DMARC1; p=reject; rua=mailto:dmarc@site.test'],
    ]);

    expect(statuses())->toBe([
        'spf' => ['ok', 'spf_ok'],
        'dkim' => ['ok', 'dkim_ok'],
        'dmarc' => ['ok', 'dmarc_ok'],
    ])->and(MailDns::check()[1]['replace'])->toBe(['selectors' => 'google'])
        ->and(MailDns::check()[0]['record'])->toBe('v=spf1 include:_spf.google.com -all');
});

it('reports missing records as errors', function () {
    fakeDns(['site.test' => ['some other text']]);

    expect(statuses())->toBe([
        'spf' => ['error', 'spf_missing'],
        'dkim' => ['error', 'dkim_missing'],
        'dmarc' => ['error', 'dmarc_missing'],
    ]);
});

it('tells weak and broken records apart', function (array $zone, array $expected) {
    fakeDns($zone);

    expect(statuses())->toMatchArray($expected);
})->with([
    'two SPF records' => [['site.test' => ['v=spf1 -all', 'v=spf1 a ~all']], ['spf' => ['error', 'spf_many']]],
    'SPF +all' => [['site.test' => ['v=spf1 +all']], ['spf' => ['error', 'spf_pass_all']]],
    'SPF bare all' => [['site.test' => ['v=spf1 a mx all']], ['spf' => ['error', 'spf_pass_all']]],
    'SPF ?all' => [['site.test' => ['v=spf1 a ?all']], ['spf' => ['warning', 'spf_weak']]],
    'SPF without all' => [['site.test' => ['v=spf1 include:x.test']], ['spf' => ['warning', 'spf_weak']]],
    'SPF ~all' => [['site.test' => ['v=spf1 mx ~all']], ['spf' => ['ok', 'spf_ok']]],
    'not SPF, only alike' => [['site.test' => ['v=spf10 -all']], ['spf' => ['error', 'spf_missing']]],
    'DKIM revoked' => [['default._domainkey.site.test' => ['v=DKIM1; p=']], ['dkim' => ['error', 'dkim_revoked']]],
    'DMARC none' => [['_dmarc.site.test' => ['v=DMARC1; p=none']], ['dmarc' => ['warning', 'dmarc_none']]],
    'DMARC quarantine' => [['_dmarc.site.test' => ['v=DMARC1;p=quarantine;pct=100']], ['dmarc' => ['ok', 'dmarc_ok']]],
    'DMARC without p' => [['_dmarc.site.test' => ['v=DMARC1; rua=mailto:x@y.test']], ['dmarc' => ['error', 'dmarc_invalid']]],
    'two DMARC' => [['_dmarc.site.test' => ['v=DMARC1; p=reject', 'v=DMARC1; p=none']], ['dmarc' => ['error', 'dmarc_many']]],
    'DNS down' => [['site.test' => false, 'default._domainkey.site.test' => false, 'google._domainkey.site.test' => false, '_dmarc.site.test' => false],
        ['spf' => ['warning', 'lookup_failed'], 'dkim' => ['warning', 'lookup_failed'], 'dmarc' => ['warning', 'lookup_failed']]],
]);

it('warns without selectors or a domain, and takes the configured domain', function () {
    config(['y-site-kit.mail_dns.dkim_selectors' => [], 'mail.from.address' => null]);
    fakeDns(['mail.site.test' => ['v=spf1 -all']]);

    expect(statuses())->toBe(['spf' => ['warning', 'no_domain']]);

    config(['y-site-kit.mail_dns.domain' => 'mail.site.test']);
    expect(statuses())->toMatchArray(['spf' => ['ok', 'spf_ok'], 'dkim' => ['warning', 'dkim_no_selectors']]);
});

it('shows the records in the site check\'s e-mail group with the module', function () {
    app()->setLocale('sk');
    fakeDns(['site.test' => ['v=spf1 -all'], '_dmarc.site.test' => ['v=DMARC1; p=none']]);

    $labels = fn () => collect((new ServerChecks)->run())->where('group', 'E-maily');
    expect($labels()->pluck('label')->all())->not->toContain('SPF záznam domény');

    config(['y-site-kit.modules' => ['mail-dns']]);
    $results = $labels()->keyBy('label');
    expect($results['SPF záznam domény'])->toMatchArray(['status' => 'ok', 'detail' => 'V poriadku (-all)'])
        ->and($results['DKIM podpis'])->toMatchArray(['status' => 'error', 'detail' => 'Kľúč sa nenašiel pre selektory: default, google'])
        ->and($results['DMARC pravidlo']['status'])->toBe('warning');
});
