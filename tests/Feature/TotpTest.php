<?php

use YSiteKit\TwoFactor\Totp;

// RFC 6238, appendix B: the SHA-1 secret "12345678901234567890", 8 digits.
it('matches the RFC 6238 test vectors', function (int $time, string $expected) {
    $secret = Totp::base32Encode('12345678901234567890');

    expect(Totp::at($secret, intdiv($time, 30), 8))->toBe($expected);
})->with([
    [59, '94287082'],
    [1111111109, '07081804'],
    [1111111111, '14050471'],
    [1234567890, '89005924'],
    [2000000000, '69279037'],
    [20000000000, '65353130'],
]);

it('accepts the current code and its neighbours, nothing else', function () {
    $secret = Totp::generateSecret();
    $time = 1_700_000_000;
    $now = Totp::at($secret, intdiv($time, 30));

    expect(Totp::verify($secret, $now, time: $time))->toBeTrue()
        ->and(Totp::verify($secret, substr($now, 0, 3).' '.substr($now, 3), time: $time))->toBeTrue()
        ->and(Totp::verify($secret, Totp::at($secret, intdiv($time, 30) - 1), time: $time))->toBeTrue()
        ->and(Totp::verify($secret, Totp::at($secret, intdiv($time, 30) - 3), time: $time))->toBeFalse()
        ->and(Totp::verify($secret, 'abcdef', time: $time))->toBeFalse();
});

it('round-trips base32 and builds the app address', function () {
    expect(Totp::base32Decode(Totp::base32Encode('hello world!')))->toBe('hello world!')
        ->and(strlen(Totp::generateSecret()))->toBe(32)
        ->and(Totp::uri('ABC', 'jana@example.com', 'Skeleton'))
        ->toBe('otpauth://totp/Skeleton%3Ajana%40example.com?secret=ABC&issuer=Skeleton&digits=6&period=30');
});
